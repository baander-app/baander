package channel

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"reflect"
	"testing"
	"time"

	"github.com/google/uuid"

	"baander.app/cast-companion/internal/api"
)

func decodeJSON[T any](t *testing.T, raw []byte) T {
	t.Helper()
	var value T
	if err := json.Unmarshal(raw, &value); err != nil {
		t.Fatalf("decode %T: %v (%s)", value, err, raw)
	}
	return value
}

func TestRunnerRegistersEndpointAndFramesCommands(t *testing.T) {
	server := newChannelTestServer(t, "/prefix")
	controller := newFakeController(Capabilities{Seek: true, Volume: true, NextURI: true})
	media := newFakeMedia()
	runner := newTestRunner(t, server, controller, media, nil)
	cancel, done := startRunner(t, runner)
	defer func() {
		cancel()
		select {
		case <-done:
		case <-time.After(2 * time.Second):
			t.Fatal("runner did not stop")
		}
	}()

	conn := server.accept(t)
	endpointRaw := readNextFrame(t, conn)
	endpoint := decodeJSON[EndpointFrame](t, endpointRaw)
	wantEndpoint := EndpointFrame{
		Type:         "session.endpoint",
		DeviceID:     "22222222-2222-4222-8222-222222222222",
		EndpointID:   "33333333-3333-4333-8333-333333333333",
		Name:         "Living Room",
		Kind:         "dlna",
		Capabilities: []string{"song", "video", "volume"},
	}
	if !reflect.DeepEqual(endpoint, wantEndpoint) {
		t.Fatalf("endpoint frame = %+v, want %+v", endpoint, wantEndpoint)
	}
	_, companionIDs, credentials, origins, wsPaths := server.counts()
	if len(companionIDs) != 1 || companionIDs[0] != "11111111-1111-4111-8111-111111111111" {
		t.Fatalf("ticket companionIds = %v", companionIDs)
	}
	if len(credentials) != 1 || credentials[0] != "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" {
		t.Fatalf("ticket credentials = %v", credentials)
	}
	if len(origins) != 1 || origins[0] != api.Origin(server.base(t)) {
		t.Fatalf("websocket origins = %v, want %s", origins, api.Origin(server.base(t)))
	}
	if len(wsPaths) != 1 || wsPaths[0] != "/prefix/api/ws" {
		t.Fatalf("websocket paths = %v", wsPaths)
	}

	conn.send(t, map[string]any{"type": "connected"})

	paused := 0.0
	commands := []struct {
		typ      string
		payload  CommandPayload
		outcome  string
		reason   string
		calls    []string
		checkAck func(t *testing.T, ack AckFrame)
	}{
		{typ: "prepare", payload: CommandPayload{Media: song("song", "song-a"), Queue: []string{"song-a"}, CurrentTrackIndex: 0, Position: 0, DesiredState: "paused"}, outcome: "prepared"},
		{typ: "start", payload: CommandPayload{Media: song("song", "song-a"), Queue: []string{"song-a"}, CurrentTrackIndex: 0, Position: 0, DesiredState: "playing"}, outcome: "started"},
		{typ: "load", payload: CommandPayload{Media: song("song", "song-a"), Queue: []string{"song-a"}, CurrentTrackIndex: 0, Position: 5, DesiredState: "paused"}, outcome: "applied"},
		{typ: "play", payload: CommandPayload{Media: song("song", "song-a"), Queue: []string{"song-a"}, CurrentTrackIndex: 0, DesiredState: "playing"}, outcome: "playing"},
		{typ: "pause", payload: CommandPayload{Media: song("song", "song-a"), Queue: []string{"song-a"}, CurrentTrackIndex: 0, DesiredState: "paused"}, outcome: "paused"},
		{
			typ:     "quiesce",
			payload: CommandPayload{Media: song("song", "song-a"), Queue: []string{"song-a"}, CurrentTrackIndex: 0, DesiredState: "paused"},
			outcome: "quiesced",
			checkAck: func(t *testing.T, ack AckFrame) {
				if ack.Position == nil || *ack.Position != 37.5 {
					t.Fatalf("quiesce position = %v, want 37.5", ack.Position)
				}
			},
		},
		{typ: "seek", payload: CommandPayload{Position: 42, DesiredState: "playing"}, outcome: "applied", checkAck: func(t *testing.T, ack AckFrame) {
			if ack.Position == nil || *ack.Position != 42 {
				t.Fatalf("seek position = %v, want 42", ack.Position)
			}
		}},
		{typ: "queue", payload: CommandPayload{Queue: []string{"song-a", "song-b"}, CurrentTrackIndex: 0, Position: 12, DesiredState: "playing"}, outcome: "applied"},
		{typ: "subtitle", payload: CommandPayload{Media: song("video", "video-a"), Queue: []string{"video-a"}, CurrentTrackIndex: 0, DesiredState: "playing"}, outcome: "applied"},
		{typ: "volume", payload: CommandPayload{Volume: &paused, DesiredState: "playing"}, outcome: "applied", checkAck: func(t *testing.T, ack AckFrame) {
			if ack.Volume == nil || *ack.Volume != 0 {
				t.Fatalf("volume ack = %v, want 0", ack.Volume)
			}
		}},
		{typ: "stop", payload: CommandPayload{Media: song("song", "song-a"), Queue: []string{"song-a"}, CurrentTrackIndex: 0, DesiredState: "stopped"}, outcome: "stopped"},
		{typ: "dance", payload: CommandPayload{DesiredState: "playing"}, outcome: "rejected", reason: "unknown"},
	}

	for i, tc := range commands {
		revision := int64(10 + i)
		if tc.typ == "quiesce" {
			controller.setObservation(Observation{State: "playing", Position: 37.5, Duration: 100})
		}
		if tc.typ == "volume" {
			value := 0.4
			tc.payload.Volume = &value
			tc.checkAck = func(t *testing.T, ack AckFrame) {
				if ack.Volume == nil || *ack.Volume != 0.4 {
					t.Fatalf("volume ack = %v, want 0.4", ack.Volume)
				}
			}
		}
		command := commandFor("cmd-"+tc.typ, tc.typ, revision, tc.payload)
		conn.send(t, serverSnapshot(snapshotFor(revision, []Command{command}, song("song", "song-a"), []string{"song-a", "song-b"}, 0, "playing")))

		ackRaw := readNextFrame(t, conn)
		if got := frameType(t, ackRaw); got != "session.ack" {
			t.Fatalf("command %s: next frame type = %s, want session.ack (%s)", tc.typ, got, ackRaw)
		}
		ack := decodeJSON[AckFrame](t, ackRaw)
		if ack.CommandID != command.ID || ack.AttemptID != command.AttemptID || ack.Revision != command.Revision ||
			ack.IncarnationID != "inc-1" || ack.Epoch != 2 {
			t.Fatalf("command %s: ack identity = %+v", tc.typ, ack)
		}
		if ack.Outcome != tc.outcome {
			t.Fatalf("command %s: outcome = %q, want %q (reason %q)", tc.typ, ack.Outcome, tc.outcome, ack.RejectionReason)
		}
		if ack.RejectionReason != tc.reason {
			t.Fatalf("command %s: reason = %q, want %q", tc.typ, ack.RejectionReason, tc.reason)
		}
		if tc.checkAck != nil {
			tc.checkAck(t, ack)
		}
		obsRaw := readNextFrame(t, conn)
		if got := frameType(t, obsRaw); got != "session.observe" {
			t.Fatalf("command %s: after ack got frame %s (%s)", tc.typ, got, obsRaw)
		}
		obs := decodeJSON[ObserveFrame](t, obsRaw)
		if obs.IncarnationID != "inc-1" || obs.ExpectedRevision != revision {
			t.Fatalf("command %s: observe identity = %+v", tc.typ, obs)
		}
	}

	arms, _, releases := media.Stats()
	if arms < 3 {
		t.Fatalf("media arms = %d, want at least 3", arms)
	}
	if releases < 1 {
		t.Fatalf("media releases = %d, want at least 1 after stop", releases)
	}
	calls := controller.callsCopy()
	joined := ""
	for _, call := range calls {
		joined += call + "\n"
	}
	for _, want := range []string{"prepare:", "load:", "play", "pause", "seek", "volume", "stop"} {
		if !containsLinePrefix(joined, want) {
			t.Fatalf("controller calls missing %q:\n%s", want, joined)
		}
	}
}

func containsLinePrefix(text, prefix string) bool {
	for i := 0; i+len(prefix) <= len(text); i++ {
		if text[i:i+len(prefix)] == prefix {
			return true
		}
	}
	return false
}

func TestRunnerRejectsUnsupportedOptionalCommands(t *testing.T) {
	server := newChannelTestServer(t, "")
	controller := newFakeController(Capabilities{Seek: false, Volume: false})
	runner := newTestRunner(t, server, controller, newFakeMedia(), nil)
	cancel, done := startRunner(t, runner)
	defer func() {
		cancel()
		select {
		case <-done:
		case <-time.After(2 * time.Second):
			t.Fatal("runner did not stop")
		}
	}()
	conn := server.accept(t)
	readNextFrame(t, conn)

	for i, tc := range []struct {
		typ     string
		payload CommandPayload
		reason  string
	}{
		{typ: "seek", payload: CommandPayload{Position: 10}, reason: "destination_media_unsupported"},
		{typ: "volume", payload: CommandPayload{Volume: floatPointer(0.5)}, reason: "unknown"},
	} {
		revision := int64(20 + i)
		command := commandFor("cmd-"+tc.typ, tc.typ, revision, tc.payload)
		conn.send(t, serverSnapshot(snapshotFor(revision, []Command{command}, song("song", "song-a"), []string{"song-a"}, 0, "playing")))
		ack := decodeJSON[AckFrame](t, readNextFrame(t, conn))
		if ack.Outcome != "rejected" || ack.RejectionReason != tc.reason {
			t.Fatalf("%s ack = %+v, want rejected/%s", tc.typ, ack, tc.reason)
		}
		readNextFrame(t, conn) // observe
	}
	for _, call := range controller.callsCopy() {
		if call == "seek" || call == "volume" {
			t.Fatalf("unsupported command reached controller: %v", controller.callsCopy())
		}
	}
}

func TestRunnerIgnoresStaleCommands(t *testing.T) {
	server := newChannelTestServer(t, "")
	controller := newFakeController(Capabilities{})
	runner := newTestRunner(t, server, controller, newFakeMedia(), nil)
	cancel, done := startRunner(t, runner)
	defer func() {
		cancel()
		<-done
	}()
	conn := server.accept(t)
	readNextFrame(t, conn)
	command := commandFor("stale", "play", 4, CommandPayload{DesiredState: "playing"})
	conn.send(t, serverSnapshot(snapshotFor(5, []Command{command}, song("song", "song-a"), []string{"song-a"}, 0, "playing")))
	for _, raw := range collectFrames(t, conn, 80*time.Millisecond) {
		if frameType(t, raw) == "session.ack" {
			t.Fatalf("stale command was acknowledged: %s", raw)
		}
	}
}

func TestRunnerSendsPeriodicObservationsWithLatestRevision(t *testing.T) {
	server := newChannelTestServer(t, "/prefix")
	controller := newFakeController(Capabilities{Volume: true})
	controller.setObservation(Observation{State: "playing", Position: 12, Duration: 120, Volume: 0.5, HasVolume: true})
	media := newFakeMedia()
	runner := newTestRunner(t, server, controller, media, func(cfg *Config) {
		cfg.ObserveInterval = 25 * time.Millisecond
		cfg.RenewInterval = 20 * time.Millisecond
	})
	cancel, done := startRunner(t, runner)
	defer func() {
		cancel()
		<-done
	}()
	conn := server.accept(t)
	readNextFrame(t, conn)
	conn.send(t, serverSnapshot(SnapshotData{Revision: 7, Endpoint: &EndpointBinding{DestinationID: "dest-1", IncarnationID: "inc-1", Epoch: 2}, DesiredState: "playing"}))

	var first ObserveFrame
	deadline := time.Now().Add(2 * time.Second)
	for {
		raw := readNextFrame(t, conn)
		if frameType(t, raw) != "session.observe" {
			continue
		}
		first = decodeJSON[ObserveFrame](t, raw)
		if first.ExpectedRevision == 7 {
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("timed out waiting for revision 7 observation")
		}
	}
	if first.IncarnationID != "inc-1" || first.ObservedState != "playing" || first.Position != 12 ||
		first.Volume == nil || *first.Volume != 0.5 {
		t.Fatalf("first observation = %+v", first)
	}

	controller.setObservation(Observation{State: "paused", Position: 15, Duration: 120})
	conn.send(t, serverSnapshot(SnapshotData{Revision: 8, Endpoint: &EndpointBinding{DestinationID: "dest-1", IncarnationID: "inc-1", Epoch: 2}, DesiredState: "paused"}))
	deadline = time.Now().Add(2 * time.Second)
	for {
		raw := readNextFrame(t, conn)
		if frameType(t, raw) != "session.observe" {
			continue
		}
		obs := decodeJSON[ObserveFrame](t, raw)
		if obs.ExpectedRevision == 8 {
			if obs.ObservedState != "paused" || obs.Position != 15 {
				t.Fatalf("revision 8 observation = %+v", obs)
			}
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("timed out waiting for revision 8 observation")
		}
	}
	waitFor(t, 2*time.Second, func() bool {
		_, renews, _ := media.Stats()
		return renews >= 2
	}, "grant renewal")
}

func TestRunnerAdvancesQueueOnNaturalSongEnd(t *testing.T) {
	server := newChannelTestServer(t, "")
	controller := newFakeController(Capabilities{Seek: true, Volume: true})
	controller.setObservation(Observation{State: "stopped", Position: 99.5, Duration: 100})
	runner := newTestRunner(t, server, controller, newFakeMedia(), func(cfg *Config) {
		cfg.ObserveInterval = 15 * time.Millisecond
	})
	cancel, done := startRunner(t, runner)
	defer func() {
		cancel()
		<-done
	}()
	conn := server.accept(t)
	readNextFrame(t, conn)
	media := song("song", "song-a")
	conn.send(t, serverSnapshot(snapshotFor(3, nil, media, []string{"song-a", "song-b", "song-c"}, 0, "playing")))

	controlRaw := readFrameOfType(t, conn, "session.control", 2*time.Second)
	control := decodeJSON[ControlFrame](t, controlRaw)
	if control.Type != "session.control" || control.ExpectedRevision != 3 || control.IncarnationID != "inc-1" ||
		control.Action != "load" || control.Media == nil || control.Media.Kind != "song" || control.Media.PublicID != "song-b" ||
		!reflect.DeepEqual(control.Queue, []string{"song-a", "song-b", "song-c"}) || control.CurrentTrackIndex != 1 ||
		control.Position != 0 || control.DesiredState != "playing" {
		t.Fatalf("control frame = %+v", control)
	}
	if _, err := uuid.Parse(control.RequestID); err != nil {
		t.Fatalf("control requestId %q is not a UUID: %v", control.RequestID, err)
	}
	for _, raw := range collectFrames(t, conn, 80*time.Millisecond) {
		if frameType(t, raw) == "session.control" {
			t.Fatalf("duplicate queue advance control: %s", raw)
		}
	}
}

func TestRunnerDoesNotAdvanceOnEarlyStopOrError(t *testing.T) {
	cases := []struct {
		name    string
		setup   func(*fakeController)
		command *Command
	}{
		{
			name: "early stopped",
			setup: func(f *fakeController) {
				f.setObservation(Observation{State: "stopped", Position: 12, Duration: 100})
			},
		},
		{
			name: "stopped at zero",
			setup: func(f *fakeController) {
				f.setObservation(Observation{State: "stopped", Position: 0, Duration: 100})
			},
		},
		{
			name: "fault near end",
			setup: func(f *fakeController) {
				f.setObservation(Observation{State: "stopped", Position: 99.9, Duration: 100, Fault: true})
			},
		},
		{
			name: "soap error near end",
			setup: func(f *fakeController) {
				f.setObservation(Observation{State: "stopped", Position: 99.9, Duration: 100})
				f.setObserveError(errors.New("soap fault"))
			},
		},
		{
			name: "explicit stop near end",
			setup: func(f *fakeController) {
				f.setObservation(Observation{State: "stopped", Position: 99.9, Duration: 100})
			},
			command: func() *Command {
				cmd := commandFor("stop-1", "stop", 4, CommandPayload{DesiredState: "stopped"})
				return &cmd
			}(),
		},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			server := newChannelTestServer(t, "")
			controller := newFakeController(Capabilities{})
			runner := newTestRunner(t, server, controller, newFakeMedia(), func(cfg *Config) {
				cfg.ObserveInterval = 15 * time.Millisecond
			})
			cancel, done := startRunner(t, runner)
			defer func() {
				cancel()
				<-done
			}()
			conn := server.accept(t)
			readNextFrame(t, conn)
			var commands []Command
			revision := int64(3)
			if tc.command != nil {
				revision = 4
				commands = []Command{*tc.command}
			}
			tc.setup(controller)
			conn.send(t, serverSnapshot(snapshotFor(revision, commands, song("song", "song-a"), []string{"song-a", "song-b"}, 0, "playing")))
			frames := collectFrames(t, conn, 120*time.Millisecond)
			sawObserve := false
			for _, raw := range frames {
				switch frameType(t, raw) {
				case "session.control":
					t.Fatalf("unexpected queue advance: %s", raw)
				case "session.observe":
					sawObserve = true
				}
			}
			if !sawObserve {
				t.Fatal("expected at least one observation")
			}
		})
	}
}

func TestRunnerStopsAdvancesForVideo(t *testing.T) {
	server := newChannelTestServer(t, "")
	controller := newFakeController(Capabilities{})
	controller.setObservation(Observation{State: "stopped", Position: 99.5, Duration: 100})
	runner := newTestRunner(t, server, controller, newFakeMedia(), func(cfg *Config) {
		cfg.ObserveInterval = 15 * time.Millisecond
	})
	cancel, done := startRunner(t, runner)
	defer func() {
		cancel()
		<-done
	}()
	conn := server.accept(t)
	readNextFrame(t, conn)
	conn.send(t, serverSnapshot(snapshotFor(3, nil, song("video", "video-a"), []string{"video-a", "video-b"}, 0, "playing")))
	for _, raw := range collectFrames(t, conn, 100*time.Millisecond) {
		if frameType(t, raw) == "session.control" {
			t.Fatalf("video completion was invented: %s", raw)
		}
	}
}

func TestRunnerReconnectsAndCleansUp(t *testing.T) {
	server := newChannelTestServer(t, "")
	controller := newFakeController(Capabilities{})
	media := newFakeMedia()
	runner := newTestRunner(t, server, controller, media, nil)
	cancel, done := startRunner(t, runner)

	conn1 := server.accept(t)
	readNextFrame(t, conn1)
	conn1.close()

	waitFor(t, 2*time.Second, func() bool {
		_, _, releases := media.Stats()
		stops, _ := controller.Stats()
		return releases >= 1 && stops >= 1
	}, "cleanup after websocket disconnect")

	conn2 := server.accept(t)
	readNextFrame(t, conn2)
	tickets, _, _, _, _ := server.counts()
	if tickets < 2 {
		t.Fatalf("ticket requests = %d, want at least 2", tickets)
	}

	cancel()
	select {
	case err := <-done:
		if err != nil {
			t.Fatalf("Run returned %v on graceful cancel", err)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("runner did not stop after cancel")
	}
	_, _, releases := media.Stats()
	stops, closes := controller.Stats()
	if releases < 2 {
		t.Fatalf("media releases = %d, want at least 2", releases)
	}
	if stops < 2 {
		t.Fatalf("controller stops = %d, want at least 2", stops)
	}
	if closes < 1 {
		t.Fatalf("controller closes = %d, want at least 1", closes)
	}
}

func TestRunnerStopsOnCredentialRefusal(t *testing.T) {
	for _, status := range []int{http.StatusUnauthorized, http.StatusForbidden} {
		t.Run(http.StatusText(status), func(t *testing.T) {
			server := newChannelTestServer(t, "")
			server.setTicketStatus(status)
			controller := newFakeController(Capabilities{})
			runner := newTestRunner(t, server, controller, newFakeMedia(), nil)
			ctx, cancel := contextWithCancel(t)
			defer cancel()
			done := make(chan error, 1)
			go func() { done <- runner.Run(ctx) }()
			select {
			case err := <-done:
				if !errors.Is(err, api.ErrCredentialRejected) {
					t.Fatalf("Run error = %v, want ErrCredentialRejected", err)
				}
			case <-time.After(2 * time.Second):
				t.Fatal("runner kept retrying after credential refusal")
			}
			tickets, _, _, _, _ := server.counts()
			if tickets != 1 {
				t.Fatalf("ticket requests = %d, want 1", tickets)
			}
		})
	}
}

func contextWithCancel(t *testing.T) (context.Context, context.CancelFunc) {
	t.Helper()
	return context.WithCancel(context.Background())
}
