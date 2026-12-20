package channel

import (
	"context"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/gorilla/websocket"

	"baander.app/cast-companion/internal/api"
)

type fakeController struct {
	mu         sync.Mutex
	caps       Capabilities
	obs        Observation
	observeErr error
	calls      []string
	stopCount  int
	closeCount int
}

func newFakeController(caps Capabilities) *fakeController {
	return &fakeController{
		caps: caps,
		obs:  Observation{State: "stopped", Position: 0, Duration: 180},
	}
}

func (f *fakeController) record(name string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.calls = append(f.calls, name)
}

func (f *fakeController) setObservation(obs Observation) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.obs = obs
}

func (f *fakeController) setObserveError(err error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.observeErr = err
}

func (f *fakeController) callsCopy() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	return append([]string(nil), f.calls...)
}

func (f *fakeController) Stats() (stops, closes int) {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.stopCount, f.closeCount
}

func (f *fakeController) Capabilities() Capabilities {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.caps
}

func (f *fakeController) Prepare(_ context.Context, uri string) error {
	f.record("prepare:" + uri)
	f.mu.Lock()
	defer f.mu.Unlock()
	f.obs.State = "stopped"
	f.obs.Position = 0
	f.obs.Fault = false
	return nil
}

func (f *fakeController) Load(_ context.Context, uri string, play bool) error {
	mode := "pause"
	if play {
		mode = "play"
	}
	f.record("load:" + uri + ":" + mode)
	f.mu.Lock()
	defer f.mu.Unlock()
	if play {
		f.obs.State = "playing"
	} else {
		f.obs.State = "paused"
	}
	f.obs.Position = 0
	f.obs.Fault = false
	return nil
}

func (f *fakeController) Play(context.Context) error {
	f.record("play")
	f.mu.Lock()
	defer f.mu.Unlock()
	f.obs.State = "playing"
	return nil
}

func (f *fakeController) Pause(context.Context) error {
	f.record("pause")
	f.mu.Lock()
	defer f.mu.Unlock()
	f.obs.State = "paused"
	return nil
}

func (f *fakeController) Stop(context.Context) error {
	f.record("stop")
	f.mu.Lock()
	defer f.mu.Unlock()
	f.stopCount++
	f.obs.State = "stopped"
	return nil
}

func (f *fakeController) Seek(_ context.Context, seconds float64) error {
	f.record("seek")
	f.mu.Lock()
	defer f.mu.Unlock()
	f.obs.Position = seconds
	return nil
}

func (f *fakeController) SetVolume(_ context.Context, volume float64) (float64, error) {
	f.record("volume")
	if volume < 0 {
		volume = 0
	}
	if volume > 1 {
		volume = 1
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	f.obs.Volume = volume
	f.obs.HasVolume = true
	return volume, nil
}

func (f *fakeController) SetNextURI(_ context.Context, uri string) error {
	f.record("next:" + uri)
	return nil
}

func (f *fakeController) Observe(context.Context) (Observation, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.observeErr != nil {
		return Observation{State: "unknown", Fault: true}, f.observeErr
	}
	return f.obs, nil
}

func (f *fakeController) Close() error {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.closeCount++
	return nil
}

type fakeMedia struct {
	mu           sync.Mutex
	baseURL      string
	arms         []Media
	destinations []string
	renewCount   int
	releaseCount int
	armErr       error
	releaseErr   error
}

func newFakeMedia() *fakeMedia {
	return &fakeMedia{baseURL: "http://127.0.0.1:8099"}
}

func (m *fakeMedia) Arm(_ context.Context, destinationID string, media Media) (string, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.arms = append(m.arms, media)
	m.destinations = append(m.destinations, destinationID)
	if m.armErr != nil {
		return "", m.armErr
	}
	return m.baseURL + "/api/receiver/track?token=test-token", nil
}

func (m *fakeMedia) Renew(context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.renewCount++
	return nil
}

func (m *fakeMedia) Release(context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.releaseCount++
	return m.releaseErr
}

func (m *fakeMedia) Stats() (arms int, renews int, releases int) {
	m.mu.Lock()
	defer m.mu.Unlock()
	return len(m.arms), m.renewCount, m.releaseCount
}

func (m *fakeMedia) ArmList() []Media {
	m.mu.Lock()
	defer m.mu.Unlock()
	return append([]Media(nil), m.arms...)
}

type channelTestConn struct {
	ws        *websocket.Conn
	frames    chan []byte
	writeMu   sync.Mutex
	closeOnce sync.Once
	closedCh  chan struct{}
}

func (c *channelTestConn) close() {
	c.closeOnce.Do(func() {
		_ = c.ws.Close()
		close(c.closedCh)
	})
}

func (c *channelTestConn) send(t *testing.T, value any) {
	t.Helper()
	payload, err := json.Marshal(value)
	if err != nil {
		t.Fatalf("marshal server frame: %v", err)
	}
	c.writeMu.Lock()
	defer c.writeMu.Unlock()
	_ = c.ws.SetWriteDeadline(time.Now().Add(2 * time.Second))
	if err := c.ws.WriteMessage(websocket.TextMessage, payload); err != nil {
		t.Fatalf("write server frame: %v", err)
	}
}

type channelTestServer struct {
	t            *testing.T
	prefix       string
	httpServer   *httptest.Server
	mu           sync.Mutex
	ticketStatus int
	ticketCalls  int
	companionIDs []string
	credentials  []string
	origins      []string
	wsPaths      []string
	conns        chan *channelTestConn
}

func newChannelTestServer(t *testing.T, prefix string) *channelTestServer {
	t.Helper()
	srv := &channelTestServer{
		t:      t,
		prefix: prefix,
		conns:  make(chan *channelTestConn, 8),
	}
	mux := http.NewServeMux()
	mux.HandleFunc(prefix+"/api/companions/channel", srv.handleTicket)
	mux.HandleFunc(prefix+"/api/ws", srv.handleWS)
	srv.httpServer = httptest.NewServer(mux)
	t.Cleanup(srv.httpServer.Close)
	return srv
}

func (s *channelTestServer) baseURL() string {
	return s.httpServer.URL + s.prefix
}

func (s *channelTestServer) base(t *testing.T) *url.URL {
	t.Helper()
	parsed, err := api.ParseBase(s.baseURL())
	if err != nil {
		t.Fatal(err)
	}
	return parsed
}

func (s *channelTestServer) setTicketStatus(status int) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.ticketStatus = status
}

func (s *channelTestServer) counts() (tickets int, companionIDs []string, credentials []string, origins []string, wsPaths []string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.ticketCalls, append([]string(nil), s.companionIDs...), append([]string(nil), s.credentials...), append([]string(nil), s.origins...), append([]string(nil), s.wsPaths...)
}

func (s *channelTestServer) handleTicket(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method", http.StatusMethodNotAllowed)
		return
	}
	var body struct {
		CompanionID string `json:"companionId"`
	}
	_ = json.NewDecoder(r.Body).Decode(&body)
	s.mu.Lock()
	s.ticketCalls++
	s.companionIDs = append(s.companionIDs, body.CompanionID)
	s.credentials = append(s.credentials, r.Header.Get(CompanionCredentialHeader))
	status := s.ticketStatus
	call := s.ticketCalls
	s.mu.Unlock()
	if status != 0 {
		http.Error(w, "refused", status)
		return
	}
	response := map[string]any{
		"data": map[string]any{
			"ticket":    "ticket-value",
			"url":       "/api/ws?ticket=ticket-" + time.Now().Format("150405.000000000"),
			"expiresAt": time.Now().Add(time.Minute).UTC().Format(time.RFC3339Nano),
		},
	}
	_ = call
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(response)
}

func (s *channelTestServer) handleWS(w http.ResponseWriter, r *http.Request) {
	s.mu.Lock()
	s.origins = append(s.origins, r.Header.Get("Origin"))
	s.wsPaths = append(s.wsPaths, r.URL.Path)
	s.mu.Unlock()
	upgrader := websocket.Upgrader{CheckOrigin: func(*http.Request) bool { return true }}
	ws, err := upgrader.Upgrade(w, r, nil)
	if err != nil {
		return
	}
	conn := &channelTestConn{ws: ws, frames: make(chan []byte, 64), closedCh: make(chan struct{})}
	s.conns <- conn
	go func() {
		defer conn.close()
		defer close(conn.frames)
		for {
			_, data, err := ws.ReadMessage()
			if err != nil {
				return
			}
			copied := append([]byte(nil), data...)
			select {
			case conn.frames <- copied:
			case <-conn.closedCh:
				return
			}
		}
	}()
}

func (s *channelTestServer) accept(t *testing.T) *channelTestConn {
	t.Helper()
	select {
	case conn := <-s.conns:
		return conn
	case <-time.After(3 * time.Second):
		t.Fatal("timed out waiting for websocket connection")
		return nil
	}
}

func nextFrame(t *testing.T, conn *channelTestConn, timeout time.Duration) []byte {
	t.Helper()
	select {
	case raw, ok := <-conn.frames:
		if !ok {
			t.Fatal("websocket frames channel closed")
		}
		return raw
	case <-time.After(timeout):
		t.Fatal("timed out waiting for client frame")
		return nil
	}
}

func frameType(t *testing.T, raw []byte) string {
	t.Helper()
	var envelope struct {
		Type string `json:"type"`
	}
	if err := json.Unmarshal(raw, &envelope); err != nil {
		t.Fatalf("decode frame type: %v (%s)", err, raw)
	}
	return envelope.Type
}

func readFrameOfType(t *testing.T, conn *channelTestConn, want string, timeout time.Duration) []byte {
	t.Helper()
	deadline := time.Now().Add(timeout)
	for {
		remaining := time.Until(deadline)
		if remaining <= 0 {
			t.Fatalf("timed out waiting for frame type %q", want)
		}
		raw := nextFrame(t, conn, remaining)
		if frameType(t, raw) == want {
			return raw
		}
	}
}

func readNextFrame(t *testing.T, conn *channelTestConn) []byte {
	t.Helper()
	return nextFrame(t, conn, 2*time.Second)
}

func collectFrames(t *testing.T, conn *channelTestConn, duration time.Duration) [][]byte {
	t.Helper()
	deadline := time.After(duration)
	var frames [][]byte
	for {
		select {
		case raw, ok := <-conn.frames:
			if !ok {
				return frames
			}
			frames = append(frames, raw)
		case <-deadline:
			return frames
		}
	}
}

func waitFor(t *testing.T, timeout time.Duration, condition func() bool, message string) {
	t.Helper()
	deadline := time.Now().Add(timeout)
	for time.Now().Before(deadline) {
		if condition() {
			return
		}
		time.Sleep(5 * time.Millisecond)
	}
	t.Fatalf("timed out waiting for %s", message)
}

func newTestRunner(t *testing.T, server *channelTestServer, controller Controller, media MediaManager, tweak func(*Config)) *Runner {
	t.Helper()
	cfg := Config{
		Base:            server.base(t),
		HTTPClient:      server.httpServer.Client(),
		CompanionID:     "11111111-1111-4111-8111-111111111111",
		Credential:      strings.Repeat("a", 64),
		DeviceID:        "22222222-2222-4222-8222-222222222222",
		EndpointID:      "33333333-3333-4333-8333-333333333333",
		Name:            "Living Room",
		Controller:      controller,
		Media:           media,
		ObserveInterval: time.Hour,
		RenewInterval:   time.Hour,
		ReconnectMin:    10 * time.Millisecond,
		ReconnectMax:    30 * time.Millisecond,
		Logger:          log.New(io.Discard, "", 0),
	}
	if tweak != nil {
		tweak(&cfg)
	}
	runner, err := NewRunner(cfg)
	if err != nil {
		t.Fatalf("NewRunner: %v", err)
	}
	return runner
}

func startRunner(t *testing.T, runner *Runner) (context.CancelFunc, <-chan error) {
	t.Helper()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- runner.Run(ctx) }()
	return cancel, done
}

func snapshotFor(revision int64, commands []Command, media *Media, queue []string, index int, desired string) SnapshotData {
	return SnapshotData{
		Revision:          revision,
		Endpoint:          &EndpointBinding{DestinationID: "dest-1", IncarnationID: "inc-1", Epoch: 2, Capability: "cap-1"},
		Commands:          commands,
		Media:             media,
		Queue:             queue,
		CurrentTrackIndex: index,
		DesiredState:      desired,
	}
}

func serverSnapshot(data SnapshotData) map[string]any {
	return map[string]any{"type": "session.snapshot", "data": data}
}

func commandFor(id, typ string, revision int64, payload CommandPayload) Command {
	return Command{
		ID:            id,
		AttemptID:     "attempt-" + id,
		Revision:      revision,
		IncarnationID: "inc-1",
		Epoch:         2,
		Type:          typ,
		Payload:       payload,
		ExpiresAt:     time.Now().Add(time.Hour).UTC(),
	}
}

func song(kind, publicID string) *Media {
	return &Media{Kind: kind, PublicID: publicID}
}
