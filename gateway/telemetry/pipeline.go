package main

import (
	"context"
	"errors"
	"sort"
	"time"
)

// Receiver pipeline (GATEWAY_CONTRACT §14.5): bounded queue -> one writer
// goroutine -> batches -> attribution -> one transaction per batch.

const (
	heartbeatEvery = 30 * time.Second
	drainTimeout   = 5 * time.Second
	txTimeout      = 10 * time.Second
)

// retryDelays: 250 ms, 1 s, 2 s, then 2 s for any further retry.
var retryDelays = []time.Duration{250 * time.Millisecond, time.Second, 2 * time.Second}

type pipeline struct {
	queue    chan row
	cnt      *counters
	st       store
	cache    *routeCache
	log      *logger
	now      func() time.Time
	sleep    func(context.Context, time.Duration) bool
	maxBatch int
	maxWait  time.Duration
	retries  int

	// persisted is the counter snapshot already added to
	// telemetry_ingestion_stats; only the writer goroutine touches it.
	persisted  snapshot
	lastCommit time.Time
}

func newPipeline(c *config, st store, cnt *counters, log *logger, now func() time.Time) *pipeline {
	return &pipeline{
		queue:    make(chan row, c.queueCapacity),
		cnt:      cnt,
		st:       st,
		cache:    newRouteCache(c.routeCacheSize, now),
		log:      log,
		now:      now,
		sleep:    sleepCtx,
		maxBatch: c.batchMaxEntries,
		maxWait:  c.batchMaxWait,
		retries:  c.dbRetries,
	}
}

func sleepCtx(ctx context.Context, d time.Duration) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-t.C:
		return true
	case <-ctx.Done():
		return false
	}
}

// enqueue never blocks (§14.5 step 1): a full queue drops and counts.
func (p *pipeline) enqueue(r row) {
	select {
	case p.queue <- r:
	default:
		p.cnt.droppedQueueFull.Add(1)
	}
}

// run is the writer loop. It returns after stop is closed and the queue was
// drained (for at most drainTimeout) and a final transaction was attempted.
func (p *pipeline) run(stop <-chan struct{}) {
	p.lastCommit = p.now()
	tick := time.NewTicker(time.Second)
	defer tick.Stop()
	ctx := context.Background()
	for {
		select {
		case <-stop:
			p.drain()
			return
		case r := <-p.queue:
			p.cnt.inFlight.Add(1)
			batch := p.collect(r, stop)
			p.process(ctx, batch)
		case <-tick.C:
			if p.now().Sub(p.lastCommit) >= heartbeatEvery {
				p.process(ctx, nil) // stats-only heartbeat (§14.5 step 6)
			}
		}
	}
}

// collect fills a batch: up to maxBatch entries, or whatever arrived within
// maxWait of the first one (§14.5 step 2).
func (p *pipeline) collect(first row, stop <-chan struct{}) []row {
	batch := make([]row, 1, p.maxBatch)
	batch[0] = first
	deadline := time.NewTimer(p.maxWait)
	defer deadline.Stop()
	for len(batch) < p.maxBatch {
		select {
		case r := <-p.queue:
			p.cnt.inFlight.Add(1)
			batch = append(batch, r)
		case <-deadline.C:
			return batch
		case <-stop:
			return batch
		}
	}
	return batch
}

// drain writes what is queued for up to drainTimeout, then counts the rest
// as dropped (queue full) and commits a final stats transaction (§14.5 step 7).
func (p *pipeline) drain() {
	ctx, cancel := context.WithTimeout(context.Background(), drainTimeout)
	defer cancel()
	for ctx.Err() == nil {
		n := len(p.queue)
		if n == 0 {
			break
		}
		if n > p.maxBatch {
			n = p.maxBatch
		}
		batch := make([]row, 0, n)
		for i := 0; i < n; i++ {
			batch = append(batch, <-p.queue)
		}
		p.cnt.inFlight.Add(int64(len(batch)))
		p.process(ctx, batch)
	}
	for len(p.queue) > 0 {
		<-p.queue
		p.cnt.droppedQueueFull.Add(1)
	}
	final, cancelFinal := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancelFinal()
	p.process(final, nil)
}

// process resolves, writes and accounts for one batch (possibly empty: a
// stats-only heartbeat transaction, which is not counted as a batch). Every
// entry ends in exactly one counter.
func (p *pipeline) process(ctx context.Context, batch []row) {
	n := int64(len(batch))
	attempts := 1 + p.retries
	isBatch := n > 0
	for attempt := 1; attempt <= attempts; attempt++ {
		if attempt > 1 {
			d := retryDelays[len(retryDelays)-1]
			if attempt-2 < len(retryDelays) {
				d = retryDelays[attempt-2]
			}
			if !p.sleep(ctx, d) {
				break
			}
		}
		rows, unattributed, err := p.attribute(ctx, batch)
		if err != nil {
			p.logBatchFailed(attempt, err)
			continue
		}
		tb := p.buildTx(rows, unattributed, isBatch)
		tctx, cancel := context.WithTimeout(ctx, txTimeout)
		err = p.st.writeBatch(tctx, tb)
		cancel()
		var ce *commitError
		switch {
		case err == nil:
			p.cnt.written.Add(int64(len(rows)))
			p.cnt.unattributed.Add(unattributed)
			if isBatch {
				p.cnt.batchesWritten.Add(1)
			}
			p.cnt.inFlight.Add(-n)
			p.persisted = p.persisted.add(tb.stats)
			now := p.now()
			p.lastCommit = now
			p.cnt.lastWriteUnixNs.Store(now.UnixNano())
			return
		case errors.As(err, &ce):
			// COMMIT outcome unknown: never retried (no duplicates). The stats
			// delta is treated as not persisted and carried to the next commit.
			p.logBatchFailed(attempt, err)
			p.cnt.commitUnknown.Add(n)
			if isBatch {
				p.cnt.batchesFailed.Add(1)
			}
			p.cnt.inFlight.Add(-n)
			return
		default:
			p.logBatchFailed(attempt, err)
		}
	}
	// All attempts failed before COMMIT (or the drain deadline passed).
	p.cnt.droppedDBError.Add(n)
	if isBatch {
		p.cnt.batchesFailed.Add(1)
	}
	p.cnt.inFlight.Add(-n)
}

// attribute resolves route ids through the cache and, for misses, one
// query (§14.5 step 3). Unknown ids are dropped as unattributed (TEL-07).
func (p *pipeline) attribute(ctx context.Context, batch []row) ([]attributedRow, int64, error) {
	if len(batch) == 0 {
		return nil, 0, nil
	}
	var missing []uuid16
	seen := map[uuid16]bool{}
	for i := range batch {
		id := batch[i].routeID
		if seen[id] {
			continue
		}
		seen[id] = true
		if _, _, cached := p.cache.lookup(id); !cached {
			missing = append(missing, id)
		}
	}
	if len(missing) > 0 {
		sort.Slice(missing, func(i, j int) bool { return string(missing[i][:]) < string(missing[j][:]) })
		lctx, cancel := context.WithTimeout(ctx, txTimeout)
		found, err := p.st.lookupRoutes(lctx, missing)
		cancel()
		if err != nil {
			return nil, 0, err
		}
		for _, id := range missing {
			if o, ok := found[id]; ok {
				p.cache.storeHit(id, o)
			} else {
				p.cache.storeMiss(id)
			}
		}
	}
	out := make([]attributedRow, 0, len(batch))
	var unattributed int64
	for i := range batch {
		o, known, _ := p.cache.lookup(batch[i].routeID)
		if !known {
			unattributed++
			continue
		}
		out = append(out, attributedRow{row: batch[i], owner: o})
	}
	return out, unattributed, nil
}

// buildTx assembles the rows, their aggregates and the stats delta: counters
// accrued since the last commit plus this batch's own outcome.
func (p *pipeline) buildTx(rows []attributedRow, unattributed int64, isBatch bool) *txBatch {
	keys, aggs := aggregateRows(rows)
	delta := p.cnt.snapshot().sub(p.persisted)
	delta.written += int64(len(rows))
	delta.unattributed += unattributed
	if isBatch {
		delta.batchesWritten++
	}
	return &txBatch{rows: rows, aggKeys: keys, aggs: aggs, stats: delta, statsTime: p.now()}
}

func (p *pipeline) logBatchFailed(attempt int, err error) {
	code, constraint := sqlState(err)
	f := map[string]any{"attempt": attempt, "sqlstate": code}
	if constraint != "" {
		f["constraint"] = constraint
	}
	var ce *commitError
	if errors.As(err, &ce) {
		f["stage"] = "commit"
	}
	p.log.event(levelWarn, "batch_failed", f)
}
