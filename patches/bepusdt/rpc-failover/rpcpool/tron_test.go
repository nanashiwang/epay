package rpcpool

import (
	"context"
	"encoding/hex"
	"testing"
	"time"

	"github.com/v03413/tronprotocol/api"
	"github.com/v03413/tronprotocol/core"
	"google.golang.org/grpc"
	"google.golang.org/grpc/metadata"
)

type stubWallet struct {
	grpc.ClientConnInterface
	called               int
	wrong, empty, broken bool
	now                  time.Time
}

func (s *stubWallet) Invoke(ctx context.Context, m string, arg, out any, _ ...grpc.CallOption) error {
	if md, ok := metadata.FromOutgoingContext(ctx); ok && len(md) != 0 {
		return invalid
	}
	s.called++
	if s.broken {
		return unavailable
	}
	if s.empty {
		return nil
	}
	if m == api.Wallet_GetTransactionInfoById_FullMethodName {
		v := out.(*core.TransactionInfo)
		v.Id = arg.(*api.BytesMessage).GetValue()
		v.Receipt = &core.ResourceReceipt{}
		return nil
	}
	b := out.(*api.BlockExtention)
	b.Blockid, _ = hex.DecodeString(genesis)
	if s.wrong {
		b.Blockid[10] = 1
	}
	num := int64(60)
	if n, ok := arg.(*api.NumberMessage); ok {
		num = n.Num
	}
	b.BlockHeader = &core.BlockHeader{RawData: &core.BlockHeaderRaw{Timestamp: s.now.UnixMilli(), Number: num}}
	return nil
}
func TestTronRoutes(t *testing.T) {
	for _, tc := range []struct {
		name    string
		primary stubWallet
	}{
		{"empty", stubWallet{empty: true}}, {"wrong_chain", stubWallet{wrong: true}}, {"unavailable", stubWallet{broken: true}}, {"stale", stubWallet{now: time.Now().Add(-3 * time.Minute)}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			now := time.Now()
			backup := stubWallet{now: now}
			p := &tronPool{newPool("tron"), [2]grpc.ClientConnInterface{&tc.primary, &backup}}
			p.now = func() time.Time { return now }
			c := api.NewWalletClient(p)
			ctx := metadata.NewOutgoingContext(context.Background(), metadata.Pairs("tron-pro-api-key", "synthetic"))
			h, err := c.GetNowBlock2(ctx, nil)
			if err != nil || h.GetBlockHeader().GetRawData().GetNumber() != 60 || p.active != 1 {
				t.Fatal("failed to switch", err)
			}
			b, err := c.GetBlockByNum2(ctx, &api.NumberMessage{Num: 44})
			if err != nil || b.GetBlockHeader().GetRawData().GetNumber() != 44 {
				t.Fatal("lost requested block", err)
			}
			_, err = c.GetTransactionInfoById(ctx, &api.BytesMessage{Value: make([]byte, 32)})
			if err != nil {
				t.Fatal(err)
			}
			backup.empty = true
			if _, err = c.GetNowBlock2(ctx, nil); err == nil {
				t.Fatal("empty response accepted")
			}
			now = now.Add(time.Minute)
			tc.primary = stubWallet{now: now}
			if _, err = c.GetNowBlock2(ctx, nil); err != nil || p.active != 0 {
				t.Fatal("no recovery", err)
			}
			if err = p.Invoke(ctx, "/protocol.Wallet/BroadcastTransaction", nil, &api.BlockExtention{}); err == nil {
				t.Fatal("unexpected method")
			}
		})
	}
}
func TestTronPrivateAndCustom(t *testing.T) {
	if _, ok, _ := TRON(primaryTRON, []string{"synthetic"}); ok {
		t.Fatal("credentialed connection pooled")
	}
	if _, ok, _ := TRON("private.invalid:50051", nil); ok {
		t.Fatal("custom connection pooled")
	}
}
