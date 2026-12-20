package channel

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"log"
	"math"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/google/uuid"

	"baander.app/cast-companion/internal/api"
)

const (
	defaultObserveInterval = 2 * time.Second
	defaultRenewInterval   = 60 * time.Second
	defaultReconnectMin    = 1 * time.Second
	defaultReconnectMax    = 30 * time.Second
	defaultCleanupTimeout  = 5 * time.Second
	defaultEndTolerance    = 2.0 // seconds
	defaultCommandTimeout  = 15 * time.Second
)

// Config configures one receiver's channel runner.
type Config struct {
	Base        *url.URL
	HTTPClient  *http.Client
	CompanionID string
	Credential  string
	DeviceID    string
	EndpointID  string
	Name        string
	Kind        string
	Controller  Controller
	Media       MediaManager

	ObserveInterval time.Duration
	RenewInterval   time.Duration
	ReconnectMin    time.Duration
	ReconnectMax    time.Duration
	EndTolerance    float64
	CleanupTimeout  time.Duration
	Logger          *log.Logger
	NewRequestID    func() string
}

// Runner maintains one receiver's WebSocket channel, reconnects with bounded
// backoff and cleans up renderer playback and media grants on disconnect.
type Runner struct {
	cfg    Config
	logger *log.Logger
}

// NewRunner validates cfg and applies defaults.
func NewRunner(cfg Config) (*Runner, error) {
	if cfg.Base == nil {
		return nil, errors.New("server base is required")
	}
	if strings.TrimSpace(cfg.CompanionID) == "" {
		return nil, errors.New("companion id is required")
	}
	if strings.TrimSpace(cfg.Credential) == "" {
		return nil, errors.New("companion credential is required")
	}
	if strings.TrimSpace(cfg.DeviceID) == "" {
		return nil, errors.New("device id is required")
	}
	if strings.TrimSpace(cfg.EndpointID) == "" {
		return nil, errors.New("endpoint id is required")
	}
	if strings.TrimSpace(cfg.Name) == "" {
		return nil, errors.New("endpoint name is required")
	}
	if strings.TrimSpace(cfg.Kind) == "" {
		cfg.Kind = "dlna"
	}
	if cfg.Kind != "dlna" && cfg.Kind != "cast" {
		return nil, errors.New("endpoint kind must be dlna or cast")
	}
	if cfg.Controller == nil {
		return nil, errors.New("controller is required")
	}
	if cfg.ObserveInterval <= 0 {
		cfg.ObserveInterval = defaultObserveInterval
	}
	if cfg.RenewInterval <= 0 {
		cfg.RenewInterval = defaultRenewInterval
	}
	if cfg.ReconnectMin <= 0 {
		cfg.ReconnectMin = defaultReconnectMin
	}
	if cfg.ReconnectMax <= 0 {
		cfg.ReconnectMax = defaultReconnectMax
	}
	if cfg.ReconnectMax < cfg.ReconnectMin {
		cfg.ReconnectMax = cfg.ReconnectMin
	}
	if cfg.EndTolerance < 0 {
		cfg.EndTolerance = defaultEndTolerance
	}
	if cfg.EndTolerance == 0 {
		cfg.EndTolerance = defaultEndTolerance
	}
	if cfg.CleanupTimeout <= 0 {
		cfg.CleanupTimeout = defaultCleanupTimeout
	}
	if cfg.Logger == nil {
		cfg.Logger = log.New(io.Discard, "", 0)
	}
	if cfg.NewRequestID == nil {
		cfg.NewRequestID = uuid.NewString
	}
	return &Runner{cfg: cfg, logger: cfg.Logger}, nil
}

func (r *Runner) logf(format string, args ...any) {
	r.logger.Printf(format, args...)
}

// Run connects forever, reconnecting with bounded backoff, until ctx is
// canceled or the companion credential is refused.
func (r *Runner) Run(ctx context.Context) error {
	defer func() {
		_ = r.cfg.Controller.Close()
	}()
	backoff := r.cfg.ReconnectMin
	dirty := false
	cleanup := func() error {
		if !dirty {
			return nil
		}
		err := r.cleanupReceiver()
		dirty = false
		return err
	}
	for {
		if ctx.Err() != nil {
			_ = cleanup()
			return nil
		}
		ticket, err := RequestTicket(ctx, r.cfg.Base, r.cfg.HTTPClient, r.cfg.CompanionID, r.cfg.Credential)
		if err != nil {
			if errors.Is(err, api.ErrCredentialRejected) {
				_ = cleanup()
				return err
			}
			if ctx.Err() != nil {
				_ = cleanup()
				return nil
			}
			r.logf("channel %s: %v; reconnecting in %s", r.cfg.EndpointID, err, backoff)
			if !sleepContext(ctx, backoff) {
				_ = cleanup()
				return nil
			}
			backoff = nextBackoff(backoff, r.cfg.ReconnectMax)
			continue
		}
		ws, err := dialChannel(ctx, r.cfg.Base, ticket)
		if err != nil {
			if errors.Is(err, api.ErrCredentialRejected) {
				_ = cleanup()
				return err
			}
			if ctx.Err() != nil {
				_ = cleanup()
				return nil
			}
			r.logf("channel %s: %v; reconnecting in %s", r.cfg.EndpointID, err, backoff)
			if !sleepContext(ctx, backoff) {
				_ = cleanup()
				return nil
			}
			backoff = nextBackoff(backoff, r.cfg.ReconnectMax)
			continue
		}
		backoff = r.cfg.ReconnectMin
		dirty = true
		err = r.runConnection(ctx, ws)
		ws.close()
		cleanupErr := cleanup()
		if ctx.Err() != nil {
			if errors.Is(cleanupErr, api.ErrCredentialRejected) {
				return cleanupErr
			}
			return nil
		}
		if errors.Is(err, api.ErrCredentialRejected) {
			return err
		}
		if errors.Is(cleanupErr, api.ErrCredentialRejected) {
			return cleanupErr
		}
		if err != nil {
			r.logf("channel %s disconnected: %v; reconnecting in %s", r.cfg.EndpointID, err, backoff)
		} else {
			r.logf("channel %s disconnected; reconnecting in %s", r.cfg.EndpointID, backoff)
		}
		if !sleepContext(ctx, backoff) {
			return nil
		}
		backoff = nextBackoff(backoff, r.cfg.ReconnectMax)
	}
}

func nextBackoff(current, maximum time.Duration) time.Duration {
	next := current * 2
	if next <= 0 || next > maximum {
		return maximum
	}
	return next
}

func sleepContext(ctx context.Context, duration time.Duration) bool {
	if duration <= 0 {
		return ctx.Err() == nil
	}
	timer := time.NewTimer(duration)
	defer timer.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-timer.C:
		return true
	}
}

func (r *Runner) cleanupReceiver() error {
	cleanupCtx, cancel := context.WithTimeout(context.Background(), r.cfg.CleanupTimeout)
	defer cancel()
	var firstErr error
	if err := r.cfg.Controller.Stop(cleanupCtx); err != nil && firstErr == nil {
		firstErr = err
	}
	if r.cfg.Media != nil {
		if err := r.cfg.Media.Release(cleanupCtx); err != nil && firstErr == nil {
			firstErr = err
		}
	}
	if firstErr != nil {
		r.logf("channel %s cleanup: %v", r.cfg.EndpointID, firstErr)
	}
	return firstErr
}

type connectionState struct {
	revision        int64
	hasRevision     bool
	bound           *EndpointBinding
	snapshot        SnapshotData
	processed       map[string]AckFrame
	blockNaturalEnd bool
	lastObservation Observation
	hasObservation  bool
}

type incomingMessage struct {
	data []byte
	err  error
}

func (r *Runner) runConnection(ctx context.Context, ws *wsClient) error {
	connCtx, cancel := context.WithCancel(ctx)
	defer cancel()

	readMessages := make(chan incomingMessage, 16)
	go func() {
		defer close(readMessages)
		for {
			_, data, err := ws.conn.ReadMessage()
			if err != nil {
				select {
				case readMessages <- incomingMessage{err: err}:
				case <-connCtx.Done():
				}
				return
			}
			copied := append([]byte(nil), data...)
			select {
			case readMessages <- incomingMessage{data: copied}:
			case <-connCtx.Done():
				return
			}
		}
	}()
	defer func() {
		cancel()
		ws.close()
		for range readMessages {
			// Wait for the reader goroutine to exit.
		}
	}()

	endpoint := EndpointFrame{
		Type:         "session.endpoint",
		DeviceID:     r.cfg.DeviceID,
		EndpointID:   r.cfg.EndpointID,
		Name:         r.cfg.Name,
		Kind:         r.cfg.Kind,
		Capabilities: []string{"song", "video", "volume"},
	}
	if err := ws.writeJSON(endpoint); err != nil {
		return err
	}

	state := &connectionState{processed: make(map[string]AckFrame)}
	observeTicker := time.NewTicker(r.cfg.ObserveInterval)
	defer observeTicker.Stop()
	renewTicker := time.NewTicker(r.cfg.RenewInterval)
	defer renewTicker.Stop()

	for {
		select {
		case <-ctx.Done():
			return nil
		case message, ok := <-readMessages:
			if !ok {
				return io.EOF
			}
			if message.err != nil {
				if ctx.Err() != nil {
					return nil
				}
				return message.err
			}
			if err := r.handleServerMessage(connCtx, ws, state, message.data); err != nil {
				return err
			}
		case <-observeTicker.C:
			if state.bound != nil && state.hasRevision {
				if err := r.sendObservation(connCtx, ws, state); err != nil {
					return err
				}
			}
		case <-renewTicker.C:
			if r.cfg.Media != nil {
				if err := r.cfg.Media.Renew(connCtx); err != nil {
					if errors.Is(err, api.ErrCredentialRejected) {
						return err
					}
					r.logf("channel %s grant renewal: %v", r.cfg.EndpointID, err)
				}
			}
		}
	}
}

func (r *Runner) handleServerMessage(ctx context.Context, ws *wsClient, state *connectionState, data []byte) error {
	var message serverMessage
	if err := json.Unmarshal(data, &message); err != nil {
		r.logf("channel %s: ignoring invalid server message", r.cfg.EndpointID)
		return nil
	}
	switch message.Type {
	case "connected":
		return nil
	case "session.snapshot":
		var snapshot SnapshotData
		if err := json.Unmarshal(message.Data, &snapshot); err != nil {
			r.logf("channel %s: ignoring invalid session snapshot", r.cfg.EndpointID)
			return nil
		}
		return r.handleSnapshot(ctx, ws, state, snapshot)
	default:
		return nil
	}
}

func (r *Runner) handleSnapshot(ctx context.Context, ws *wsClient, state *connectionState, snapshot SnapshotData) error {
	if state.hasRevision && snapshot.Revision < state.revision {
		return nil
	}
	state.revision = snapshot.Revision
	state.hasRevision = true
	state.snapshot = snapshot
	if snapshot.Endpoint != nil && strings.TrimSpace(snapshot.Endpoint.IncarnationID) != "" {
		boundChanged := state.bound == nil ||
			state.bound.IncarnationID != snapshot.Endpoint.IncarnationID ||
			state.bound.Epoch != snapshot.Endpoint.Epoch
		endpoint := *snapshot.Endpoint
		state.bound = &endpoint
		if boundChanged {
			state.processed = make(map[string]AckFrame)
			state.blockNaturalEnd = false
		}
	}
	if state.bound == nil {
		return nil
	}
	for _, command := range snapshot.Commands {
		if command.IncarnationID != state.bound.IncarnationID || command.Epoch != state.bound.Epoch {
			continue
		}
		if command.Revision != snapshot.Revision {
			continue
		}
		if !command.ExpiresAt.IsZero() && !time.Now().Before(command.ExpiresAt) {
			continue
		}
		if ack, ok := state.processed[command.ID]; ok {
			if err := ws.writeJSON(ack); err != nil {
				return err
			}
			continue
		}
		ack, err := r.executeCommand(ctx, state, command)
		if err != nil {
			return err
		}
		state.processed[command.ID] = ack
		if err := ws.writeJSON(ack); err != nil {
			return err
		}
		if err := r.sendObservation(ctx, ws, state); err != nil {
			return err
		}
	}
	return nil
}

func baseAck(command Command, outcome, reason string) AckFrame {
	return AckFrame{
		Type:            "session.ack",
		CommandID:       command.ID,
		AttemptID:       command.AttemptID,
		Revision:        command.Revision,
		IncarnationID:   command.IncarnationID,
		Epoch:           command.Epoch,
		Outcome:         outcome,
		RejectionReason: reason,
	}
}

func rejectAck(command Command, reason string) AckFrame {
	return baseAck(command, "rejected", reason)
}

func floatPointer(value float64) *float64 {
	if math.IsNaN(value) || math.IsInf(value, 0) || value < 0 {
		value = 0
	}
	return &value
}

func clampVolumePointer(value float64) *float64 {
	if math.IsNaN(value) || value < 0 {
		value = 0
	}
	if value > 1 {
		value = 1
	}
	return &value
}

func (r *Runner) commandContext(ctx context.Context) (context.Context, context.CancelFunc) {
	return context.WithTimeout(ctx, defaultCommandTimeout)
}

func (r *Runner) currentPosition(ctx context.Context, state *connectionState) float64 {
	observeCtx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	obs, err := r.cfg.Controller.Observe(observeCtx)
	if err == nil {
		if !math.IsNaN(obs.Position) && obs.Position >= 0 {
			state.lastObservation = obs
			state.hasObservation = true
			return obs.Position
		}
	}
	if state.hasObservation && state.lastObservation.Position >= 0 {
		return state.lastObservation.Position
	}
	return 0
}

func (r *Runner) executeCommand(ctx context.Context, state *connectionState, command Command) (AckFrame, error) {
	commandCtx, cancel := r.commandContext(ctx)
	defer cancel()
	payload := command.Payload
	caps := r.cfg.Controller.Capabilities()

	switch command.Type {
	case "prepare":
		state.blockNaturalEnd = false
		if payload.Media == nil {
			ack := baseAck(command, "prepared", "")
			ack.Position = floatPointer(payload.Position)
			return ack, nil
		}
		localURL, reason, err := r.armMediaChecked(commandCtx, state, payload.Media)
		if err != nil {
			return AckFrame{}, err
		}
		if reason != nil {
			return rejectAck(command, *reason), nil
		}
		if err := r.cfg.Controller.Prepare(commandCtx, localURL); err != nil {
			return rejectAck(command, "destination_media_unsupported"), nil
		}
		ack := baseAck(command, "prepared", "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		return ack, nil

	case "start", "load":
		state.blockNaturalEnd = false
		outcome := "started"
		if command.Type == "load" {
			outcome = "applied"
		}
		if payload.Media == nil {
			if payload.DesiredState == "playing" {
				return rejectAck(command, "destination_media_unsupported"), nil
			}
			if payload.DesiredState == "paused" {
				if err := r.cfg.Controller.Pause(commandCtx); err != nil {
					return rejectAck(command, "unknown"), nil
				}
			} else if err := r.cfg.Controller.Stop(commandCtx); err != nil {
				return rejectAck(command, "unknown"), nil
			}
			ack := baseAck(command, outcome, "")
			ack.Position = floatPointer(r.currentPosition(commandCtx, state))
			return ack, nil
		}
		localURL, reason, err := r.armMediaChecked(commandCtx, state, payload.Media)
		if err != nil {
			return AckFrame{}, err
		}
		if reason != nil {
			return rejectAck(command, *reason), nil
		}
		switch payload.DesiredState {
		case "stopped":
			if err := r.cfg.Controller.Prepare(commandCtx, localURL); err != nil {
				return rejectAck(command, "destination_media_unsupported"), nil
			}
			if payload.Position > 0 && caps.Seek {
				if err := r.cfg.Controller.Seek(commandCtx, payload.Position); err != nil {
					return rejectAck(command, "unknown"), nil
				}
			}
			if err := r.cfg.Controller.Stop(commandCtx); err != nil {
				return rejectAck(command, "unknown"), nil
			}
		case "paused":
			if err := r.cfg.Controller.Load(commandCtx, localURL, false); err != nil {
				return rejectAck(command, "destination_media_unsupported"), nil
			}
			if payload.Position > 0 && caps.Seek {
				if err := r.cfg.Controller.Seek(commandCtx, payload.Position); err != nil {
					return rejectAck(command, "unknown"), nil
				}
			}
		default:
			if err := r.cfg.Controller.Load(commandCtx, localURL, true); err != nil {
				return rejectAck(command, "destination_media_unsupported"), nil
			}
			if payload.Position > 0 && caps.Seek {
				if err := r.cfg.Controller.Seek(commandCtx, payload.Position); err != nil {
					return rejectAck(command, "unknown"), nil
				}
			}
		}
		ack := baseAck(command, outcome, "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		return ack, nil

	case "play":
		state.blockNaturalEnd = false
		if err := r.cfg.Controller.Play(commandCtx); err != nil {
			return rejectAck(command, "unknown"), nil
		}
		ack := baseAck(command, "playing", "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		return ack, nil

	case "pause":
		state.blockNaturalEnd = true
		if err := r.cfg.Controller.Pause(commandCtx); err != nil {
			return rejectAck(command, "unknown"), nil
		}
		ack := baseAck(command, "paused", "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		return ack, nil

	case "stop":
		state.blockNaturalEnd = true
		if err := r.cfg.Controller.Stop(commandCtx); err != nil {
			return rejectAck(command, "unknown"), nil
		}
		ack := baseAck(command, "stopped", "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		if r.cfg.Media != nil {
			if err := r.cfg.Media.Release(commandCtx); err != nil {
				if errors.Is(err, api.ErrCredentialRejected) {
					return AckFrame{}, err
				}
				r.logf("channel %s release grants: %v", r.cfg.EndpointID, err)
			}
		}
		return ack, nil

	case "quiesce":
		state.blockNaturalEnd = true
		if err := r.cfg.Controller.Pause(commandCtx); err != nil {
			if stopErr := r.cfg.Controller.Stop(commandCtx); stopErr != nil {
				return rejectAck(command, "unknown"), nil
			}
		}
		ack := baseAck(command, "quiesced", "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		return ack, nil

	case "seek":
		state.blockNaturalEnd = true
		if !caps.Seek {
			return rejectAck(command, "destination_media_unsupported"), nil
		}
		if math.IsNaN(payload.Position) || math.IsInf(payload.Position, 0) || payload.Position < 0 {
			return rejectAck(command, "unknown"), nil
		}
		if err := r.cfg.Controller.Seek(commandCtx, payload.Position); err != nil {
			return rejectAck(command, "unknown"), nil
		}
		ack := baseAck(command, "applied", "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		return ack, nil

	case "queue":
		ack := baseAck(command, "applied", "")
		position := payload.Position
		if state.hasObservation {
			position = state.lastObservation.Position
		}
		ack.Position = floatPointer(position)
		return ack, nil

	case "subtitle":
		ack := baseAck(command, "applied", "")
		ack.Position = floatPointer(r.currentPosition(commandCtx, state))
		return ack, nil

	case "volume":
		if payload.Volume == nil {
			return rejectAck(command, "unknown"), nil
		}
		if !caps.Volume {
			return rejectAck(command, "unknown"), nil
		}
		actual, err := r.cfg.Controller.SetVolume(commandCtx, *payload.Volume)
		if err != nil {
			return rejectAck(command, "unknown"), nil
		}
		ack := baseAck(command, "applied", "")
		ack.Volume = clampVolumePointer(actual)
		position := r.currentPosition(commandCtx, state)
		ack.Position = floatPointer(position)
		return ack, nil

	default:
		return rejectAck(command, "unknown"), nil
	}
}

// armMediaChecked distinguishes fatal credential errors from command-level
// media rejection reasons.
func (r *Runner) armMediaChecked(ctx context.Context, state *connectionState, media *Media) (string, *string, error) {
	if media == nil || (media.Kind != "song" && media.Kind != "video") || strings.TrimSpace(media.PublicID) == "" {
		reason := "destination_media_unsupported"
		return "", &reason, nil
	}
	if r.cfg.Media == nil || state.bound == nil || strings.TrimSpace(state.bound.DestinationID) == "" {
		reason := "destination_media_unsupported"
		return "", &reason, nil
	}
	localURL, err := r.cfg.Media.Arm(ctx, state.bound.DestinationID, *media)
	if err != nil {
		if errors.Is(err, api.ErrCredentialRejected) {
			return "", nil, err
		}
		reason := "unknown"
		if api.IsHTTPStatus(err, http.StatusConflict) {
			reason = "destination_media_unsupported"
		}
		return "", &reason, nil
	}
	if strings.TrimSpace(localURL) == "" {
		reason := "unknown"
		return "", &reason, nil
	}
	return localURL, nil, nil
}

func normalizeObservedState(state string) string {
	switch strings.ToLower(strings.TrimSpace(state)) {
	case "playing", "paused", "stopped", "unknown":
		return strings.ToLower(strings.TrimSpace(state))
	default:
		return "unknown"
	}
}

func (r *Runner) isNaturalEnd(state *connectionState, obs Observation) bool {
	if state.bound == nil || !state.hasRevision || obs.Fault || state.blockNaturalEnd {
		return false
	}
	if state.snapshot.DesiredState != "playing" {
		return false
	}
	if state.snapshot.Media == nil || state.snapshot.Media.Kind != "song" {
		return false
	}
	nextIndex := state.snapshot.CurrentTrackIndex + 1
	if nextIndex < 0 || nextIndex >= len(state.snapshot.Queue) || strings.TrimSpace(state.snapshot.Queue[nextIndex]) == "" {
		return false
	}
	if obs.State != "stopped" {
		return false
	}
	if math.IsNaN(obs.Position) || math.IsNaN(obs.Duration) || obs.Duration <= 0 || obs.Position <= 0 {
		return false
	}
	return obs.Position >= obs.Duration-r.cfg.EndTolerance
}

func (r *Runner) buildControlFrame(state *connectionState) ControlFrame {
	nextIndex := state.snapshot.CurrentTrackIndex + 1
	queue := append([]string(nil), state.snapshot.Queue...)
	if queue == nil {
		queue = []string{}
	}
	return ControlFrame{
		Type:              "session.control",
		RequestID:         r.cfg.NewRequestID(),
		ExpectedRevision:  state.revision,
		IncarnationID:     state.bound.IncarnationID,
		Action:            "load",
		Media:             &Media{Kind: "song", PublicID: queue[nextIndex]},
		Queue:             queue,
		CurrentTrackIndex: nextIndex,
		Position:          0,
		DesiredState:      "playing",
	}
}

func (r *Runner) sendObservation(ctx context.Context, ws *wsClient, state *connectionState) error {
	if state.bound == nil || !state.hasRevision {
		return nil
	}
	observeCtx, cancel := context.WithTimeout(ctx, 3*time.Second)
	obs, err := r.cfg.Controller.Observe(observeCtx)
	cancel()
	if err != nil {
		obs.State = "unknown"
		obs.Fault = true
	}
	obs.State = normalizeObservedState(obs.State)
	state.lastObservation = obs
	state.hasObservation = true

	switch obs.State {
	case "playing":
		if obs.Fault || err != nil {
			state.blockNaturalEnd = true
		} else {
			state.blockNaturalEnd = false
		}
	case "stopped":
		if !obs.Fault && err == nil && !state.blockNaturalEnd && r.isNaturalEnd(state, obs) {
			control := r.buildControlFrame(state)
			if writeErr := ws.writeJSON(control); writeErr != nil {
				return writeErr
			}
		}
		state.blockNaturalEnd = true
	case "paused":
		state.blockNaturalEnd = true
	case "unknown":
		state.blockNaturalEnd = true
	}

	position := obs.Position
	if math.IsNaN(position) || math.IsInf(position, 0) || position < 0 {
		position = 0
	}
	frame := ObserveFrame{
		Type:             "session.observe",
		IncarnationID:    state.bound.IncarnationID,
		ExpectedRevision: state.revision,
		ObservedState:    obs.State,
		Position:         position,
	}
	if obs.HasVolume {
		frame.Volume = clampVolumePointer(obs.Volume)
	}
	return ws.writeJSON(frame)
}
