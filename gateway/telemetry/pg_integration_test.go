//go:build pgintegration

// Real-Postgres tests (TEL-19, TEL-14). Not compiled by the plain `go test`
// (build tag), so they are never skipped: the gateway smoke builds this test
// binary into the `pgtest` image target and runs it on the smoke stack's `db`
// network against postgres:18.7 (gateway/envoy/ci/smoke-p4.sh), the same
// mechanism as the policy service's redisintegration tests. Configuration:
//
//	APISHIELD_TEST_PG_HOST               host (port 5432)
//	APISHIELD_TEST_PG_ADMIN_USER         superuser (creates a throwaway database)
//	APISHIELD_TEST_PG_ADMIN_PASSWORD
//	APISHIELD_TEST_PG_TELEMETRY_PASSWORD password for apishield_telemetry (the
//	                                     same value the running receiver uses)
//
// Each run creates its own database telemetry_it_<n>, applies
// testdata/schema.sql (DOMAIN_MODEL §7) and the §14.9 grants, writes through
// the real pgStore as apishield_telemetry, checks as the superuser and drops
// the database.
package main

import (
	"context"
	_ "embed"
	"errors"
	"fmt"
	"net/url"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgconn"
	"google.golang.org/protobuf/types/known/timestamppb"
	"google.golang.org/protobuf/types/known/wrapperspb"
)

//go:embed testdata/schema.sql
var schemaSQL string

//go:embed testdata/role-db.sql
var roleDBSQL string

func mustEnv(t *testing.T, k string) string {
	t.Helper()
	v := os.Getenv(k)
	if v == "" {
		t.Fatalf("%s is required for the pgintegration tests", k)
	}
	return v
}

type pgEnv struct {
	db    string
	admin *pgx.Conn
	cfg   *config
}

func adminDSN(t *testing.T, db string) string {
	user := url.UserPassword(mustEnv(t, "APISHIELD_TEST_PG_ADMIN_USER"), mustEnv(t, "APISHIELD_TEST_PG_ADMIN_PASSWORD"))
	u := url.URL{
		Scheme:   "postgres",
		User:     user,
		Host:     mustEnv(t, "APISHIELD_TEST_PG_HOST") + ":5432",
		Path:     "/" + db,
		RawQuery: "sslmode=disable&connect_timeout=5",
	}
	return u.String()
}

func simple(t *testing.T, c *pgx.Conn, sql string) {
	t.Helper()
	if _, err := c.PgConn().Exec(context.Background(), sql).ReadAll(); err != nil {
		t.Fatalf("exec failed: %v\n%s", err, sql)
	}
}

// setupPG creates the throwaway database with the §7 schema and the exact
// §14.9 role set-up.
func setupPG(t *testing.T) *pgEnv {
	t.Helper()
	ctx := context.Background()
	db := fmt.Sprintf("telemetry_it_%d", time.Now().UnixNano())
	root, err := pgx.Connect(ctx, adminDSN(t, "postgres"))
	if err != nil {
		t.Fatal(err)
	}
	defer root.Close(ctx)
	simple(t, root, "CREATE DATABASE "+db)
	t.Cleanup(func() {
		c, err := pgx.Connect(context.Background(), adminDSN(t, "postgres"))
		if err == nil {
			_, _ = c.Exec(context.Background(), "DROP DATABASE IF EXISTS "+db+" WITH (FORCE)")
			c.Close(context.Background())
		}
	})
	// §14.9 part 1, with the password passed as a parameter (never inlined by us).
	var create, alter string
	pw := mustEnv(t, "APISHIELD_TEST_PG_TELEMETRY_PASSWORD")
	if err := root.QueryRow(ctx, `SELECT format('CREATE ROLE apishield_telemetry LOGIN PASSWORD %L', $1::text),
		format('ALTER ROLE apishield_telemetry WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 8 PASSWORD %L', $1::text)`,
		pw).Scan(&create, &alter); err != nil {
		t.Fatal(err)
	}
	var exists bool
	if err := root.QueryRow(ctx, `SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'apishield_telemetry')`).Scan(&exists); err != nil {
		t.Fatal(err)
	}
	if !exists {
		simple(t, root, create)
	}
	simple(t, root, alter)
	simple(t, root, `ALTER ROLE apishield_telemetry SET statement_timeout = '5s'`)
	simple(t, root, `ALTER ROLE apishield_telemetry SET search_path = public`)
	simple(t, root, "GRANT CONNECT ON DATABASE "+db+" TO apishield_telemetry")

	admin, err := pgx.Connect(ctx, adminDSN(t, db))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { admin.Close(context.Background()) })
	simple(t, admin, schemaSQL)
	simple(t, admin, "BEGIN;\n"+roleDBSQL+"\nCOMMIT;")

	cfg := testConfig()
	cfg.dbHost = mustEnv(t, "APISHIELD_TEST_PG_HOST")
	cfg.dbPort = 5432
	cfg.dbName = db
	cfg.dbUser = defaultDBUser
	cfg.dbPassword = pw
	cfg.dbRetries = 1
	return &pgEnv{db: db, admin: admin, cfg: cfg}
}

func (e *pgEnv) store(t *testing.T) *pgStore {
	t.Helper()
	s, err := newPGStore(context.Background(), e.cfg)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(s.close)
	return s
}

func (e *pgEnv) count(t *testing.T, sql string, args ...any) int64 {
	t.Helper()
	var n int64
	if err := e.admin.QueryRow(context.Background(), sql, args...).Scan(&n); err != nil {
		t.Fatalf("%s: %v", sql, err)
	}
	return n
}

func (e *pgEnv) addRoute(t *testing.T) {
	t.Helper()
	if _, err := e.admin.Exec(context.Background(),
		`INSERT INTO routes (id, organization_id, environment_id, name) VALUES ($1, $2, $3, 'secret-route-name')`,
		tRoute, tOrg, tEnv); err != nil {
		t.Fatal(err)
	}
}

// countingStore wraps the real store to count transactions.
type countingStore struct {
	*pgStore
	writes int
}

func (c *countingStore) writeBatch(ctx context.Context, b *txBatch) error {
	c.writes++
	return c.pgStore.writeBatch(ctx, b)
}

var reqSeq atomic.Int64

// rowsAt maps n real entries (path + "?q=1", so has_query is true).
func rowsAt(t *testing.T, n int, at time.Time, status uint32, path string) []row {
	t.Helper()
	out := make([]row, 0, n)
	for i := 0; i < n; i++ {
		e := entry(t, time.Now())
		e.CommonProperties.StartTime = timestamppb.New(at)
		e.Request.RequestId = fmt.Sprintf("00000000-0000-4000-8000-%012d", reqSeq.Add(1))
		e.Request.Path = path + "?q=1"
		e.Response.ResponseCode = wrapperspb.UInt32(status)
		r, oc, why := mapEntry(e, time.Now())
		if oc != outcomeOK {
			t.Fatalf("entry not OK: %s", why)
		}
		out = append(out, r)
	}
	return out
}

func feed(p *pipeline, rows []row) {
	for _, r := range rows {
		p.cnt.received.Add(1)
		p.enqueue(r)
	}
	p.process(context.Background(), takeAll(p))
}

// TEL-19: request_logs count equals summed metric_aggregates.request_count
// per (route, minute, class); Σ bucket_counts = request_count; stats rows add
// up; repeated batches upsert-add.
func TestTEL19OneTransactionPerBatch(t *testing.T) {
	pe := setupPG(t)
	pe.addRoute(t)
	logs := &syncBuffer{}
	p, cnt := testPipeline(t, pe.cfg, pe.store(t), logs)
	minute := time.Now().UTC().Truncate(time.Minute).Add(-time.Minute)

	feed(p, append(rowsAt(t, 100, minute.Add(5*time.Second), 200, "/v1/a"), rowsAt(t, 37, minute.Add(10*time.Second), 503, "/v1/b")...))
	feed(p, rowsAt(t, 13, minute.Add(20*time.Second), 200, "/v1/c"))
	unknown := rowsAt(t, 2, minute, 200, "/v1/unknown")
	for i := range unknown {
		unknown[i].routeID = mustUUID(t, "01938f4e-1a00-7000-8000-0000000000aa")
	}
	feed(p, unknown)

	if cnt.written.Load() != 150 || cnt.unattributed.Load() != 2 || cnt.droppedDBError.Load() != 0 {
		t.Fatalf("counters %+v (logs %s)", cnt.snapshot(), logs.String())
	}
	if n := pe.count(t, `SELECT count(*) FROM request_logs`); n != 150 {
		t.Fatalf("request_logs %d", n)
	}
	if n := pe.count(t, `SELECT count(*) FROM metric_aggregates`); n != 2 {
		t.Fatalf("metric_aggregates rows %d, want 2 (one minute, classes 2 and 5)", n)
	}
	if n := pe.count(t, `SELECT request_count FROM metric_aggregates WHERE status_class = 2`); n != 113 {
		t.Fatalf("class 2 count %d", n)
	}
	if n := pe.count(t, `SELECT request_count FROM metric_aggregates WHERE status_class = 5`); n != 37 {
		t.Fatalf("class 5 count %d", n)
	}
	// Per-key equality with the logs, and Σ buckets = request_count.
	if n := pe.count(t, `SELECT count(*) FROM metric_aggregates m WHERE m.request_count <> (
		SELECT count(*) FROM request_logs r WHERE r.environment_id = m.environment_id AND r.route_id = m.route_id
		AND r.status_class = m.status_class
		AND date_bin('1 minute', r.occurred_at, TIMESTAMPTZ '2000-01-01 00:00:00+00') = m.bucket_start)
		OR m.request_count <> (SELECT sum(c) FROM unnest(m.bucket_counts) c)`); n != 0 {
		t.Fatalf("%d aggregate rows disagree with request_logs", n)
	}
	if n := pe.count(t, `SELECT count(*) FROM request_logs WHERE path NOT IN ('/v1/a','/v1/b','/v1/c') OR NOT has_query OR request_id IS NULL`); n != 0 {
		t.Fatalf("%d rows with unexpected path/has_query", n)
	}
	if n := pe.count(t, `SELECT count(*) FROM request_logs WHERE consumer_id::text = $1 AND jwt_sub = 'user-1' AND service_id::text = $2`, tConsumer, tService); n != 150 {
		t.Fatalf("identity columns on %d rows", n)
	}
	if n := pe.count(t, `SELECT sum(entries_written) FROM telemetry_ingestion_stats`); n != 150 {
		t.Fatalf("stats written %d", n)
	}
	if n := pe.count(t, `SELECT sum(entries_unattributed) + sum(entries_received) FROM telemetry_ingestion_stats`); n != 2+152 {
		t.Fatalf("stats received+unattributed %d", n)
	}
	if n := pe.count(t, `SELECT sum(batches_written) FROM telemetry_ingestion_stats`); n != 3 {
		t.Fatalf("stats batches %d", n)
	}
}

// TEL-19: a failure before COMMIT leaves nothing behind (no row, no
// aggregate), and the batch is retried.
func TestTEL19FailureBeforeCommitLeavesNothing(t *testing.T) {
	pe := setupPG(t)
	pe.addRoute(t)
	cs := &countingStore{pgStore: pe.store(t)}
	p, cnt := testPipeline(t, pe.cfg, cs, &syncBuffer{})
	rows := rowsAt(t, 5, time.Now().Add(-time.Second), 200, "/v1/ok")
	rows[4].details = optString{"bad detail with spaces", true} // violates request_logs_details_format
	feed(p, rows)
	if cs.writes != 2 || cnt.droppedDBError.Load() != 5 || cnt.batchesFailed.Load() != 1 {
		t.Fatalf("writes %d dropped %d", cs.writes, cnt.droppedDBError.Load())
	}
	if n := pe.count(t, `SELECT count(*) FROM request_logs`) + pe.count(t, `SELECT count(*) FROM metric_aggregates`) +
		pe.count(t, `SELECT count(*) FROM telemetry_ingestion_stats`); n != 0 {
		t.Fatalf("%d rows left after a rolled-back batch", n)
	}
	feed(p, rowsAt(t, 1, time.Now().Add(-time.Second), 200, "/v1/ok"))
	if n := pe.count(t, `SELECT sum(entries_dropped_db_error) FROM telemetry_ingestion_stats`); n != 5 {
		t.Fatalf("carried dropped_db_error %d", n)
	}
}

// TEL-19: a failed COMMIT is never retried. A deferred constraint trigger
// makes COMMIT itself fail.
func TestTEL19CommitFailureNotRetried(t *testing.T) {
	pe := setupPG(t)
	pe.addRoute(t)
	simple(t, pe.admin, `CREATE FUNCTION it_commit_fail() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.path = '/commit-fail' THEN RAISE EXCEPTION 'deferred failure' USING ERRCODE = '23514'; END IF;
  RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER it_commit_fail AFTER INSERT ON request_logs
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION it_commit_fail();`)
	cs := &countingStore{pgStore: pe.store(t)}
	logs := &syncBuffer{}
	p, cnt := testPipeline(t, pe.cfg, cs, logs)
	feed(p, rowsAt(t, 3, time.Now().Add(-time.Second), 200, "/commit-fail"))
	if cs.writes != 1 || cnt.commitUnknown.Load() != 3 || cnt.droppedDBError.Load() != 0 {
		t.Fatalf("writes %d commit_unknown %d dropped %d", cs.writes, cnt.commitUnknown.Load(), cnt.droppedDBError.Load())
	}
	if n := pe.count(t, `SELECT count(*) FROM request_logs`); n != 0 {
		t.Fatalf("%d rows after failed commit", n)
	}
	if !strings.Contains(logs.String(), `"stage":"commit"`) || !strings.Contains(logs.String(), `"sqlstate":"23514"`) {
		t.Fatalf("commit failure log: %s", logs.String())
	}
}

// TEL-14: the role can do exactly what §14.9 grants.
func TestTEL14RoleScope(t *testing.T) {
	pe := setupPG(t)
	pe.addRoute(t)
	ctx := context.Background()
	tel, err := pgx.Connect(ctx, dsn(pe.cfg))
	if err != nil {
		t.Fatal(err)
	}
	defer tel.Close(ctx)

	var env string
	if err := tel.QueryRow(ctx, `SELECT environment_id::text FROM routes WHERE id = $1`, tRoute).Scan(&env); err != nil || env != tEnv {
		t.Fatalf("allowed routes lookup: %v %s", err, env)
	}
	if err := tel.QueryRow(ctx, `SELECT id, environment_id, organization_id FROM routes LIMIT 1`).Scan(new(any), new(any), new(any)); err != nil {
		t.Fatalf("allowed column set: %v", err)
	}
	denied := []string{
		`SELECT * FROM users`,
		`SELECT * FROM api_keys`,
		`SELECT * FROM audit_logs`,
		`SELECT * FROM request_logs`,
		`SELECT count(*) FROM request_logs`,
		`SELECT name FROM routes`,
		`SELECT * FROM routes`,
		`UPDATE request_logs SET path = '/x'`,
		`DELETE FROM request_logs`,
		`TRUNCATE request_logs`,
		`DELETE FROM metric_aggregates`,
		`DELETE FROM telemetry_ingestion_stats`,
		`INSERT INTO routes (id, organization_id, environment_id) VALUES (gen_random_uuid(), gen_random_uuid(), gen_random_uuid())`,
		`CREATE TABLE should_fail (id int)`,
	}
	for _, sql := range denied {
		_, err := tel.Exec(ctx, sql)
		var pgErr *pgconn.PgError
		if !errors.As(err, &pgErr) || pgErr.Code != "42501" {
			t.Fatalf("%s: want SQLSTATE 42501, got %v", sql, err)
		}
	}
	var timeout string
	if err := tel.QueryRow(ctx, `SHOW statement_timeout`).Scan(&timeout); err != nil || timeout != "5s" {
		t.Fatalf("statement_timeout %q %v", timeout, err)
	}
	var limit int
	if err := pe.admin.QueryRow(ctx, `SELECT rolconnlimit FROM pg_roles WHERE rolname = 'apishield_telemetry'`).Scan(&limit); err != nil || limit != 8 {
		t.Fatalf("connection limit %d %v", limit, err)
	}
	// COPY needs only INSERT (pgx describes a SELECT but never executes it).
	logs := &syncBuffer{}
	p, cnt := testPipeline(t, pe.cfg, pe.store(t), logs)
	feed(p, rowsAt(t, 2, time.Now().Add(-time.Second), 200, "/v1/copy"))
	if cnt.written.Load() != 2 {
		t.Fatalf("COPY as apishield_telemetry failed: %s", logs.String())
	}
	t.Log("pgx CopyFrom works as apishield_telemetry without SELECT on request_logs")
}
