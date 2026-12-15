package main

import (
	"context"
	"errors"
	"fmt"
	"net"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgconn"
	"github.com/jackc/pgx/v5/pgtype"
	"github.com/jackc/pgx/v5/pgxpool"
)

// Postgres access (GATEWAY_CONTRACT §14.5 steps 3-4, DOMAIN_MODEL §7.1-§7.4).
// The receiver writes exactly these columns and nothing else, as the role
// apishield_telemetry (§14.9): INSERT on request_logs, SELECT/INSERT/UPDATE on
// metric_aggregates and telemetry_ingestion_stats, SELECT (id,
// environment_id, organization_id) on routes.

// store is what the writer needs from the database (faked in unit tests).
type store interface {
	lookupRoutes(ctx context.Context, ids []uuid16) (map[uuid16]routeOwner, error)
	// writeBatch runs one transaction: COPY rows, upsert aggs, upsert stats.
	// A *commitError means COMMIT was sent and its outcome is unknown.
	writeBatch(ctx context.Context, b *txBatch) error
}

// commitError marks a failure of COMMIT itself (never retried, §14.5 step 5).
type commitError struct{ err error }

func (e *commitError) Error() string { return "commit: " + e.err.Error() }
func (e *commitError) Unwrap() error { return e.err }

// attributedRow is a row with its owner resolved.
type attributedRow struct {
	row
	owner routeOwner
}

// aggKey: bucketStart is the UTC minute in unix seconds.
type aggKey struct {
	environmentID uuid16
	routeID       uuid16
	bucketStart   int64
	statusClass   int16
}

type aggregate struct {
	organizationID uuid16
	requestCount   int64
	durationSumUS  int64
	buckets        [bucketCount]int64
}

// txBatch is everything one transaction writes (aggKeys in a deterministic order).
type txBatch struct {
	rows      []attributedRow
	aggKeys   []aggKey
	aggs      map[aggKey]*aggregate
	stats     snapshot
	statsTime time.Time
}

// aggregateRows pre-aggregates rows per (environment, route, minute, class)
// (DOMAIN_MODEL §7.2): keys are unique within the upsert statement.
func aggregateRows(rows []attributedRow) ([]aggKey, map[aggKey]*aggregate) {
	aggs := make(map[aggKey]*aggregate)
	var keys []aggKey
	for i := range rows {
		r := &rows[i]
		k := aggKey{
			environmentID: r.owner.environmentID,
			routeID:       r.routeID,
			bucketStart:   r.occurredAt.UTC().Truncate(time.Minute).Unix(),
			statusClass:   r.statusClass,
		}
		a, ok := aggs[k]
		if !ok {
			a = &aggregate{organizationID: r.owner.organizationID}
			aggs[k] = a
			keys = append(keys, k)
		}
		a.requestCount++
		a.durationSumUS += int64(r.durationUS)
		a.buckets[bucketIndex(int64(r.durationUS))]++
	}
	return keys, aggs
}

// ------------------------------------------------------------------ pgStore

type pgStore struct {
	pool *pgxpool.Pool
}

// dsn builds the connection string without ever logging it.
func dsn(c *config) string {
	u := url.URL{
		Scheme: "postgres",
		User:   url.UserPassword(c.dbUser, c.dbPassword),
		Host:   net.JoinHostPort(c.dbHost, strconv.Itoa(c.dbPort)),
		Path:   "/" + c.dbName,
	}
	q := url.Values{}
	q.Set("sslmode", "disable")
	q.Set("application_name", "apishield-telemetry")
	q.Set("connect_timeout", "2")
	u.RawQuery = q.Encode()
	return u.String()
}

func newPGStore(ctx context.Context, c *config) (*pgStore, error) {
	pc, err := pgxpool.ParseConfig(dsn(c))
	if err != nil {
		// Never wrap err: it can echo the connection string.
		return nil, errors.New("invalid database configuration")
	}
	pc.MaxConns = 2
	pc.MinConns = 0
	pc.ConnConfig.ConnectTimeout = 2 * time.Second
	pool, err := pgxpool.NewWithConfig(ctx, pc)
	if err != nil {
		return nil, errors.New("could not create the database pool")
	}
	return &pgStore{pool: pool}, nil
}

func (p *pgStore) close() { p.pool.Close() }

func pgUUID(u uuid16) pgtype.UUID { return pgtype.UUID{Bytes: u, Valid: true} }

func pgOptUUID(u optUUID) pgtype.UUID { return pgtype.UUID{Bytes: u.v, Valid: u.ok} }

func pgOptText(s optString) pgtype.Text { return pgtype.Text{String: s.v, Valid: s.ok} }

func (p *pgStore) lookupRoutes(ctx context.Context, ids []uuid16) (map[uuid16]routeOwner, error) {
	arg := make([]pgtype.UUID, len(ids))
	for i, id := range ids {
		arg[i] = pgUUID(id)
	}
	rows, err := p.pool.Query(ctx,
		`SELECT id, environment_id, organization_id FROM routes WHERE id = ANY($1::uuid[])`, arg)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	out := make(map[uuid16]routeOwner, len(ids))
	for rows.Next() {
		var id, env, org pgtype.UUID
		if err := rows.Scan(&id, &env, &org); err != nil {
			return nil, err
		}
		if id.Valid && env.Valid && org.Valid {
			out[id.Bytes] = routeOwner{environmentID: env.Bytes, organizationID: org.Bytes}
		}
	}
	return out, rows.Err()
}

var copyColumns = []string{
	"organization_id", "environment_id", "route_id", "service_id", "consumer_id",
	"jwt_sub", "occurred_at", "request_id", "method", "path", "path_truncated", "has_query", "status", "status_class",
	"duration_us", "request_bytes", "response_bytes", "upstream_attempts", "response_flags",
	"response_code_details", "user_agent", "request_content_type", "response_content_type",
}

func copyValues(r *attributedRow) []any {
	attempts := pgtype.Int2{Int16: r.upstreamAttempts, Valid: r.upstreamAttempts > 0}
	return []any{
		pgUUID(r.owner.organizationID), pgUUID(r.owner.environmentID), pgUUID(r.routeID),
		pgOptUUID(r.serviceID), pgOptUUID(r.consumerID), pgOptText(r.jwtSub),
		r.occurredAt, pgUUID(r.requestID), r.method, r.path, r.pathTruncated, r.hasQuery,
		r.status, r.statusClass, r.durationUS, r.requestBytes, r.responseBytes, attempts,
		r.responseFlags, pgOptText(r.details), pgOptText(r.userAgent),
		pgOptText(r.reqContentType), pgOptText(r.respContentType),
	}
}

// upsertSQL builds the DOMAIN_MODEL §7.2 statement for n rows.
func upsertSQL(n int) string {
	var b strings.Builder
	b.WriteString(`INSERT INTO metric_aggregates AS m (organization_id, environment_id, route_id, bucket_start,
  status_class, boundary_set, request_count, duration_sum_us, bucket_counts)
VALUES `)
	for i := 0; i < n; i++ {
		if i > 0 {
			b.WriteString(", ")
		}
		o := i * 8
		fmt.Fprintf(&b, "($%d::uuid, $%d::uuid, $%d::uuid, $%d::timestamptz, $%d::smallint, %d, $%d::bigint, $%d::bigint, $%d::bigint[])",
			o+1, o+2, o+3, o+4, o+5, boundarySet, o+6, o+7, o+8)
	}
	b.WriteString(`
ON CONFLICT (environment_id, route_id, bucket_start, status_class, boundary_set) DO UPDATE SET
  request_count   = m.request_count + EXCLUDED.request_count,
  duration_sum_us = m.duration_sum_us + EXCLUDED.duration_sum_us,
  bucket_counts   = ARRAY(SELECT a.c + b.c
                          FROM unnest(m.bucket_counts) WITH ORDINALITY AS a(c, i)
                          JOIN unnest(EXCLUDED.bucket_counts) WITH ORDINALITY AS b(c, i) USING (i)
                          ORDER BY i),
  updated_at      = now()`)
	return b.String()
}

func upsertArgs(keys []aggKey, aggs map[aggKey]*aggregate) []any {
	args := make([]any, 0, len(keys)*8+1)
	args = append(args, pgx.QueryExecModeDescribeExec)
	for _, k := range keys {
		a := aggs[k]
		args = append(args, pgUUID(a.organizationID), pgUUID(k.environmentID), pgUUID(k.routeID),
			time.Unix(k.bucketStart, 0).UTC(), k.statusClass, a.requestCount, a.durationSumUS, a.buckets[:])
	}
	return args
}

const statsSQL = `INSERT INTO telemetry_ingestion_stats AS s (bucket_start, entries_received, entries_written,
  entries_unattributed, entries_invalid, entries_dropped_queue_full, entries_dropped_db_error,
  entries_commit_unknown, messages_rejected, batches_written, batches_failed, last_write_at)
VALUES ($1::timestamptz, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12::timestamptz)
ON CONFLICT (bucket_start) DO UPDATE SET
  entries_received           = s.entries_received + EXCLUDED.entries_received,
  entries_written            = s.entries_written + EXCLUDED.entries_written,
  entries_unattributed       = s.entries_unattributed + EXCLUDED.entries_unattributed,
  entries_invalid            = s.entries_invalid + EXCLUDED.entries_invalid,
  entries_dropped_queue_full = s.entries_dropped_queue_full + EXCLUDED.entries_dropped_queue_full,
  entries_dropped_db_error   = s.entries_dropped_db_error + EXCLUDED.entries_dropped_db_error,
  entries_commit_unknown     = s.entries_commit_unknown + EXCLUDED.entries_commit_unknown,
  messages_rejected          = s.messages_rejected + EXCLUDED.messages_rejected,
  batches_written            = s.batches_written + EXCLUDED.batches_written,
  batches_failed             = s.batches_failed + EXCLUDED.batches_failed,
  last_write_at              = GREATEST(s.last_write_at, EXCLUDED.last_write_at)`

func statsArgs(st snapshot, t time.Time) []any {
	t = t.UTC()
	return []any{
		t.Truncate(time.Minute), st.received, st.written, st.unattributed, st.invalid,
		st.droppedQueueFull, st.droppedDBError, st.commitUnknown, st.messagesRejected,
		st.batchesWritten, st.batchesFailed, t,
	}
}

func (p *pgStore) writeBatch(ctx context.Context, b *txBatch) error {
	tx, err := p.pool.Begin(ctx)
	if err != nil {
		return err
	}
	committed := false
	defer func() {
		if !committed {
			_ = tx.Rollback(context.Background())
		}
	}()
	if len(b.rows) > 0 {
		src := make([][]any, len(b.rows))
		for i := range b.rows {
			src[i] = copyValues(&b.rows[i])
		}
		if _, err := tx.CopyFrom(ctx, pgx.Identifier{"request_logs"}, copyColumns, pgx.CopyFromRows(src)); err != nil {
			return err
		}
	}
	if len(b.aggKeys) > 0 {
		if _, err := tx.Exec(ctx, upsertSQL(len(b.aggKeys)), upsertArgs(b.aggKeys, b.aggs)...); err != nil {
			return err
		}
	}
	if _, err := tx.Exec(ctx, statsSQL, statsArgs(b.stats, b.statsTime)...); err != nil {
		return err
	}
	committed = true // from here on, the outcome may be unknown: never roll back or retry
	if err := tx.Commit(ctx); err != nil {
		return &commitError{err: err}
	}
	return nil
}

// sqlState extracts the loggable parts of a database error: the SQLSTATE and
// the constraint name. Never the message or detail (they can contain row
// values, §14.10.3).
func sqlState(err error) (string, string) {
	var pe *pgconn.PgError
	if errors.As(err, &pe) {
		return pe.Code, pe.ConstraintName
	}
	return "", ""
}
