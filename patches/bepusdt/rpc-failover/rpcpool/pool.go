// Package rpcpool selects read-only providers. It never submits transactions.
package rpcpool

import (
	"context"
	"errors"
	"log"
	"sync"
	"time"
)

var unavailable = errors.New("no healthy RPC provider")
var invalid = errors.New("invalid RPC response")

const cooldown = 30 * time.Second
const probeTTL = time.Minute

type state struct {
	until, verified time.Time
	failures        int
	checking        chan struct{}
	generation      uint64
}
type pool struct {
	mu     sync.Mutex
	name   string
	now    func() time.Time
	sites  [2]state
	active int
}

func newPool(name string) *pool { return &pool{name: name, now: time.Now} }

// Only one request probes a recovering endpoint. An older concurrent
// response cannot clear a newer failure or lengthen the cooldown.
func (p *pool) begin(ctx context.Context, i int) (uint64, bool, bool) {
	for {
		p.mu.Lock()
		s := &p.sites[i]
		if wait := s.checking; wait != nil {
			p.mu.Unlock()
			select {
			case <-ctx.Done():
				return 0, false, false
			case <-wait:
				continue
			}
		}
		defer p.mu.Unlock()
		now := p.now()
		if now.Before(s.until) {
			return 0, false, false
		}
		check := !now.Before(s.verified)
		if check {
			s.generation++
			s.checking = make(chan struct{})
		}
		return s.generation, check, true
	}
}
func (p *pool) finish(i int, g uint64, check bool, err error, delay time.Duration, cancelled bool) {
	p.record(i, g, check, err, delay, cancelled, true)
}

func (p *pool) record(i int, g uint64, check bool, err error, delay time.Duration, cancelled, serving bool) {
	p.mu.Lock()
	defer p.mu.Unlock()
	s := &p.sites[i]
	if s.generation != g {
		return
	}
	if check {
		close(s.checking)
		s.checking = nil
	}
	if cancelled {
		return
	}
	now := p.now()
	if err != nil {
		s.generation++
		delay = max(delay, cooldown<<min(s.failures, 3))
		s.failures++
		s.until = now.Add(delay)
		s.verified = time.Time{}
		log.Printf("rpcpool network=%s provider=%d unavailable cooldown=%s", p.name, i, delay)
		return
	}
	if check {
		s.verified = now.Add(probeTTL)
		s.generation++
	}
	if !serving {
		return
	}
	s.failures = 0
	if p.active != i {
		p.active = i
		log.Printf("rpcpool network=%s selected=%d", p.name, i)
	}
}

// Failure of both providers is returned to the original scanner. Its
// pending batch remains pending. No extra retries or background polling.
func (p *pool) run(ctx context.Context, read func(context.Context, int, bool) (time.Duration, error)) error {
	last := unavailable
	for i := 0; i < 2; i++ {
		if ctx.Err() != nil {
			return ctx.Err()
		}
		gen, check, ok := p.begin(ctx, i)
		if !ok {
			continue
		}
		budget := 5 * time.Second
		if i == 0 {
			if end, ok := ctx.Deadline(); ok {
				budget = min(budget, time.Until(end)*3/5)
			}
		}
		attempt, cancel := context.WithTimeout(ctx, budget)
		pause, err := read(attempt, i, check)
		cancel()
		p.finish(i, gen, check, err, pause, ctx.Err() != nil)
		if ctx.Err() != nil {
			return ctx.Err()
		}
		if err == nil {
			return nil
		}
		last = err
	}
	return last
}
