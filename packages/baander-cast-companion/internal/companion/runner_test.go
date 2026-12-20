package companion

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/gorilla/websocket"

	"baander.app/cast-companion/internal/api"
	"baander.app/cast-companion/internal/channel"
	"baander.app/cast-companion/internal/dlna"
)

type companionFakeController struct {
	mu     sync.Mutex
	stops  int
	closes int
}

func (c *companionFakeController) Capabilities() channel.Capabilities {
	return channel.Capabilities{Seek: true, Volume: true}
}
func (c *companionFakeController) Prepare(context.Context, string) error { return nil }
func (c *companionFakeController) Load(context.Context, string, bool) error {
	return nil
}
func (c *companionFakeController) Play(context.Context) error  { return nil }
func (c *companionFakeController) Pause(context.Context) error { return nil }
func (c *companionFakeController) Stop(context.Context) error {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.stops++
	return nil
}
func (c *companionFakeController) Seek(context.Context, float64) error { return nil }
func (c *companionFakeController) SetVolume(context.Context, float64) (float64, error) {
	return 0.5, nil
}
func (c *companionFakeController) SetNextURI(context.Context, string) error { return nil }
func (c *companionFakeController) Observe(context.Context) (channel.Observation, error) {
	return channel.Observation{State: "stopped"}, nil
}
func (c *companionFakeController) Close() error {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.closes++
	return nil
}

func (c *companionFakeController) counts() (stops, closes int) {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.stops, c.closes
}

type companionFakeDiscovery struct {
	mu      sync.Mutex
	devices []dlna.Device
	calls   int
}

func (d *companionFakeDiscovery) Discover(context.Context) ([]dlna.Device, error) {
	d.mu.Lock()
	defer d.mu.Unlock()
	d.calls++
	return append([]dlna.Device(nil), d.devices...), nil
}

type companionTestServer struct {
	t            *testing.T
	prefix       string
	httpServer   *httptest.Server
	mu           sync.Mutex
	ticketStatus int
	ticketCalls  int
	endpoints    chan channel.EndpointFrame
	wsConn       chan *websocket.Conn
	origin       string
}

func newCompanionTestServer(t *testing.T, prefix string) *companionTestServer {
	t.Helper()
	srv := &companionTestServer{
		t:         t,
		prefix:    prefix,
		endpoints: make(chan channel.EndpointFrame, 4),
		wsConn:    make(chan *websocket.Conn, 4),
	}
	mux := http.NewServeMux()
	mux.HandleFunc(prefix+"/api/companions/channel", srv.handleTicket)
	mux.HandleFunc(prefix+"/api/ws", srv.handleWS)
	srv.httpServer = httptest.NewServer(mux)
	t.Cleanup(srv.httpServer.Close)
	return srv
}

func (s *companionTestServer) handleTicket(w http.ResponseWriter, r *http.Request) {
	s.mu.Lock()
	s.ticketCalls++
	status := s.ticketStatus
	s.mu.Unlock()
	if status != 0 {
		http.Error(w, "refused", status)
		return
	}
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
		"ticket":    "ticket",
		"url":       "/api/ws?ticket=ticket",
		"expiresAt": time.Now().Add(time.Minute).UTC().Format(time.RFC3339),
	}})
}

func (s *companionTestServer) handleWS(w http.ResponseWriter, r *http.Request) {
	s.mu.Lock()
	s.origin = r.Header.Get("Origin")
	s.mu.Unlock()
	upgrader := websocket.Upgrader{CheckOrigin: func(*http.Request) bool { return true }}
	conn, err := upgrader.Upgrade(w, r, nil)
	if err != nil {
		return
	}
	s.wsConn <- conn
	go func() {
		for {
			_, raw, err := conn.ReadMessage()
			if err != nil {
				return
			}
			var envelope struct {
				Type string `json:"type"`
			}
			_ = json.Unmarshal(raw, &envelope)
			if envelope.Type == "session.endpoint" {
				var frame channel.EndpointFrame
				if err := json.Unmarshal(raw, &frame); err == nil {
					select {
					case s.endpoints <- frame:
					default:
					}
				}
			}
		}
	}()
}

func freeTCPAddr(t *testing.T) string {
	t.Helper()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	addr := listener.Addr().String()
	_ = listener.Close()
	return addr
}

func writeTestCredential(t *testing.T, serverBase string) string {
	t.Helper()
	path := t.TempDir() + "/credential.json"
	err := SaveCredential(path, Credential{
		ServerBase:  serverBase,
		CompanionID: "companion-1",
		Credential:  strings.Repeat("e", 64),
		DeviceID:    "device-1",
		Name:        "Test Companion",
	})
	if err != nil {
		t.Fatal(err)
	}
	return path
}

func TestRunDiscoversRegistersAndShutsDown(t *testing.T) {
	server := newCompanionTestServer(t, "/prefix")
	credentialFile := writeTestCredential(t, server.httpServer.URL+"/prefix")
	device := dlna.Device{
		UDN:          "uuid:12345678-1234-4234-8234-123456789abc",
		FriendlyName: "Kitchen Speaker",
		EndpointID:   dlna.EndpointIDForUDN("uuid:12345678-1234-4234-8234-123456789abc"),
		Host:         "127.0.0.1",
		Location:     &url.URL{Scheme: "http", Host: "127.0.0.1", Path: "/desc.xml"},
	}
	discovery := &companionFakeDiscovery{devices: []dlna.Device{device}}
	controller := &companionFakeController{}
	newControllerCalls := 0
	var controllerMu sync.Mutex
	listenAddr := freeTCPAddr(t)
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() {
		done <- Run(ctx, RunOptions{
			CredentialFile:    credentialFile,
			ListenAddr:        listenAddr,
			DiscoveryInterval: time.Hour,
			Discovery:         discovery,
			NewController: func(context.Context, dlna.Device) (channel.Controller, error) {
				controllerMu.Lock()
				newControllerCalls++
				controllerMu.Unlock()
				return controller, nil
			},
			ObserveInterval: time.Hour,
			RenewInterval:   time.Hour,
			ReconnectMin:    10 * time.Millisecond,
			ReconnectMax:    20 * time.Millisecond,
			Logger:          log.New(io.Discard, "", 0),
		})
	}()

	select {
	case frame := <-server.endpoints:
		if frame.Type != "session.endpoint" || frame.DeviceID != "device-1" || frame.EndpointID != device.EndpointID ||
			frame.Name != "Kitchen Speaker" || frame.Kind != "dlna" ||
			strings.Join(frame.Capabilities, ",") != "song,video,volume" {
			t.Fatalf("endpoint frame = %+v", frame)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("timed out waiting for endpoint registration")
	}
	server.mu.Lock()
	origin := server.origin
	server.mu.Unlock()
	expectedOrigin, _ := api.ParseBase(server.httpServer.URL + "/prefix")
	if origin != api.Origin(expectedOrigin) {
		t.Fatalf("websocket origin = %q, want %q", origin, api.Origin(expectedOrigin))
	}
	ws := <-server.wsConn
	_ = ws.Close()

	cancel()
	select {
	case err := <-done:
		if err != nil {
			t.Fatalf("Run returned %v", err)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("Run did not stop after cancel")
	}
	controllerMu.Lock()
	calls := newControllerCalls
	controllerMu.Unlock()
	if calls != 1 {
		t.Fatalf("controller factory calls = %d, want 1", calls)
	}
	stops, closes := controller.counts()
	if stops < 1 || closes < 1 {
		t.Fatalf("controller stops=%d closes=%d, want cleanup", stops, closes)
	}
	if _, err := net.DialTimeout("tcp", listenAddr, 100*time.Millisecond); err == nil {
		t.Fatal("proxy listener still accepts connections after shutdown")
	}
}

func TestRunStopsOnCredentialRefusal(t *testing.T) {
	server := newCompanionTestServer(t, "")
	server.ticketStatus = http.StatusUnauthorized
	credentialFile := writeTestCredential(t, server.httpServer.URL)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	device := dlna.Device{
		UDN:          "uuid:aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa",
		FriendlyName: "Den",
		EndpointID:   dlna.EndpointIDForUDN("uuid:aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"),
		Host:         "127.0.0.1",
		Location:     &url.URL{Scheme: "http", Host: "127.0.0.1", Path: "/desc.xml"},
	}
	errCh := make(chan error, 1)
	go func() {
		errCh <- Run(ctx, RunOptions{
			CredentialFile:    credentialFile,
			ListenAddr:        "127.0.0.1:0",
			DiscoveryInterval: time.Hour,
			Discovery:         &companionFakeDiscovery{devices: []dlna.Device{device}},
			NewController: func(context.Context, dlna.Device) (channel.Controller, error) {
				return &companionFakeController{}, nil
			},
			ObserveInterval: time.Hour,
			RenewInterval:   time.Hour,
			Logger:          log.New(io.Discard, "", 0),
		})
	}()
	select {
	case err := <-errCh:
		if !errors.Is(err, api.ErrCredentialRejected) {
			t.Fatalf("Run error = %v, want ErrCredentialRejected", err)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("Run did not exit on credential refusal")
	}
}
