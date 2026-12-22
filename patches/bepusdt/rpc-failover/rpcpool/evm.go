package rpcpool

import (
	"bytes"
	"context"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"
)

type routes struct{ primary, backup, chain string }

var providers = map[string]routes{
	"ethereum": {"https://ethereum-rpc.publicnode.com", "https://eth.api.pocket.network", "0x1"},
	"bsc":      {"https://bsc-rpc.publicnode.com", "https://bsc.api.pocket.network", "0x38"},
	"polygon":  {"https://polygon-bor-rpc.publicnode.com", "https://poly.api.pocket.network", "0x89"},
}

type transport struct {
	*pool
	base      http.RoundTripper
	endpoints routes
	prewarm   sync.Once
	wait      func(context.Context, bool) error
}

// All three backups use one public service. Space out starts across chains,
// including identity probes. The primary never waits for this gate.
var standbySlots = make(chan struct{}, 1)

func paceStandby(ctx context.Context, batch bool) error {
	select {
	case <-ctx.Done():
		return ctx.Err()
	case standbySlots <- struct{}{}:
		spacing := 500 * time.Millisecond
		if batch {
			// A ten-block batch can spend an entire short-term allowance.
			spacing = 1500 * time.Millisecond
		}
		time.AfterFunc(spacing, func() { <-standbySlots })
		return ctx.Err()
	}
}

func HTTP(client *http.Client, network string) *http.Client {
	pair, ok := providers[network]
	if !ok {
		return client
	}
	c := *client
	base := c.Transport
	if base == nil {
		base = http.DefaultTransport
	}
	c.Transport = &transport{pool: newPool(network), base: base, endpoints: pair, wait: paceStandby}
	c.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	return &c
}

type query struct {
	ID     int64
	Method string
	Params []json.RawMessage
}
type reply struct {
	JSONRPC string
	ID      *int64
	Result  json.RawMessage
	Error   json.RawMessage
}

func queries(body []byte) (map[int64]query, bool, error) {
	var rows []query
	batch := bytes.HasPrefix(bytes.TrimSpace(body), []byte("["))
	if batch {
		if json.Unmarshal(body, &rows) != nil {
			return nil, false, invalid
		}
	} else {
		var q query
		if json.Unmarshal(body, &q) != nil {
			return nil, false, invalid
		}
		rows = []query{q}
	}
	if len(rows) == 0 || len(rows) > 10 {
		return nil, false, invalid
	}
	index := make(map[int64]query, len(rows))
	for _, q := range rows {
		if _, exists := index[q.ID]; exists {
			return nil, false, invalid
		}
		switch q.Method {
		case "eth_blockNumber":
			if len(q.Params) != 0 {
				return nil, false, invalid
			}
		case "eth_getBlockByNumber":
			if len(q.Params) != 2 {
				return nil, false, invalid
			}
		case "eth_getLogs":
			if len(q.Params) != 1 {
				return nil, false, invalid
			}
		case "eth_getTransactionReceipt":
			var hash string
			if len(q.Params) != 1 || json.Unmarshal(q.Params[0], &hash) != nil || len(hash) != 66 || !strings.HasPrefix(hash, "0x") {
				return nil, false, invalid
			}
			if _, err := hex.DecodeString(hash[2:]); err != nil {
				return nil, false, invalid
			}
		default:
			return nil, false, invalid
		}
		index[q.ID] = q
	}
	return index, batch, nil
}

func validReply(r reply) bool {
	return r.JSONRPC == "2.0" && r.ID != nil && (len(r.Error) == 0 || string(r.Error) == "null") && len(r.Result) > 0 && string(r.Result) != "null"
}
func parseHex(s string) (int64, error) {
	if !strings.HasPrefix(s, "0x") {
		return 0, invalid
	}
	return strconv.ParseInt(s[2:], 16, 64)
}

// A few gateways unwrap a singleton batch. The scanner always needs an
// array. Do not accept objects for a multi-item request, or mix error
// envelopes with results. Every entry still has to pass validate.
func singleton(data []byte, batch bool, count int) []byte {
	if batch && count == 1 && bytes.HasPrefix(bytes.TrimSpace(data), []byte("{")) {
		return append(append([]byte{'['}, data...), ']')
	}
	return data
}
func validate(body []byte, queries map[int64]query, batch bool) error {
	var items []reply
	if batch {
		if json.Unmarshal(body, &items) != nil {
			return invalid
		}
	} else {
		var one reply
		if json.Unmarshal(body, &one) != nil {
			return invalid
		}
		items = []reply{one}
	}
	if len(items) != len(queries) {
		return invalid
	}
	seen := make(map[int64]bool, len(items))
	for _, item := range items {
		if !validReply(item) {
			return invalid
		}
		id := *item.ID
		q, ok := queries[id]
		if !ok || seen[id] {
			return invalid
		}
		seen[id] = true
		switch q.Method {
		case "eth_blockNumber":
			var s string
			if json.Unmarshal(item.Result, &s) != nil {
				return invalid
			}
			if n, err := parseHex(s); err != nil || n <= 0 {
				return invalid
			}
		case "eth_getBlockByNumber":
			var v struct {
				Number, Hash, ParentHash string
				Transactions             json.RawMessage
			}
			var want string
			if json.Unmarshal(q.Params[0], &want) != nil || json.Unmarshal(item.Result, &v) != nil || v.Number != want || len(v.Hash) != 66 || len(v.ParentHash) != 66 || !bytes.HasPrefix(v.Transactions, []byte("[")) {
				return invalid
			}
		case "eth_getLogs":
			if item.Result[0] != '[' {
				return invalid
			}
		case "eth_getTransactionReceipt":
			var v struct{ TransactionHash, Status string }
			var tx string
			if json.Unmarshal(q.Params[0], &tx) != nil || json.Unmarshal(item.Result, &v) != nil || len(tx) != 66 || !strings.EqualFold(tx, v.TransactionHash) || (v.Status != "0x1" && v.Status != "0x0") {
				return invalid
			}
		}
	}
	return nil
}

func retry(h string, now time.Time) time.Duration {
	if n, err := strconv.Atoi(h); err == nil && n > 0 {
		return time.Duration(min(n, 3600)) * time.Second
	}
	if t, err := http.ParseTime(h); err == nil {
		return min(time.Hour, max(0, t.Sub(now)))
	}
	return 0
}

// Construct requests without cookies, user headers or redirects. Only actual
// read traffic goes here. Never pass an operation on a custom RPC to a public node.
func (t *transport) post(ctx context.Context, url string, body []byte) ([]byte, http.Header, time.Duration, error) {
	if url == t.endpoints.backup && t.wait != nil {
		if err := t.wait(ctx, bytes.HasPrefix(bytes.TrimSpace(body), []byte("["))); err != nil {
			return nil, nil, 0, err
		}
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, url, bytes.NewReader(body))
	if err != nil {
		return nil, nil, 0, invalid
	}
	req.Header.Set("Content-Type", "application/json")
	res, err := t.base.RoundTrip(req)
	if err != nil {
		return nil, nil, 0, unavailable
	}
	defer res.Body.Close()
	delay := retry(res.Header.Get("Retry-After"), t.now())
	if res.StatusCode != 200 {
		return nil, nil, delay, unavailable
	}
	const limit = 64 << 20
	b, err := io.ReadAll(io.LimitReader(res.Body, limit+1))
	if err != nil || len(b) > limit {
		return nil, nil, delay, invalid
	}
	return b, res.Header, delay, nil
}

func (t *transport) probe(ctx context.Context, url string) (time.Duration, error) {
	for i, op := range []string{`"method":"eth_chainId","params":[]`, `"method":"eth_getBlockByNumber","params":["latest",false]`} {
		body := []byte(fmt.Sprintf(`{"jsonrpc":"2.0","id":1,%s}`, op))
		data, _, pause, err := t.post(ctx, url, body)
		if err != nil {
			return pause, err
		}
		var r reply
		if json.Unmarshal(data, &r) != nil || !validReply(r) || *r.ID != 1 {
			return pause, invalid
		}
		if i == 0 {
			var chain string
			if json.Unmarshal(r.Result, &chain) != nil || chain != t.endpoints.chain {
				return pause, invalid
			}
		} else {
			var head struct{ Timestamp string }
			if json.Unmarshal(r.Result, &head) != nil {
				return pause, invalid
			}
			ts, err := parseHex(head.Timestamp)
			if err != nil || ts <= 0 || t.now().Sub(time.Unix(ts, 0)).Abs() > 90*time.Second {
				return pause, invalid
			}
		}
	}
	return 0, nil
}

// Once per network and process, validate the standby alongside a cold head read.
// The standby receives only chain ID and latest header queries, never order
// data. A warm-up is bounded, single flight, and cannot select the route.
func (t *transport) warm() {
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	gen, check, ok := t.begin(ctx, 1)
	if !ok || !check {
		return
	}
	delay, err := t.probe(ctx, t.endpoints.backup)
	t.record(1, gen, true, err, delay, false, false)
}

func (t *transport) RoundTrip(req *http.Request) (*http.Response, error) {
	if strings.TrimSuffix(req.URL.String(), "/") != t.endpoints.primary {
		return t.base.RoundTrip(req)
	}
	if req.Body != nil {
		defer req.Body.Close()
	}
	if req.Method != http.MethodPost || req.Body == nil {
		return nil, invalid
	}
	body, err := io.ReadAll(io.LimitReader(req.Body, 65537))
	if err != nil || len(body) > 65536 {
		return nil, invalid
	}
	requests, batch, err := queries(body)
	if err != nil {
		return nil, err
	}
	var response *http.Response
	err = t.run(req.Context(), func(ctx context.Context, site int, check bool) (time.Duration, error) {
		url := t.endpoints.primary + "/"
		if site == 1 {
			url = t.endpoints.backup
		}
		if check {
			if site == 0 && !batch && requests[1].Method == "eth_blockNumber" {
				t.prewarm.Do(func() { go t.warm() })
			}
			if delay, err := t.probe(ctx, url); err != nil {
				return delay, err
			}
		}
		data, header, delay, err := t.post(ctx, url, body)
		if err != nil {
			return delay, err
		}
		if site == 1 {
			data = singleton(data, batch, len(requests))
		}
		if err = validate(data, requests, batch); err != nil {
			return delay, err
		}
		response = &http.Response{Status: "200 OK", StatusCode: 200, Header: header, Body: io.NopCloser(bytes.NewReader(data)), ContentLength: int64(len(data)), Request: req}
		return 0, nil
	})
	if err != nil {
		return nil, err
	}
	return response, nil
}
