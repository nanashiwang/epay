package rpcpool

import (
	"context"
	"fmt"
	"io"
	"net/http"
	"strings"
	"testing"
	"time"
)

type fakeHTTP func(*http.Request) (*http.Response, error)

func (f fakeHTTP) RoundTrip(r *http.Request) (*http.Response, error) { return f(r) }
func answer(s string, status int) *http.Response {
	return &http.Response{StatusCode: status, Header: make(http.Header), Body: io.NopCloser(strings.NewReader(s))}
}
func read(c *http.Client, url, body string) error {
	req, _ := http.NewRequestWithContext(context.Background(), "POST", url, strings.NewReader(body))
	req.Header.Set("Authorization", "synthetic-private")
	res, err := c.Do(req)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	_, err = io.ReadAll(res.Body)
	return err
}

const headQuery = `{"jsonrpc":"2.0","id":1,"method":"eth_blockNumber","params":[]}`
const headReply = `{"jsonrpc":"2.0","id":1,"result":"0x1234"}`
const batchQuery = `[{"jsonrpc":"2.0","id":8,"method":"eth_getBlockByNumber","params":["0x8",true]}]`

func batchReply() string {
	return fmt.Sprintf(`[{"jsonrpc":"2.0","id":8,"result":{"number":"0x8","hash":"0x%064x","parentHash":"0x%064x","transactions":[]}}]`, 8, 7)
}
func TestProviderSwitch(t *testing.T) {
	for _, network := range []string{"ethereum", "bsc", "polygon"} {
		route := providers[network]
		for _, problem := range []string{"429", "503", "timeout", "batch-refused", "truncated", "null", "wrong id", "wrong network", "stale", "redirect"} {
			t.Run(network+"/"+problem, func(t *testing.T) {
				now := time.Now()
				calls := [2]int{}
				healed := false
				client := HTTP(&http.Client{Transport: fakeHTTP(func(req *http.Request) (*http.Response, error) {
					if req.Header.Get("Authorization") != "" {
						t.Fatal("credential copied")
					}
					i := 0
					if req.URL.String() == route.backup {
						i = 1
					} else if req.URL.String() != route.primary+"/" {
						t.Fatal("unexpected route")
					}
					data, _ := io.ReadAll(req.Body)
					req.Body.Close()
					bad := i == 0 && !healed
					if strings.Contains(string(data), "eth_chainId") {
						id := route.chain
						if bad && problem == "wrong network" {
							id = "0x9999"
						}
						return answer(fmt.Sprintf(`{"jsonrpc":"2.0","id":1,"result":%q}`, id), 200), nil
					}
					if strings.Contains(string(data), "latest") {
						ts := now.Unix()
						if bad && problem == "stale" {
							ts -= 500
						}
						return answer(fmt.Sprintf(`{"jsonrpc":"2.0","id":1,"result":{"timestamp":"0x%x"}}`, ts), 200), nil
					}
					if string(data) != batchQuery {
						t.Fatal("request not preserved")
					}
					calls[i]++
					if bad {
						switch problem {
						case "429":
							r := answer("limited", 429)
							r.Header.Set("Retry-After", "47")
							return r, nil
						case "503":
							return answer("unavailable", 503), nil
						case "timeout":
							return nil, context.DeadlineExceeded
						case "batch-refused":
							return answer(`{"id":null,"jsonrpc":"2.0","error":{"code":-32601}}`, 200), nil
						case "truncated":
							return answer("[", 200), nil
						case "null":
							return answer(`[{"id":8,"jsonrpc":"2.0","result":null}]`, 200), nil
						case "wrong id":
							return answer(strings.Replace(batchReply(), `"id":8`, `"id":9`, 1), 200), nil
						case "redirect":
							r := answer("", 302)
							r.Header.Set("Location", "https://unapproved.invalid")
							return r, nil
						default:
							t.Fatal("bad probe was ignored")
						}
					}
					return answer(batchReply(), 200), nil
				})}, network)
				tr := client.Transport.(*transport)
				tr.wait = nil // fake time, no external calls
				tr.now = func() time.Time { return now }
				for n := 0; n < 2; n++ {
					if err := read(client, route.primary, batchQuery); err != nil {
						t.Fatal(err)
					}
				}
				if calls[1] != 2 || calls[0] > 1 || tr.active != 1 {
					t.Fatal("no cooldown", calls)
				}
				if problem == "429" && tr.sites[0].until.Sub(now) != 47*time.Second {
					t.Fatal("lost retry-after")
				}
				before := calls[0]
				now = now.Add(time.Minute)
				healed = true
				if err := read(client, route.primary+"/", batchQuery); err != nil || tr.active != 0 || calls[0] != before+1 || calls[1] != 2 {
					t.Fatal("no recovery")
				}
			})
		}
	}
}

func TestSharedStandbyPacing(t *testing.T) {
	if err := paceStandby(context.Background(), true); err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Millisecond)
	defer cancel()
	if paceStandby(ctx, false) != context.DeadlineExceeded {
		t.Fatal("unbounded burst or ignored cancellation")
	}
	start := time.Now()
	if err := paceStandby(context.Background(), false); err != nil || time.Since(start) < time.Second {
		t.Fatal("standby calls not spaced")
	}
}
func TestNoWritesOrPrivateRouting(t *testing.T) {
	calls := 0
	c := HTTP(&http.Client{Transport: fakeHTTP(func(req *http.Request) (*http.Response, error) {
		calls++
		if req.URL.Host != "custom.invalid" {
			t.Fatal("unexpected public route")
		}
		return answer(headReply, 200), nil
	})}, "ethereum")
	if err := read(c, providers["ethereum"].primary, strings.Replace(headQuery, "eth_blockNumber", "eth_sendRawTransaction", 1)); err == nil {
		t.Fatal("write allowed")
	}
	if err := read(c, providers["ethereum"].primary, `{"jsonrpc":"2.0","id":1,"method":"eth_getTransactionReceipt","params":["placeholder"]}`); err == nil {
		t.Fatal("order placeholder was sent to a public provider")
	}
	if err := read(c, "https://custom.invalid/rpc", headQuery); err != nil || calls != 1 {
		t.Fatal("custom route lost")
	}
}
func TestLogAndReceiptContract(t *testing.T) {
	tx := "0x" + strings.Repeat("a", 64)
	for _, tc := range []struct {
		method, params, result string
		valid                  bool
	}{
		{"eth_getLogs", "[{}]", "[]", true}, {"eth_getLogs", "[{}]", "null", false},
		{"eth_getTransactionReceipt", fmt.Sprintf("[%q]", tx), fmt.Sprintf(`{"transactionHash":%q,"status":"0x0"}`, tx), true},
		{"eth_getTransactionReceipt", fmt.Sprintf("[%q]", tx), fmt.Sprintf(`{"transactionHash":%q,"status":"0x1"}`, tx), true},
		{"eth_getTransactionReceipt", fmt.Sprintf("[%q]", tx), `{"transactionHash":"wrong","status":"0x1"}`, false},
		{"eth_getTransactionReceipt", fmt.Sprintf("[%q]", tx), "null", false},
	} {
		q, b, err := queries([]byte(fmt.Sprintf(`{"jsonrpc":"2.0","id":1,"method":%q,"params":%s}`, tc.method, tc.params)))
		if err != nil {
			t.Fatal(err)
		}
		if (validate([]byte(fmt.Sprintf(`{"jsonrpc":"2.0","id":1,"result":%s}`, tc.result)), q, b) == nil) != tc.valid {
			t.Fatal("contract mismatch", tc.method)
		}
	}
}

func TestSingletonBackup(t *testing.T) {
	q, b, err := queries([]byte(batchQuery))
	if err != nil {
		t.Fatal(err)
	}
	raw := strings.Trim(batchReply(), "[]")
	for _, test := range []struct {
		body     string
		expected bool
	}{
		{raw, true}, {batchReply(), true}, {strings.Replace(raw, `"id":8`, `"id":9`, 1), false},
		{strings.Replace(raw, `"number":"0x8"`, `"number":"0x9"`, 1), false},
		{`{"jsonrpc":"2.0","id":8,"error":{"code":-32000}}`, false},
		{raw + raw, false}, {`null`, false},
	} {
		if (validate(singleton([]byte(test.body), b, 1), q, b) == nil) != test.expected {
			t.Fatal("unexpected singleton validation")
		}
	}
	if validate(singleton([]byte(raw), true, 2), q, b) == nil || string(singleton([]byte(raw), false, 1)) != raw {
		t.Fatal("singleton conversion escaped its scope")
	}
}
