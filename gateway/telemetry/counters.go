package main

import "sync/atomic"

// Per-process cumulative counters (GATEWAY_CONTRACT §14.3, DOMAIN_MODEL §7.4).
//
// Invariant (TEL-06): received = written + unattributed + invalid +
// droppedQueueFull + droppedDBError + commitUnknown + queued + inFlight, where
// inFlight counts entries taken from the queue whose outcome is not counted yet.
type counters struct {
	received         atomic.Int64
	written          atomic.Int64
	unattributed     atomic.Int64
	invalid          atomic.Int64
	droppedQueueFull atomic.Int64
	droppedDBError   atomic.Int64
	commitUnknown    atomic.Int64
	messagesRejected atomic.Int64
	batchesWritten   atomic.Int64
	batchesFailed    atomic.Int64
	inFlight         atomic.Int64
	streamsActive    atomic.Int64
	lastWriteUnixNs  atomic.Int64
}

// snapshot is a plain copy of the persisted counter set (the
// telemetry_ingestion_stats columns).
type snapshot struct {
	received         int64
	written          int64
	unattributed     int64
	invalid          int64
	droppedQueueFull int64
	droppedDBError   int64
	commitUnknown    int64
	messagesRejected int64
	batchesWritten   int64
	batchesFailed    int64
}

func (c *counters) snapshot() snapshot {
	return snapshot{
		received:         c.received.Load(),
		written:          c.written.Load(),
		unattributed:     c.unattributed.Load(),
		invalid:          c.invalid.Load(),
		droppedQueueFull: c.droppedQueueFull.Load(),
		droppedDBError:   c.droppedDBError.Load(),
		commitUnknown:    c.commitUnknown.Load(),
		messagesRejected: c.messagesRejected.Load(),
		batchesWritten:   c.batchesWritten.Load(),
		batchesFailed:    c.batchesFailed.Load(),
	}
}

func (s snapshot) sub(o snapshot) snapshot {
	return snapshot{
		received:         s.received - o.received,
		written:          s.written - o.written,
		unattributed:     s.unattributed - o.unattributed,
		invalid:          s.invalid - o.invalid,
		droppedQueueFull: s.droppedQueueFull - o.droppedQueueFull,
		droppedDBError:   s.droppedDBError - o.droppedDBError,
		commitUnknown:    s.commitUnknown - o.commitUnknown,
		messagesRejected: s.messagesRejected - o.messagesRejected,
		batchesWritten:   s.batchesWritten - o.batchesWritten,
		batchesFailed:    s.batchesFailed - o.batchesFailed,
	}
}

func (s snapshot) add(o snapshot) snapshot {
	return snapshot{
		received:         s.received + o.received,
		written:          s.written + o.written,
		unattributed:     s.unattributed + o.unattributed,
		invalid:          s.invalid + o.invalid,
		droppedQueueFull: s.droppedQueueFull + o.droppedQueueFull,
		droppedDBError:   s.droppedDBError + o.droppedDBError,
		commitUnknown:    s.commitUnknown + o.commitUnknown,
		messagesRejected: s.messagesRejected + o.messagesRejected,
		batchesWritten:   s.batchesWritten + o.batchesWritten,
		batchesFailed:    s.batchesFailed + o.batchesFailed,
	}
}

func (s snapshot) isZero() bool { return s == snapshot{} }

// fields is the counter set for the `summary` log event.
func (s snapshot) fields() map[string]any {
	return map[string]any{
		"entries_received":           s.received,
		"entries_written":            s.written,
		"entries_unattributed":       s.unattributed,
		"entries_invalid":            s.invalid,
		"entries_dropped_queue_full": s.droppedQueueFull,
		"entries_dropped_db_error":   s.droppedDBError,
		"entries_commit_unknown":     s.commitUnknown,
		"messages_rejected":          s.messagesRejected,
		"batches_written":            s.batchesWritten,
		"batches_failed":             s.batchesFailed,
	}
}
