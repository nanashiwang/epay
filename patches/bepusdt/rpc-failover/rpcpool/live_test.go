package rpcpool

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/v03413/bepusdt/app/conf"
	"github.com/v03413/bepusdt/app/utils"
	"github.com/v03413/tronprotocol/api"
	"github.com/v03413/tronprotocol/core"
	"google.golang.org/grpc"
	"google.golang.org/grpc/status"
)

// Report only the class of public reads, never request/response content.
func tracedRead(base http.RoundTripper, r *http.Request, backup bool) (*http.Response, error) {
	op := "batch"
	body, _ := r.GetBody()
	defer body.Close()
	var q query
	if json.NewDecoder(body).Decode(&q) == nil {
		op = q.Method
	}
	start := time.Now()
	result, err := base.RoundTrip(r)
	var code, rpc int
	if err == nil {
		code = result.StatusCode
		b, readErr := io.ReadAll(io.LimitReader(result.Body, (64<<20)+1))
		result.Body.Close()
		if readErr != nil {
			err = readErr
		} else {
			result.Body = io.NopCloser(bytes.NewReader(b))
			var fault struct{ Error struct{ Code int } }
			if len(b) < 65536 && json.Unmarshal(b, &fault) == nil {
				rpc = fault.Error.Code
			}
		}
	}
	fmt.Printf("probe op=%s backup=%t http=%d rpc=%d failed=%t ms=%d\n", op, backup, code, rpc, err != nil, time.Since(start).Milliseconds())
	return result, err
}

type traceTRON struct {
	grpc.ClientConnInterface
	site int
}

func (c traceTRON) Invoke(ctx context.Context, method string, args, out any, opts ...grpc.CallOption) error {
	err := c.ClientConnInterface.Invoke(ctx, method, args, out, opts...)
	fmt.Printf("probe op=%s site=%d status=%s\n", method[strings.LastIndex(method, "/")+1:], c.site, status.Code(err))
	return err
}

// Opt-in public data only. This process never imports the merchant database,
// reads gateway settings, or constructs an order. Inject faults only in this client.
func TestPublicReads(t *testing.T) {
	if os.Getenv("EPAY_PUBLIC_READ_CHECK") != "1" {
		t.Skip("public network check disabled")
	}
	for _, net := range []string{"ethereum", "bsc", "polygon"} {
		t.Run(net, func(t *testing.T) {
			pair := providers[net]
			client := HTTP(utils.NewHttpClient(), net)
			tr := client.Transport.(*transport)
			underlying := tr.base
			var outage atomic.Bool
			tr.base = fakeHTTP(func(r *http.Request) (*http.Response, error) {
				if outage.Load() && strings.TrimSuffix(r.URL.String(), "/") == pair.primary {
					return answer("", 503), nil
				}
				return tracedRead(underlying, r, strings.TrimSuffix(r.URL.String(), "/") != pair.primary)
			})
			contracts := map[string][]string{
				"ethereum": {conf.UsdtErc20, conf.UsdcErc20}, "bsc": {conf.UsdtBep20, conf.UsdcBep20}, "polygon": {conf.UsdtPolygon, conf.UsdcPolygon},
			}[net]
			const topic = "0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef"
			call := func(payload any, out any) {
				t.Helper()
				data, _ := json.Marshal(payload)
				ctx, cancel := context.WithTimeout(t.Context(), 5*time.Second)
				defer cancel()
				req, _ := http.NewRequestWithContext(ctx, http.MethodPost, pair.primary, bytes.NewReader(data))
				response, err := client.Do(req)
				if err != nil {
					t.Fatal("read failed")
				}
				defer response.Body.Close()
				if json.NewDecoder(response.Body).Decode(out) != nil {
					t.Fatal("invalid envelope")
				}
			}
			q := func(id int64, op string, params ...any) map[string]any {
				if params == nil {
					params = []any{}
				}
				return map[string]any{"id": id, "method": op, "params": params, "jsonrpc": "2.0"}
			}
			var h struct{ Result string }
			call(q(1, "eth_blockNumber"), &h)
			n, err := parseHex(h.Result)
			if tr.active != 0 || err != nil || n < 500 {
				t.Fatal("primary failed")
			}
			high := n - 60
			low := high - 9
			hashes := map[int64]string{}
			var receiptTx string
			for _, site := range []int{0, 1} {
				outage.Store(site == 1)
				batch := []any{}
				for k := low; k <= high; k++ {
					batch = append(batch, q(k, "eth_getBlockByNumber", fmt.Sprintf("0x%x", k), net != "polygon"))
				}
				var result []reply
				call(batch[:1], &result)
				if len(result) != 1 || tr.active != site || *result[0].ID != low {
					t.Fatal("one-block batch routing failed")
				}
				call(batch, &result)
				if len(result) != 10 || tr.active != site {
					t.Fatal("batch routing failed")
				}
				for _, item := range result {
					var b struct{ Hash string }
					if json.Unmarshal(item.Result, &b) != nil || (site == 1 && hashes[*item.ID] != b.Hash) {
						t.Fatal("providers disagree on block")
					}
					hashes[*item.ID] = b.Hash
				}
				var logs struct {
					Result []struct{ TransactionHash string }
				}
				call(q(1, "eth_getLogs", map[string]any{"fromBlock": fmt.Sprintf("0x%x", low), "toBlock": fmt.Sprintf("0x%x", high), "topics": []string{topic}, "address": contracts}), &logs)
				if len(logs.Result) == 0 || tr.active != site {
					t.Fatal("no sample or route drift")
				}
				if site == 0 {
					receiptTx = logs.Result[0].TransactionHash
				}
				match := false
				for _, l := range logs.Result {
					if l.TransactionHash == receiptTx {
						match = true
						break
					}
				}
				if !match {
					t.Fatal("provider log disagreement")
				}
				var receipt struct{ Result struct{ Status string } }
				call(q(1, "eth_getTransactionReceipt", receiptTx), &receipt)
				if tr.active != site || receipt.Result.Status != "0x1" {
					t.Fatal("receipt route drift")
				}
			}
			outage.Store(false)
			time.Sleep(time.Until(tr.sites[0].until) + time.Second)
			call(q(1, "eth_blockNumber"), &h)
			if tr.active != 0 {
				t.Fatal("primary not recovered")
			}
		})
	}
	t.Run("tron", func(t *testing.T) {
		c, err := tronOnce()
		if err != nil {
			t.Fatal("TRON init")
		}
		tr := &tronPool{newPool("tron"), c.nodes}
		for i, conn := range tr.nodes {
			tr.nodes[i] = traceTRON{conn, i}
		}
		client := api.NewWalletClient(tr)
		ctx, cancel := context.WithTimeout(t.Context(), 65*time.Second)
		defer cancel()
		var height int64
		var blockID []byte
		for _, site := range []int{0, 1} {
			if site == 1 {
				tr.nodes[0] = &stubWallet{broken: true}
			}
			h, err := client.GetNowBlock2(ctx, nil)
			if err != nil || tr.active != site {
				t.Fatal("TRON head or mainnet check failed")
			}
			// The real dispatcher runs every second. Do not burst five
			// RPCs in a single instant against a shared public provider.
			time.Sleep(time.Second)
			if site == 0 {
				height = h.GetBlockHeader().GetRawData().GetNumber() - 60
			}
			b, err := client.GetBlockByNum2(ctx, &api.NumberMessage{Num: height})
			if err != nil || len(b.GetTransactions()) == 0 || tr.active != site {
				t.Fatal("TRON block check failed")
			}
			if site == 0 {
				blockID = b.GetBlockid()
			} else if !bytes.Equal(blockID, b.GetBlockid()) {
				t.Fatal("TRON block disagreement")
			}
			var token, native *api.BytesMessage
			for _, tx := range b.GetTransactions() {
				for _, contract := range tx.GetTransaction().GetRawData().GetContract() {
					switch contract.GetType() {
					case core.Transaction_Contract_TriggerSmartContract:
						token = &api.BytesMessage{Value: tx.GetTxid()}
					case core.Transaction_Contract_TransferContract:
						native = &api.BytesMessage{Value: tx.GetTxid()}
					}
				}
			}
			if token == nil || native == nil {
				t.Fatal("TRON missing public samples")
			}
			time.Sleep(time.Second)
			if _, err = client.GetTransactionInfoById(ctx, token); err != nil || tr.active != site {
				t.Fatal("TRON receipt failed")
			}
			time.Sleep(time.Second)
			if _, err = client.GetTransactionById(ctx, native); err != nil || tr.active != site {
				t.Fatal("TRON transaction failed")
			}
		}
		tr.nodes[0] = traceTRON{c.nodes[0], 0}
		time.Sleep(time.Until(tr.sites[0].until) + time.Second)
		if _, err = client.GetNowBlock2(ctx, nil); err != nil || tr.active != 0 {
			t.Fatal("TRON recovery failed")
		}
	})
}
