package companion

import (
	"context"
	"io"
	"log"
	"sync"
	"testing"
	"time"

	"baander.app/cast-companion/internal/cast"
	"baander.app/cast-companion/internal/channel"
	"baander.app/cast-companion/internal/dlna"
)

type fakeCastDiscovery struct {
	devices []cast.Device
}

func (d *fakeCastDiscovery) Discover(context.Context) ([]cast.Device, error) {
	return append([]cast.Device(nil), d.devices...), nil
}

func TestRunDiscoversCastEndpointsWithCastKind(t *testing.T) {
	server := newCompanionTestServer(t, "")
	credentialFile := writeTestCredential(t, server.httpServer.URL)
	device := cast.Device{
		UUID:         "12345678-1234-4234-8234-123456789abc",
		FriendlyName: "Living Room TV",
		Host:         "127.0.0.1",
		Port:         8009,
	}
	controller := &companionFakeController{}
	var mu sync.Mutex
	calls := 0
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() {
		done <- Run(ctx, RunOptions{
			CredentialFile:    credentialFile,
			ListenAddr:        freeTCPAddr(t),
			DiscoveryInterval: time.Hour,
			Discovery:         &companionFakeDiscovery{},
			CastDiscovery:     &fakeCastDiscovery{devices: []cast.Device{device}},
			NewController: func(context.Context, dlna.Device) (channel.Controller, error) {
				t.Error("dlna controller should not be created for cast discovery")
				return controller, nil
			},
			NewCastController: func(_ context.Context, got cast.Device) (channel.Controller, error) {
				mu.Lock()
				calls++
				mu.Unlock()
				if got.FriendlyName != device.FriendlyName || got.Host != device.Host {
					t.Errorf("unexpected cast device %+v", got)
				}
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
		wantID := cast.EndpointIDForUUID(device.UUID)
		if frame.Kind != "cast" || frame.EndpointID != wantID || frame.Name != "Living Room TV" {
			t.Fatalf("endpoint frame = %+v, want cast endpoint %s", frame, wantID)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("timed out waiting for cast endpoint registration")
	}
	cancel()
	select {
	case err := <-done:
		if err != nil {
			t.Fatalf("Run returned %v", err)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("Run did not stop")
	}
	mu.Lock()
	defer mu.Unlock()
	if calls != 1 {
		t.Fatalf("cast controller calls = %d, want 1", calls)
	}
}
