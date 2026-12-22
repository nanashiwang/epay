package rpcpool

import (
	"bytes"
	"context"
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"sync"
	"time"

	"github.com/v03413/bepusdt/app/utils"
	"github.com/v03413/tronprotocol/api"
	"github.com/v03413/tronprotocol/core"
	"google.golang.org/grpc"
	"google.golang.org/grpc/credentials"
	"google.golang.org/grpc/metadata"
	"google.golang.org/protobuf/proto"
)

const primaryTRON = "grpc.trongrid.io:50051"
const backupTRON = "tron-grpc.publicnode.com:443"
const genesis = "00000000000000001ebf88508a03865c71d452e25f4d51194196a1d22b6653dc"

type tronPool struct {
	*pool
	nodes [2]grpc.ClientConnInterface
}

var tronOnce = sync.OnceValues(func() (*tronPool, error) {
	primary, err := utils.NewTronGrpcClient(primaryTRON, nil)
	if err != nil {
		return nil, err
	}
	backup, err := grpc.NewClient("passthrough:///"+backupTRON, grpc.WithTransportCredentials(credentials.NewTLS(&tls.Config{MinVersion: tls.VersionTLS12})))
	if err != nil {
		primary.Close()
		return nil, err
	}
	return &tronPool{newPool("tron"), [2]grpc.ClientConnInterface{primary, backup}}, nil
})

// Custom providers and authenticated TronGrid connections stay on the
// original code path; their metadata must never reach another provider.
func TRON(endpoint string, keys []string) (grpc.ClientConnInterface, bool, error) {
	if endpoint != primaryTRON || len(keys) != 0 {
		return nil, false, nil
	}
	c, err := tronOnce()
	return c, true, err
}

func (t *tronPool) NewStream(context.Context, *grpc.StreamDesc, string, ...grpc.CallOption) (grpc.ClientStream, error) {
	return nil, invalid
}

func (t *tronPool) Invoke(ctx context.Context, method string, args, out any, opts ...grpc.CallOption) error {
	dst, ok := out.(proto.Message)
	if !ok {
		return invalid
	}
	switch method {
	case api.Wallet_GetNowBlock2_FullMethodName, api.Wallet_GetBlockByNum2_FullMethodName,
		api.Wallet_GetTransactionInfoById_FullMethodName, api.Wallet_GetTransactionById_FullMethodName:
	default:
		return invalid
	}
	ctx = metadata.NewOutgoingContext(ctx, metadata.MD{})
	return t.run(ctx, func(attempt context.Context, i int, check bool) (time.Duration, error) {
		conn := t.nodes[i]
		if check {
			header, err := api.NewWalletClient(conn).GetBlockByNum2(attempt, &api.NumberMessage{Num: 0})
			if err != nil || hex.EncodeToString(header.GetBlockid()) != genesis {
				return 0, invalid
			}
		}
		next := dst.ProtoReflect().New().Interface()
		if err := conn.Invoke(attempt, method, args, next, opts...); err != nil {
			return 0, unavailable
		}
		if !validTron(method, args, next, t.now()) {
			return 0, invalid
		}
		proto.Reset(dst)
		proto.Merge(dst, next)
		return 0, nil
	})
}

func validTron(method string, args any, out proto.Message, now time.Time) bool {
	switch r := out.(type) {
	case *api.BlockExtention:
		b := r.GetBlockHeader().GetRawData()
		if len(r.GetBlockid()) != 32 || b.GetTimestamp() <= 0 || b.GetNumber() <= 0 {
			return false
		}
		if method == api.Wallet_GetNowBlock2_FullMethodName {
			return now.Sub(time.UnixMilli(b.GetTimestamp())).Abs() <= 90*time.Second
		}
		v, ok := args.(*api.NumberMessage)
		return ok && v.GetNum() == b.GetNumber()
	case *core.TransactionInfo:
		v, ok := args.(*api.BytesMessage)
		return ok && len(v.GetValue()) == 32 && bytes.Equal(r.GetId(), v.GetValue()) && r.GetReceipt() != nil
	case *core.Transaction:
		v, ok := args.(*api.BytesMessage)
		if !ok || r.GetRawData() == nil || len(r.GetRet()) == 0 {
			return false
		}
		raw, err := proto.Marshal(r.GetRawData())
		h := sha256.Sum256(raw)
		return err == nil && bytes.Equal(v.GetValue(), h[:])
	}
	return false
}
