package main

import (
	"context"
	"errors"
	"io"
	"path/filepath"
	"strings"
	"testing"
	"time"

	corev3 "github.com/envoyproxy/go-control-plane/envoy/config/core/v3"
	datav3 "github.com/envoyproxy/go-control-plane/envoy/data/accesslog/v3"
	accesslogv3 "github.com/envoyproxy/go-control-plane/envoy/service/accesslog/v3"
	"google.golang.org/grpc"
	"google.golang.org/grpc/codes"
	"google.golang.org/grpc/credentials/insecure"
	"google.golang.org/grpc/status"
	"google.golang.org/protobuf/encoding/protowire"
	"google.golang.org/protobuf/proto"
)

// The ALS stream contract (§14.4) over a real unix socket: identifier rules,
// tcp_logs rejection, undecodable messages (TEL-05) and graceful close.

type alsHarness struct {
	srv      *grpc.Server
	conn     *grpc.ClientConn
	cnt      *counters
	pipe     *pipeline
	logs     *syncBuffer
	shutdown chan struct{}
}

func newALSHarness(t *testing.T) *alsHarness {
	t.Helper()
	sock := filepath.Join(shortDir(t), "als.sock")
	l, err := listenUnix(sock)
	if err != nil {
		t.Fatal(err)
	}
	h := &alsHarness{logs: &syncBuffer{}, shutdown: make(chan struct{})}
	h.pipe, h.cnt = testPipeline(t, testConfig(), newFakeStore(t), h.logs)
	h.srv = grpc.NewServer(grpc.MaxRecvMsgSize(maxRecvMsgSize))
	accesslogv3.RegisterAccessLogServiceServer(h.srv, &alsServer{
		logName:  defaultLogName,
		cnt:      h.cnt,
		pipe:     h.pipe,
		log:      h.pipe.log,
		now:      time.Now,
		shutdown: h.shutdown,
	})
	go func() { _ = h.srv.Serve(l) }()
	h.conn, err = grpc.NewClient("unix://"+sock, grpc.WithTransportCredentials(insecure.NewCredentials()))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { h.conn.Close(); h.srv.Stop() })
	return h
}

func identifier(logName, node string) *accesslogv3.StreamAccessLogsMessage_Identifier {
	return &accesslogv3.StreamAccessLogsMessage_Identifier{LogName: logName, Node: &corev3.Node{Id: node}}
}

func httpMsg(id *accesslogv3.StreamAccessLogsMessage_Identifier, entries ...*datav3.HTTPAccessLogEntry) *accesslogv3.StreamAccessLogsMessage {
	return &accesslogv3.StreamAccessLogsMessage{
		Identifier: id,
		LogEntries: &accesslogv3.StreamAccessLogsMessage_HttpLogs{HttpLogs: &accesslogv3.StreamAccessLogsMessage_HTTPAccessLogEntries{LogEntry: entries}},
	}
}

// send streams msgs and returns the final status code.
func (h *alsHarness) send(t *testing.T, msgs ...*accesslogv3.StreamAccessLogsMessage) codes.Code {
	t.Helper()
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	st, err := accesslogv3.NewAccessLogServiceClient(h.conn).StreamAccessLogs(ctx)
	if err != nil {
		t.Fatal(err)
	}
	for _, m := range msgs {
		if err := st.Send(m); err != nil {
			break // the server already ended the stream; CloseAndRecv reports why
		}
	}
	_, err = st.CloseAndRecv()
	if endedOK(err) {
		return codes.OK
	}
	return status.Code(err)
}

// endedOK reports whether the server ended a client-streaming call with
// status OK. It never sends a response message, so the client sees io.EOF or
// (newer grpc-go) Internal "cardinality violation" instead of a response.
func endedOK(err error) bool {
	if err == nil || errors.Is(err, io.EOF) {
		return true
	}
	s := status.Convert(err)
	return s.Code() == codes.Internal && strings.Contains(s.Message(), "cardinality")
}

func waitFor(t *testing.T, what string, cond func() bool) {
	t.Helper()
	for i := 0; i < 300; i++ {
		if cond() {
			return
		}
		time.Sleep(10 * time.Millisecond)
	}
	t.Fatalf("timed out waiting for %s", what)
}

func TestStreamAcceptsEntries(t *testing.T) {
	h := newALSHarness(t)
	now := time.Now()
	noRoute := entry(t, now)
	noRoute.CommonProperties.RouteName = ""
	bad := entry(t, now)
	bad.Request.RequestId = "nope"
	code := h.send(t,
		httpMsg(identifier(defaultLogName, "apishield-gateway-1"), entry(t, now), noRoute),
		httpMsg(nil, entry(t, now), bad),
	)
	if code != codes.OK {
		t.Fatalf("stream ended with %v", code)
	}
	waitFor(t, "entries counted", func() bool { return h.cnt.received.Load() == 4 })
	if len(h.pipe.queue) != 2 || h.cnt.unattributed.Load() != 1 || h.cnt.invalid.Load() != 1 || h.cnt.messagesRejected.Load() != 0 {
		t.Fatalf("queue %d unattributed %d invalid %d rejected %d", len(h.pipe.queue), h.cnt.unattributed.Load(), h.cnt.invalid.Load(), h.cnt.messagesRejected.Load())
	}
	waitFor(t, "stream_closed", func() bool { return strings.Contains(h.logs.String(), `"msg":"stream_closed"`) })
	if !strings.Contains(h.logs.String(), `"node_id":"apishield-gateway-1"`) || !strings.Contains(h.logs.String(), `"entries":4`) {
		t.Fatalf("stream logs: %s", h.logs.String())
	}
}

func TestStreamIdentifierRules(t *testing.T) {
	now := time.Now()
	cases := []struct {
		name string
		msgs []*accesslogv3.StreamAccessLogsMessage
	}{
		{"missing identifier", []*accesslogv3.StreamAccessLogsMessage{httpMsg(nil, entry(t, now))}},
		{"wrong log name", []*accesslogv3.StreamAccessLogsMessage{httpMsg(identifier("other_log", "n1"), entry(t, now))}},
		{"bad node id", []*accesslogv3.StreamAccessLogsMessage{httpMsg(identifier(defaultLogName, "node with spaces"), entry(t, now))}},
		{"empty node id", []*accesslogv3.StreamAccessLogsMessage{httpMsg(identifier(defaultLogName, ""), entry(t, now))}},
		{"tcp logs", []*accesslogv3.StreamAccessLogsMessage{{
			Identifier: identifier(defaultLogName, "n1"),
			LogEntries: &accesslogv3.StreamAccessLogsMessage_TcpLogs{TcpLogs: &accesslogv3.StreamAccessLogsMessage_TCPAccessLogEntries{}},
		}}},
		{"no log entries", []*accesslogv3.StreamAccessLogsMessage{{Identifier: identifier(defaultLogName, "n1")}}},
	}
	for _, c := range cases {
		h := newALSHarness(t)
		if code := h.send(t, c.msgs...); code != codes.InvalidArgument {
			t.Fatalf("%s: code %v, want InvalidArgument", c.name, code)
		}
		if h.cnt.messagesRejected.Load() != 1 || len(h.pipe.queue) != 0 {
			t.Fatalf("%s: rejected %d queued %d", c.name, h.cnt.messagesRejected.Load(), len(h.pipe.queue))
		}
		if !strings.Contains(h.logs.String(), `"msg":"stream_rejected"`) {
			t.Fatalf("%s: no stream_rejected log", c.name)
		}
	}
}

// Entries enqueued before a bad message are kept (§14.4).
func TestStreamKeepsEarlierEntriesOnReject(t *testing.T) {
	h := newALSHarness(t)
	now := time.Now()
	code := h.send(t,
		httpMsg(identifier(defaultLogName, "n1"), entry(t, now)),
		&accesslogv3.StreamAccessLogsMessage{LogEntries: &accesslogv3.StreamAccessLogsMessage_TcpLogs{TcpLogs: &accesslogv3.StreamAccessLogsMessage_TCPAccessLogEntries{}}},
	)
	if code != codes.InvalidArgument || len(h.pipe.queue) != 1 || h.cnt.messagesRejected.Load() != 1 {
		t.Fatalf("code %v queued %d rejected %d", code, len(h.pipe.queue), h.cnt.messagesRejected.Load())
	}
}

// rawCodec sends pre-encoded bytes so the test can put invalid UTF-8 into a
// proto3 string field, exactly what a broken client could send.
type rawCodec struct{}

func (rawCodec) Marshal(v any) ([]byte, error) {
	b, ok := v.([]byte)
	if !ok {
		return nil, errors.New("rawCodec: not []byte")
	}
	return b, nil
}

func (rawCodec) Unmarshal(data []byte, v any) error {
	p, ok := v.(*[]byte)
	if !ok {
		return errors.New("rawCodec: not *[]byte")
	}
	*p = append([]byte(nil), data...)
	return nil
}

func (rawCodec) Name() string { return "proto" }

// TEL-05: an undecodable message ends the stream and counts in
// messages_rejected; the next stream is ingested normally.
//
// Real behaviour (grpc-go v1.85.0, stream.go serverStream.RecvMsg): the codec
// rejects invalid UTF-8 in a proto3 string, and RecvMsg itself writes status
// Internal ("grpc: failed to unmarshal the received message") before
// returning the error. The handler still receives that error and counts it
// (reject), but its InvalidArgument status is discarded because a status was
// already sent. So the client sees Internal, and the counter moves shortly
// after (it is incremented by the handler goroutine, hence waitFor).
func TestTEL05UndecodableMessageRejected(t *testing.T) {
	h := newALSHarness(t)
	// identifier { log_name: "\xff" } — invalid UTF-8 in a proto3 string.
	inner := protowire.AppendTag(nil, 2, protowire.BytesType)
	inner = protowire.AppendBytes(inner, []byte{0xff, 0xfe})
	raw := protowire.AppendTag(nil, 1, protowire.BytesType)
	raw = protowire.AppendBytes(raw, inner)
	if err := proto.Unmarshal(raw, &accesslogv3.StreamAccessLogsMessage{}); err == nil {
		t.Fatal("test message must be undecodable")
	}

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	cs, err := h.conn.NewStream(ctx, &grpc.StreamDesc{ClientStreams: true},
		"/envoy.service.accesslog.v3.AccessLogService/StreamAccessLogs", grpc.ForceCodec(rawCodec{}))
	if err != nil {
		t.Fatal(err)
	}
	_ = cs.SendMsg(raw)
	_ = cs.CloseSend()
	var out []byte
	err = cs.RecvMsg(&out)
	if err == nil || errors.Is(err, io.EOF) || status.Code(err) != codes.Internal {
		t.Fatalf("undecodable message: want Internal from grpc-go's codec, got %v", err)
	}
	waitFor(t, "messages_rejected counted", func() bool { return h.cnt.messagesRejected.Load() == 1 })
	waitFor(t, "stream_rejected logged", func() bool {
		return strings.Contains(h.logs.String(), `"reason":"undecodable_message"`)
	})
	if h.cnt.received.Load() != 0 {
		t.Fatalf("an undecodable message produced %d entries", h.cnt.received.Load())
	}
	// Envoy opens a new stream on its next flush: that one is ingested.
	h.send(t, httpMsg(identifier(defaultLogName, "n1"), entry(t, time.Now())))
	waitFor(t, "next entry ingested", func() bool { return len(h.pipe.queue) == 1 })
}

// Graceful shutdown ends open streams with OK (§14.4).
func TestStreamClosedOnShutdown(t *testing.T) {
	h := newALSHarness(t)
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	st, err := accesslogv3.NewAccessLogServiceClient(h.conn).StreamAccessLogs(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if err := st.Send(httpMsg(identifier(defaultLogName, "n1"), entry(t, time.Now()))); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "entry received", func() bool { return h.cnt.received.Load() == 1 })
	waitFor(t, "stream active", func() bool { return h.cnt.streamsActive.Load() == 1 })
	close(h.shutdown)
	var resp accesslogv3.StreamAccessLogsResponse
	if err := st.RecvMsg(&resp); !endedOK(err) {
		t.Fatalf("shutdown status %v", err)
	}
	waitFor(t, "stream closed", func() bool { return h.cnt.streamsActive.Load() == 0 })
}
