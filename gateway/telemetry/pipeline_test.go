package main

import (
	"context"
	"strings"
	"testing"
	"time"
)

// Writer behaviour against a fake store: batching, attribution, retries,
// commit-unknown, overflow and the §14.3 invariant (TEL-06, TEL-07, TEL-19).

func invariantHolds(c *counters, queued int) bool {
	return c.received.Load() == c.written.Load()+c.unattributed.Load()+c.invalid.Load()+
		c.droppedQueueFull.Load()+c.droppedDBError.Load()+c.commitUnknown.Load()+int64(queued)+c.inFlight.Load()
}

func takeAll(p *pipeline) []row {
	var out []row
	for len(p.queue) > 0 {
		out = append(out, <-p.queue)
	}
	p.cnt.inFlight.Add(int64(len(out)))
	return out
}

func TestProcessWritesOneTransactionPerBatch(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	p, cnt := testPipeline(t, testConfig(), st, logs)
	unknown := validRow(t)
	unknown.routeID = mustUUID(t, "01938f4e-1a00-7000-8000-0000000000ff")
	for i := 0; i < 5; i++ {
		cnt.received.Add(1)
		p.enqueue(validRow(t))
	}
	cnt.received.Add(1)
	p.enqueue(unknown)
	p.process(context.Background(), takeAll(p))

	if st.writes != 1 || len(st.committed) != 1 {
		t.Fatalf("writes %d", st.writes)
	}
	b := st.committed[0]
	if len(b.rows) != 5 || cnt.written.Load() != 5 || cnt.unattributed.Load() != 1 || cnt.batchesWritten.Load() != 1 {
		t.Fatalf("rows %d written %d unattributed %d", len(b.rows), cnt.written.Load(), cnt.unattributed.Load())
	}
	for _, r := range b.rows {
		if r.owner.environmentID.String() != tEnv || r.owner.organizationID.String() != tOrg {
			t.Fatal("row not attributed from the routes lookup")
		}
	}
	if b.stats.received != 6 || b.stats.written != 5 || b.stats.unattributed != 1 || b.stats.batchesWritten != 1 {
		t.Fatalf("stats delta %+v", b.stats)
	}
	if !invariantHolds(cnt, len(p.queue)) {
		t.Fatal("invariant")
	}

	// Second batch: cached route, only the new counts in the stats delta.
	cnt.received.Add(1)
	p.enqueue(validRow(t))
	cnt.received.Add(1)
	p.enqueue(unknown)
	p.process(context.Background(), takeAll(p))
	if st.lookups != 1 {
		t.Fatalf("lookups %d: hits and misses must both be cached", st.lookups)
	}
	if d := st.committed[1].stats; d.received != 2 || d.written != 1 || d.unattributed != 1 {
		t.Fatalf("second delta %+v", d)
	}
	rows, aggs, stats := st.totals()
	if rows != 6 || aggs != 6 || stats.received != 8 || stats.written != 6 {
		t.Fatalf("totals rows %d aggs %d stats %+v", rows, aggs, stats)
	}
}

func TestProcessRetriesBeforeCommitThenDrops(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	st.writeErr = []error{errInjected, errInjected}
	p, cnt := testPipeline(t, testConfig(), st, logs)
	var slept []time.Duration
	p.sleep = func(_ context.Context, d time.Duration) bool { slept = append(slept, d); return true }
	cnt.received.Add(3)
	for i := 0; i < 3; i++ {
		p.enqueue(validRow(t))
	}
	p.process(context.Background(), takeAll(p))
	if st.writes != 3 || cnt.written.Load() != 3 || cnt.droppedDBError.Load() != 0 {
		t.Fatalf("writes %d written %d", st.writes, cnt.written.Load())
	}
	if len(slept) != 2 || slept[0] != 250*time.Millisecond || slept[1] != time.Second {
		t.Fatalf("retry delays %v", slept)
	}

	// All attempts fail (1 + 3 retries) -> dropped_db_error, nothing written.
	st.writeErr = []error{errInjected, errInjected, errInjected, errInjected}
	st.lookupErr = nil
	slept = nil
	cnt.received.Add(2)
	p.enqueue(validRow(t))
	p.enqueue(validRow(t))
	p.process(context.Background(), takeAll(p))
	if cnt.droppedDBError.Load() != 2 || cnt.batchesFailed.Load() != 1 || len(st.committed) != 1 {
		t.Fatalf("dropped %d failed %d committed %d", cnt.droppedDBError.Load(), cnt.batchesFailed.Load(), len(st.committed))
	}
	if len(slept) != 3 || slept[2] != 2*time.Second {
		t.Fatalf("retry delays %v", slept)
	}
	if !strings.Contains(logs.String(), `"msg":"batch_failed"`) || strings.Contains(logs.String(), "injected") {
		t.Fatalf("batch_failed must be logged without the error text: %s", logs.String())
	}

	// The counters accrued while failing reach the database with the next commit.
	cnt.received.Add(1)
	p.enqueue(validRow(t))
	p.process(context.Background(), takeAll(p))
	_, _, stats := st.totals()
	if stats.droppedDBError != 2 || stats.batchesFailed != 1 || stats.received != 6 || stats.written != 4 {
		t.Fatalf("carried counters %+v", stats)
	}
	if !invariantHolds(cnt, 0) {
		t.Fatal("invariant")
	}
}

func TestProcessLookupFailureIsRetried(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	st.lookupErr = []error{errInjected}
	p, cnt := testPipeline(t, testConfig(), st, logs)
	cnt.received.Add(1)
	p.enqueue(validRow(t))
	p.process(context.Background(), takeAll(p))
	if st.lookups != 2 || cnt.written.Load() != 1 {
		t.Fatalf("lookups %d written %d", st.lookups, cnt.written.Load())
	}
}

// A failed COMMIT is never retried (no duplicate rows) and counts as
// commit_unknown (TEL-19, §14.5 step 5).
func TestProcessCommitErrorNotRetried(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	st.writeErr = []error{&commitError{err: errInjected}}
	p, cnt := testPipeline(t, testConfig(), st, logs)
	cnt.received.Add(4)
	for i := 0; i < 4; i++ {
		p.enqueue(validRow(t))
	}
	p.process(context.Background(), takeAll(p))
	if st.writes != 1 || cnt.commitUnknown.Load() != 4 || cnt.written.Load() != 0 || cnt.batchesFailed.Load() != 1 {
		t.Fatalf("writes %d commit_unknown %d", st.writes, cnt.commitUnknown.Load())
	}
	if !strings.Contains(logs.String(), `"stage":"commit"`) {
		t.Fatal("commit failure not logged with stage")
	}
	if !invariantHolds(cnt, 0) {
		t.Fatal("invariant")
	}
}

func TestHeartbeatIsStatsOnly(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	p, cnt := testPipeline(t, testConfig(), st, logs)
	cnt.messagesRejected.Add(1)
	p.process(context.Background(), nil)
	if len(st.committed) != 1 || len(st.committed[0].rows) != 0 || len(st.committed[0].aggKeys) != 0 {
		t.Fatal("heartbeat must write a stats-only transaction")
	}
	if st.committed[0].stats.messagesRejected != 1 || st.committed[0].stats.batchesWritten != 0 || cnt.batchesWritten.Load() != 0 {
		t.Fatalf("heartbeat stats %+v", st.committed[0].stats)
	}
	if cnt.lastWriteUnixNs.Load() == 0 {
		t.Fatal("last write time not set")
	}
}

// TEL-06: a burst far above the queue capacity while the database is stuck:
// the queue stays bounded, the overflow is dropped and counted, nothing
// blocks the producer, and the invariant holds once everything settled.
func TestTEL06BurstOverCapacity(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	st.block = make(chan struct{})
	c := testConfig()
	c.queueCapacity = 100
	c.batchMaxEntries = 50
	c.batchMaxWait = 100 * time.Millisecond
	p, cnt := testPipeline(t, c, st, logs)
	s := &alsServer{logName: defaultLogName, cnt: cnt, pipe: p, log: p.log, now: time.Now}

	stop := make(chan struct{})
	done := make(chan struct{})
	go func() { p.run(stop); close(done) }()

	now := time.Now()
	start := time.Now()
	e := entry(t, now)
	for i := 0; i < 20000; i++ {
		s.ingest(entryList(e))
		if len(p.queue) > c.queueCapacity {
			t.Fatalf("queue grew to %d", len(p.queue))
		}
	}
	if time.Since(start) > 10*time.Second {
		t.Fatal("ingest blocked on a stuck database")
	}
	if cnt.droppedQueueFull.Load() < 20000-int64(c.queueCapacity)-int64(c.batchMaxEntries) {
		t.Fatalf("dropped %d", cnt.droppedQueueFull.Load())
	}
	// The writer holds one batch in flight (blocked in the store) and the
	// queue is full: wait for that state, then check the invariant.
	for i := 0; i < 500 && cnt.inFlight.Load() != int64(c.batchMaxEntries); i++ {
		time.Sleep(10 * time.Millisecond)
	}
	if cnt.inFlight.Load() != int64(c.batchMaxEntries) || !invariantHolds(cnt, len(p.queue)) {
		t.Fatalf("invariant during the burst: in flight %d queued %d %+v", cnt.inFlight.Load(), len(p.queue), cnt.snapshot())
	}
	close(st.block)
	close(stop)
	select {
	case <-done:
	case <-time.After(15 * time.Second):
		t.Fatal("writer did not drain and stop")
	}
	if len(p.queue) != 0 || cnt.inFlight.Load() != 0 || !invariantHolds(cnt, 0) {
		t.Fatalf("after drain: queue %d in flight %d", len(p.queue), cnt.inFlight.Load())
	}
	rows, _, stats := st.totals()
	if int64(rows) != cnt.written.Load() || stats.received != cnt.received.Load() || stats.droppedQueueFull != cnt.droppedQueueFull.Load() {
		t.Fatalf("database totals rows %d stats %+v vs counters %+v", rows, stats, cnt.snapshot())
	}
}

// Shutdown with entries still queued and a database that never answers in
// time: whatever is not written within the drain window is counted.
func TestDrainCountsLeftovers(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	st.writeErr = []error{errInjected, errInjected, errInjected, errInjected, errInjected, errInjected, errInjected, errInjected}
	c := testConfig()
	c.batchMaxEntries = 2
	p, cnt := testPipeline(t, c, st, logs)
	p.sleep = sleepCtx
	cnt.received.Add(5)
	for i := 0; i < 5; i++ {
		p.enqueue(validRow(t))
	}
	p.drain()
	if len(p.queue) != 0 || !invariantHolds(cnt, 0) {
		t.Fatalf("queue %d, counters %+v", len(p.queue), cnt.snapshot())
	}
	if cnt.written.Load()+cnt.droppedDBError.Load()+cnt.droppedQueueFull.Load() != 5 {
		t.Fatalf("leftovers not counted: %+v", cnt.snapshot())
	}
}

func TestCollectBatchBounds(t *testing.T) {
	logs := &syncBuffer{}
	c := testConfig()
	c.batchMaxEntries = 3
	c.batchMaxWait = 50 * time.Millisecond
	p, _ := testPipeline(t, c, newFakeStore(t), logs)
	for i := 0; i < 5; i++ {
		p.enqueue(validRow(t))
	}
	first := <-p.queue
	b := p.collect(first, make(chan struct{}))
	if len(b) != 3 || len(p.queue) != 2 {
		t.Fatalf("batch %d left %d", len(b), len(p.queue))
	}
	first = <-p.queue
	start := time.Now()
	b = p.collect(first, make(chan struct{}))
	if len(b) != 2 || time.Since(start) < 40*time.Millisecond {
		t.Fatalf("partial batch %d after %v", len(b), time.Since(start))
	}
}

func TestRouteCache(t *testing.T) {
	now := time.Unix(1000, 0)
	c := newRouteCache(2, func() time.Time { return now })
	a, b, d := mustUUID(t, tRoute), mustUUID(t, tEnv), mustUUID(t, tOrg)
	o := routeOwner{environmentID: b, organizationID: d}
	if _, _, cached := c.lookup(a); cached {
		t.Fatal("empty cache hit")
	}
	c.storeHit(a, o)
	if got, known, cached := c.lookup(a); !cached || !known || got != o {
		t.Fatal("positive entry")
	}
	c.storeMiss(b)
	if _, known, cached := c.lookup(b); !cached || known {
		t.Fatal("negative entry")
	}
	now = now.Add(negativeTTL + time.Second)
	if _, _, cached := c.lookup(b); cached {
		t.Fatal("negative entry must expire after 60 s")
	}
	if _, known, _ := c.lookup(a); !known {
		t.Fatal("positive entries never expire")
	}
	c.storeHit(b, o)
	c.storeHit(d, o)
	if c.pos.len() != 2 {
		t.Fatalf("LRU not bounded: %d", c.pos.len())
	}
	if _, _, cached := c.lookup(a); cached {
		t.Fatal("least recently used entry not evicted")
	}
}
