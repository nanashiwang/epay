package rpcpool

import (
	"context"
	"errors"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func TestCooldownAndRecovery(t *testing.T) {
	now := time.Now()
	p := newPool("test")
	p.now = func() time.Time { return now }
	calls := [2]int{}
	faulty := [2]bool{true, false}
	read := func(ctx context.Context, site int, check bool) (time.Duration, error) {
		calls[site]++
		if faulty[site] {
			return 47 * time.Second, invalid
		}
		return 0, nil
	}
	run := func(want bool, counts [2]int) {
		t.Helper()
		if err := p.run(context.Background(), read); (err == nil) != want || calls != counts {
			t.Fatalf("calls=%v err=%v", calls, err)
		}
	}
	run(true, [2]int{1, 1})
	now = now.Add(46 * time.Second)
	run(true, [2]int{1, 2})
	now = now.Add(time.Second)
	faulty[0] = false
	run(true, [2]int{2, 2})
	faulty = [2]bool{true, true}
	run(false, [2]int{3, 3})
	run(false, [2]int{3, 3})
	now = now.Add(48 * time.Second)
	faulty[1] = false
	run(true, [2]int{4, 4})
	now = now.Add(50 * time.Second)
	run(true, [2]int{4, 5})
	now = now.Add(11 * time.Second)
	faulty[0] = false
	run(true, [2]int{5, 5})
}

func TestConcurrency(t *testing.T) {
	p := newPool("test")
	var probes, primary, backup atomic.Int32
	var wg sync.WaitGroup
	for i := 0; i < 24; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			err := p.run(context.Background(), func(ctx context.Context, site int, check bool) (time.Duration, error) {
				if check {
					probes.Add(1)
					time.Sleep(2 * time.Millisecond)
				}
				if site == 0 {
					primary.Add(1)
					return 0, invalid
				}
				backup.Add(1)
				return 0, nil
			})
			if err != nil {
				t.Errorf("unexpected error %v", err)
			}
		}()
	}
	wg.Wait()
	if probes.Load() != 2 || primary.Load() != 1 || backup.Load() != 24 {
		t.Fatal("unexpected probe or request count")
	}
}
func TestCancellationAndStaleSuccess(t *testing.T) {
	p := newPool("test")
	ctx, cancel := context.WithCancel(context.Background())
	err := p.run(ctx, func(ctx context.Context, i int, check bool) (time.Duration, error) {
		if i != 0 {
			t.Fatal("cancelled request switched providers")
		}
		cancel()
		return 0, ctx.Err()
	})
	if !errors.Is(err, context.Canceled) {
		t.Fatal(err)
	}
	ctx = context.Background()
	g, check, ok := p.begin(ctx, 0)
	if !ok || !check {
		t.Fatal("cancelled request poisoned route")
	}
	p.finish(0, g, true, nil, 0, false)
	g1, _, _ := p.begin(ctx, 0)
	g2, _, _ := p.begin(ctx, 0)
	p.finish(0, g1, false, invalid, 0, false)
	p.finish(0, g2, false, nil, 0, false)
	if _, _, ok := p.begin(ctx, 0); ok {
		t.Fatal("stale completion cleared failure")
	}
}
