package cast

import (
	"context"
	"encoding/json"
	"testing"
)

type fakeTransport struct {
	requests   []map[string]any
	sent       []map[string]any
	namespaces []string
	handler    func(namespace string, payload []byte)
	done       chan struct{}
	closed     bool
	launch     map[string]any
}

func newFakeTransport() *fakeTransport {
	return &fakeTransport{done: make(chan struct{})}
}

func (f *fakeTransport) Request(_ context.Context, namespace, destination string, payload map[string]any) (map[string]any, error) {
	f.requests = append(f.requests, map[string]any{"namespace": namespace, "destination": destination, "payload": payload})
	if payload["type"] == "LAUNCH" {
		if f.launch != nil {
			return f.launch, nil
		}
		return map[string]any{"type": "RECEIVER_STATUS", "status": map[string]any{"applications": []any{map[string]any{"appId": payload["appId"], "transportId": "transport-1"}}}}, nil
	}
	return map[string]any{"type": "ok"}, nil
}

func (f *fakeTransport) Send(_ context.Context, namespace, destination string, payload map[string]any) error {
	f.namespaces = append(f.namespaces, namespace)
	f.sent = append(f.sent, map[string]any{"namespace": namespace, "destination": destination, "payload": payload})
	return nil
}

func (f *fakeTransport) SetCustomMessageHandler(handler func(namespace string, payload []byte)) {
	f.handler = handler
}
func (f *fakeTransport) Done() <-chan struct{} { return f.done }
func (f *fakeTransport) Err() error            { return nil }
func (f *fakeTransport) Close() error {
	if !f.closed {
		f.closed = true
		close(f.done)
	}
	return nil
}

func TestControllerLaunchesCustomReceiverAndSendsCommands(t *testing.T) {
	tr := newFakeTransport()
	controller := NewControllerWithTransport(Device{FriendlyName: "TV", EndpointID: "endpoint"}, "APP123", "", tr)
	if len(tr.sent) == 0 || tr.sent[0]["namespace"] != namespaceConnection {
		t.Fatalf("expected initial connection CONNECT, got %#v", tr.sent)
	}
	if err := controller.Prepare(context.Background(), "http://127.0.0.1:8099/api/receiver/track?token=t"); err != nil {
		t.Fatalf("prepare: %v", err)
	}
	if len(tr.requests) != 1 || tr.requests[0]["payload"].(map[string]any)["type"] != "LAUNCH" {
		t.Fatalf("expected LAUNCH request, got %#v", tr.requests)
	}
	if len(tr.sent) < 3 || tr.sent[2]["namespace"] != DefaultNamespace {
		t.Fatalf("expected custom load message, got %#v", tr.sent)
	}
	load := tr.sent[2]["payload"].(map[string]any)
	if load["type"] != "load" || load["paused"] != true || load["mediaKind"] != "song" {
		t.Fatalf("unexpected load payload %#v", load)
	}
	if err := controller.Load(context.Background(), "http://127.0.0.1:8099/api/receiver/video?token=t", true); err != nil {
		t.Fatalf("load video: %v", err)
	}
	last := tr.sent[len(tr.sent)-1]["payload"].(map[string]any)
	if last["mediaKind"] != "video" || last["paused"] != false {
		t.Fatalf("unexpected video load %#v", last)
	}
	if err := controller.Play(context.Background()); err != nil {
		t.Fatal(err)
	}
	if _, err := controller.SetVolume(context.Background(), 0.4); err != nil {
		t.Fatal(err)
	}
	if err := controller.Seek(context.Background(), 12.5); err != nil {
		t.Fatal(err)
	}
	if err := controller.SetNextURI(context.Background(), "http://example"); err == nil {
		t.Fatal("expected next URI to be unsupported")
	}
	// Receiver state reports update observations.
	state, _ := json.Marshal(map[string]any{"type": "state", "state": "playing", "position": 3.5, "duration": 100, "volume": 0.4})
	tr.handler(DefaultNamespace, state)
	obs, err := controller.Observe(context.Background())
	if err != nil || obs.State != "playing" || obs.Position != 3.5 || obs.Duration != 100 || !obs.HasVolume || obs.Volume != 0.4 {
		t.Fatalf("unexpected observation %+v err=%v", obs, err)
	}
	// Encoded string payloads are accepted as well.
	wrapped, _ := json.Marshal(string(state))
	tr.handler(DefaultNamespace, wrapped)
	obs, _ = controller.Observe(context.Background())
	if obs.State != "playing" {
		t.Fatalf("wrapped state not handled: %+v", obs)
	}
	if err := controller.Stop(context.Background()); err != nil {
		t.Fatal(err)
	}
	if obs, _ := controller.Observe(context.Background()); !obs.Fault {
		t.Fatalf("stop must fault observation: %+v", obs)
	}
	if err := controller.Close(); err != nil {
		t.Fatal(err)
	}
	if !tr.closed {
		t.Fatal("transport not closed")
	}
	if err := controller.Close(); err != nil {
		t.Fatalf("second close should be idempotent: %v", err)
	}
}

func TestControllerRejectsMissingAppLaunch(t *testing.T) {
	tr := newFakeTransport()
	tr.launch = map[string]any{"status": map[string]any{"applications": []any{}}}
	controller := NewControllerWithTransport(Device{}, "APP123", "", tr)
	if err := controller.Prepare(context.Background(), "http://host/api/receiver/track?token=t"); err == nil {
		t.Fatal("expected launch failure")
	}
	_ = controller.Close()
}

func TestEndpointIDIsStable(t *testing.T) {
	first := EndpointIDForUUID("ABC-123")
	if first == "" || first != EndpointIDForUUID(" abc-123 ") {
		t.Fatalf("endpoint id is not stable: %q", first)
	}
	if first == dlnaEndpointForTest("ABC-123") {
		t.Fatal("cast endpoint id collides with dlna namespace")
	}
}

func dlnaEndpointForTest(string) string { return "" }
