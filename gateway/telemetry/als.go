package main

import (
	"errors"
	"io"
	"regexp"
	"time"

	datav3 "github.com/envoyproxy/go-control-plane/envoy/data/accesslog/v3"
	accesslogv3 "github.com/envoyproxy/go-control-plane/envoy/service/accesslog/v3"
	"google.golang.org/grpc/codes"
	"google.golang.org/grpc/status"
)

// envoy.service.accesslog.v3.AccessLogService (GATEWAY_CONTRACT §14.4).
//
// Per stream: the first message must carry the identifier with the expected
// log_name and a grammar-checked node id; every message must carry http_logs.
// Violations end the stream with InvalidArgument and count in
// messages_rejected. A message that fails protobuf decoding ends the stream
// the same way (gRPC reports it as Internal). The server never sends a
// response message. Entries are mapped one by one with the pure mapEntry and
// the original message is dropped; nothing from an entry is ever logged.

var nodeIDRE = regexp.MustCompile(`^[A-Za-z0-9._-]{1,128}$`)

type alsServer struct {
	accesslogv3.UnimplementedAccessLogServiceServer

	logName  string
	cnt      *counters
	pipe     *pipeline
	log      *logger
	now      func() time.Time
	shutdown <-chan struct{}
}

type recvResult struct {
	msg *accesslogv3.StreamAccessLogsMessage
	err error
}

func (s *alsServer) reject(reason string) error {
	s.cnt.messagesRejected.Add(1)
	s.log.event(levelWarn, "stream_rejected", map[string]any{"reason": reason})
	return status.Error(codes.InvalidArgument, "rejected: "+reason)
}

// StreamAccessLogs implements AccessLogServiceServer.
func (s *alsServer) StreamAccessLogs(stream accesslogv3.AccessLogService_StreamAccessLogsServer) error {
	s.cnt.streamsActive.Add(1)
	defer s.cnt.streamsActive.Add(-1)

	done := make(chan struct{})
	defer close(done)
	msgs := make(chan recvResult)
	go func() {
		for {
			m, err := stream.Recv()
			select {
			case msgs <- recvResult{m, err}:
			case <-done:
				return
			}
			if err != nil {
				return
			}
		}
	}()

	first := true
	node := ""
	entries := 0
	defer func() {
		if node != "" {
			s.log.event(levelInfo, "stream_closed", map[string]any{"node_id": node, "entries": entries})
		}
	}()
	for {
		var r recvResult
		select {
		case <-s.shutdown:
			// Graceful shutdown: end the stream with OK (§14.4).
			return nil
		case r = <-msgs:
		}
		if r.err != nil {
			if errors.Is(r.err, io.EOF) {
				return nil
			}
			switch status.Code(r.err) {
			case codes.Internal, codes.ResourceExhausted, codes.InvalidArgument:
				// Undecodable or oversized message (TEL-05). grpc-go's
				// RecvMsg has already written its own status (Internal for a
				// decoding failure, ResourceExhausted for a size violation),
				// so the client sees that code, not the InvalidArgument
				// returned here. The rejection is still counted and logged.
				return s.reject("undecodable_message")
			}
			return nil // client went away (Canceled, Unavailable, ...)
		}
		m := r.msg
		if first {
			id := m.GetIdentifier()
			if id == nil {
				return s.reject("missing_identifier")
			}
			if id.GetLogName() != s.logName {
				return s.reject("unexpected_log_name")
			}
			if !nodeIDRE.MatchString(id.GetNode().GetId()) {
				return s.reject("invalid_node_id")
			}
			node = id.GetNode().GetId()
			first = false
			s.log.event(levelInfo, "stream_opened", map[string]any{"node_id": node})
		}
		if m.GetTcpLogs() != nil {
			return s.reject("tcp_logs")
		}
		hl := m.GetHttpLogs()
		if hl == nil {
			return s.reject("missing_http_logs")
		}
		entries += s.ingest(hl.GetLogEntry())
	}
}

// ingest maps and enqueues entries; every entry lands in exactly one counter
// (received = enqueued + unattributed + invalid + dropped queue_full).
func (s *alsServer) ingest(entries []*datav3.HTTPAccessLogEntry) int {
	now := s.now()
	for _, e := range entries {
		s.cnt.received.Add(1)
		rw, oc, _ := mapEntry(e, now)
		switch oc {
		case outcomeOK:
			s.pipe.enqueue(rw)
		case outcomeUnattributed:
			s.cnt.unattributed.Add(1)
		default:
			s.cnt.invalid.Add(1)
		}
	}
	return len(entries)
}
