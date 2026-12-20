package cast

import (
	"context"
	"crypto/tls"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"strconv"
	"sync"
	"time"

	proto "github.com/gogo/protobuf/proto"
	pb "github.com/vishen/go-chromecast/cast/proto"
)

const (
	maxCastFrameBytes = 1 << 20
	castDialTimeout   = 5 * time.Second
	castRequestWait   = 5 * time.Second
)

type castResponse struct {
	payload []byte
	fields  map[string]any
	err     error
}

// Transport is an owned Cast V2 TLS transport. Unlike the upstream connection
// it serializes writes, bounds every incoming frame, answers PING frames and
// lets callers cancel requests without leaking goroutines.
type Transport struct {
	conn      net.Conn
	writeMu   sync.Mutex
	mu        sync.Mutex
	nextID    int
	pending   map[int]chan castResponse
	custom    func(namespace string, payload []byte)
	closeOnce sync.Once
	done      chan struct{}
	closeErr  error
}

// DialTransport connects to a Cast device over TLS.
func DialTransport(ctx context.Context, host string, port int) (*Transport, error) {
	if port <= 0 {
		port = DefaultPort
	}
	dialer := &tls.Dialer{
		NetDialer: &net.Dialer{Timeout: castDialTimeout, KeepAlive: 30 * time.Second},
		Config:    &tls.Config{InsecureSkipVerify: true, MinVersion: tls.VersionTLS12}, // Cast devices use self-signed TLS certificates.
	}
	conn, err := dialer.DialContext(ctx, "tcp", net.JoinHostPort(host, strconv.Itoa(port)))
	if err != nil {
		return nil, fmt.Errorf("dial cast device: %w", err)
	}
	t := &Transport{
		conn:    conn,
		pending: make(map[int]chan castResponse),
		done:    make(chan struct{}),
	}
	go t.readLoop()
	return t, nil
}

// SetCustomMessageHandler receives custom-namespace payloads not matched to a request.
func (t *Transport) SetCustomMessageHandler(handler func(namespace string, payload []byte)) {
	t.mu.Lock()
	t.custom = handler
	t.mu.Unlock()
}

// Done closes when the transport reader stops.
func (t *Transport) Done() <-chan struct{} { return t.done }

// Err returns the transport termination error, if any.
func (t *Transport) Err() error {
	t.mu.Lock()
	defer t.mu.Unlock()
	return t.closeErr
}

// Close closes the connection and fails all pending requests.
func (t *Transport) Close() error {
	var err error
	t.closeOnce.Do(func() {
		err = t.conn.Close()
		t.mu.Lock()
		if t.closeErr == nil {
			t.closeErr = errTransportClosed
		}
		for id, ch := range t.pending {
			select {
			case ch <- castResponse{err: errTransportClosed}:
			default:
			}
			delete(t.pending, id)
		}
		t.mu.Unlock()
		close(t.done)
	})
	return err
}

// Request sends a JSON payload with a requestId and waits for the matching response.
func (t *Transport) Request(ctx context.Context, namespace, destination string, payload map[string]any) (map[string]any, error) {
	id := t.nextRequestID()
	body := clonePayload(payload)
	body["requestId"] = id
	response := make(chan castResponse, 1)
	t.mu.Lock()
	if t.closeErr != nil {
		err := t.closeErr
		t.mu.Unlock()
		return nil, err
	}
	t.pending[id] = response
	t.mu.Unlock()
	defer func() {
		t.mu.Lock()
		delete(t.pending, id)
		t.mu.Unlock()
	}()
	if err := t.sendFrame(namespace, destination, body); err != nil {
		return nil, err
	}
	timer := time.NewTimer(castRequestWait)
	defer timer.Stop()
	select {
	case <-ctx.Done():
		return nil, ctx.Err()
	case <-timer.C:
		return nil, errors.New("cast request timed out")
	case result := <-response:
		if result.err != nil {
			return nil, result.err
		}
		return result.fields, nil
	}
}

// Send writes a JSON payload without waiting for a response.
func (t *Transport) Send(ctx context.Context, namespace, destination string, payload map[string]any) error {
	if ctx.Err() != nil {
		return ctx.Err()
	}
	body := clonePayload(payload)
	body["requestId"] = t.nextRequestID()
	return t.sendFrame(namespace, destination, body)
}

func (t *Transport) nextRequestID() int {
	t.mu.Lock()
	defer t.mu.Unlock()
	t.nextID++
	return t.nextID
}

func clonePayload(payload map[string]any) map[string]any {
	cloned := make(map[string]any, len(payload)+1)
	for key, value := range payload {
		cloned[key] = value
	}
	return cloned
}

func (t *Transport) sendFrame(namespace, destination string, payload map[string]any) error {
	encoded, err := json.Marshal(payload)
	if err != nil {
		return err
	}
	payloadText := string(encoded)
	source := "sender-0"
	protocolVersion := pb.CastMessage_CASTV2_1_0
	payloadType := pb.CastMessage_STRING
	message := &pb.CastMessage{
		ProtocolVersion: &protocolVersion,
		SourceId:        &source,
		DestinationId:   &destination,
		Namespace:       &namespace,
		PayloadType:     &payloadType,
		PayloadUtf8:     &payloadText,
	}
	data, err := proto.Marshal(message)
	if err != nil {
		return err
	}
	if len(data) > maxCastFrameBytes {
		return errors.New("cast frame too large to send")
	}
	t.writeMu.Lock()
	defer t.writeMu.Unlock()
	t.mu.Lock()
	closed := t.closeErr
	t.mu.Unlock()
	if closed != nil {
		return closed
	}
	_ = t.conn.SetWriteDeadline(time.Now().Add(5 * time.Second))
	var length [4]byte
	binary.BigEndian.PutUint32(length[:], uint32(len(data)))
	if _, err := t.conn.Write(length[:]); err != nil {
		return err
	}
	if _, err := t.conn.Write(data); err != nil {
		return err
	}
	return nil
}

func (t *Transport) readLoop() {
	defer t.Close()
	for {
		var length uint32
		if err := binary.Read(t.conn, binary.BigEndian, &length); err != nil {
			t.fail(err)
			return
		}
		if length == 0 || length > maxCastFrameBytes {
			t.fail(fmt.Errorf("invalid cast frame length %d", length))
			return
		}
		frame := make([]byte, length)
		if _, err := io.ReadFull(t.conn, frame); err != nil {
			t.fail(err)
			return
		}
		var message pb.CastMessage
		if err := proto.Unmarshal(frame, &message); err != nil {
			continue
		}
		payload := message.GetPayloadUtf8()
		if payload == "" {
			continue
		}
		var fields map[string]any
		if err := json.Unmarshal([]byte(payload), &fields); err != nil {
			var text string
			if json.Unmarshal([]byte(payload), &text) != nil {
				continue
			}
			if json.Unmarshal([]byte(text), &fields) != nil {
				continue
			}
		}
		messageType, _ := fields["type"].(string)
		if messageType == "PING" {
			_ = t.sendFrame(message.GetNamespace(), message.GetSourceId(), map[string]any{"type": "PONG"})
			continue
		}
		if rawID, ok := fields["requestId"]; ok {
			if id, ok := numericInt(rawID); ok {
				t.mu.Lock()
				response, found := t.pending[id]
				delete(t.pending, id)
				t.mu.Unlock()
				if found {
					response <- castResponse{payload: []byte(payload), fields: fields}
					continue
				}
			}
		}
		t.mu.Lock()
		handler := t.custom
		t.mu.Unlock()
		if handler != nil {
			handler(message.GetNamespace(), []byte(payload))
		}
	}
}

func numericInt(value any) (int, bool) {
	switch number := value.(type) {
	case float64:
		return int(number), true
	case int:
		return number, true
	default:
		return 0, false
	}
}

func (t *Transport) fail(err error) {
	t.mu.Lock()
	if t.closeErr == nil {
		t.closeErr = err
	}
	for id, ch := range t.pending {
		select {
		case ch <- castResponse{err: err}:
		default:
		}
		delete(t.pending, id)
	}
	t.mu.Unlock()
}
