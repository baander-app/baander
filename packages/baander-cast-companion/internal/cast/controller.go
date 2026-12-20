package cast

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"strings"
	"sync"
	"time"

	"baander.app/cast-companion/internal/channel"
)

const (
	namespaceConnection = "urn:x-cast:com.google.cast.tp.connection"
	namespaceReceiver   = "urn:x-cast:com.google.cast.receiver"
	receiverID          = "receiver-0"
)

// ControllerOptions configures the Cast controller.
type ControllerOptions struct {
	AppID     string
	Namespace string
	Timeout   time.Duration
}

type castTransport interface {
	Request(ctx context.Context, namespace, destination string, payload map[string]any) (map[string]any, error)
	Send(ctx context.Context, namespace, destination string, payload map[string]any) error
	SetCustomMessageHandler(handler func(namespace string, payload []byte))
	Done() <-chan struct{}
	Err() error
	Close() error
}

// Controller controls one Chromecast through a launched custom CAF receiver app.
type Controller struct {
	device       Device
	appID        string
	namespace    string
	timeout      time.Duration
	transport    castTransport
	mu           sync.Mutex
	appTransport string
	state        channel.Observation
	hasState     bool
	closed       bool
}

var _ channel.Controller = (*Controller)(nil)

// NewController connects to the device and prepares its Cast connection.
func NewController(ctx context.Context, device Device, opts ControllerOptions) (*Controller, error) {
	appID := strings.TrimSpace(opts.AppID)
	if appID == "" {
		return nil, errors.New("cast receiver application id is required")
	}
	namespace := strings.TrimSpace(opts.Namespace)
	if namespace == "" {
		namespace = DefaultNamespace
	}
	timeout := opts.Timeout
	if timeout <= 0 {
		timeout = 5 * time.Second
	}
	controller := &Controller{
		device:    device,
		appID:     appID,
		namespace: namespace,
		timeout:   timeout,
	}
	transport, err := DialTransport(ctx, device.Host, device.Port)
	if err != nil {
		return nil, err
	}
	controller.transport = transport
	controller.transport.SetCustomMessageHandler(controller.handleCustomMessage)
	if err := controller.sendConnect(ctx, receiverID); err != nil {
		_ = controller.transport.Close()
		return nil, err
	}
	return controller, nil
}

// NewControllerWithTransport builds a controller around an injected transport.
func NewControllerWithTransport(device Device, appID, namespace string, transport castTransport) *Controller {
	if strings.TrimSpace(namespace) == "" {
		namespace = DefaultNamespace
	}
	controller := &Controller{
		device:    device,
		appID:     strings.TrimSpace(appID),
		namespace: namespace,
		timeout:   5 * time.Second,
		transport: transport,
	}
	transport.SetCustomMessageHandler(controller.handleCustomMessage)
	_ = controller.sendConnect(context.Background(), receiverID)
	return controller
}

func (c *Controller) withTimeout(ctx context.Context) (context.Context, context.CancelFunc) {
	if ctx == nil {
		ctx = context.Background()
	}
	return context.WithTimeout(ctx, c.timeout)
}

func (c *Controller) sendConnect(ctx context.Context, destination string) error {
	callCtx, cancel := c.withTimeout(ctx)
	defer cancel()
	return c.transport.Send(callCtx, namespaceConnection, destination, map[string]any{"type": "CONNECT"})
}

func (c *Controller) ensureApp(ctx context.Context) error {
	c.mu.Lock()
	transportID := c.appTransport
	c.mu.Unlock()
	if transportID != "" {
		return nil
	}
	callCtx, cancel := c.withTimeout(ctx)
	defer cancel()
	response, err := c.transport.Request(callCtx, namespaceReceiver, receiverID, map[string]any{
		"type":  "LAUNCH",
		"appId": c.appID,
	})
	if err != nil {
		return err
	}
	status, _ := response["status"].(map[string]any)
	applications, _ := status["applications"].([]any)
	for _, candidate := range applications {
		app, _ := candidate.(map[string]any)
		appID, _ := app["appId"].(string)
		if appID != c.appID {
			continue
		}
		transportID, _ := app["transportId"].(string)
		if transportID == "" {
			continue
		}
		if err := c.sendConnect(ctx, transportID); err != nil {
			return err
		}
		c.mu.Lock()
		c.appTransport = transportID
		c.mu.Unlock()
		return nil
	}
	return errors.New("cast receiver application did not launch")
}

func (c *Controller) appDestination() (string, error) {
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.closed || c.transport == nil {
		return "", errors.New("cast controller is closed")
	}
	if c.appTransport == "" {
		return "", errors.New("cast receiver application is not running")
	}
	return c.appTransport, nil
}

func (c *Controller) sendCustom(ctx context.Context, payload map[string]any) error {
	if err := c.ensureApp(ctx); err != nil {
		return err
	}
	destination, err := c.appDestination()
	if err != nil {
		return err
	}
	callCtx, cancel := c.withTimeout(ctx)
	defer cancel()
	return c.transport.Send(callCtx, c.namespace, destination, payload)
}

func inferMediaKind(uri string) string {
	lower := strings.ToLower(uri)
	if strings.Contains(lower, "/receiver/video") || strings.Contains(lower, "/receiver/transcode/") {
		return "video"
	}
	return "song"
}

// Capabilities reports controls supported by the Bånder CAF receiver.
func (c *Controller) Capabilities() channel.Capabilities {
	return channel.Capabilities{Seek: true, Volume: true}
}

// Prepare launches the custom receiver and loads the URI paused.
func (c *Controller) Prepare(ctx context.Context, uri string) error {
	return c.Load(ctx, uri, false)
}

// Load launches the custom receiver and loads the URI in playing or paused state.
func (c *Controller) Load(ctx context.Context, uri string, play bool) error {
	if err := c.sendCustom(ctx, map[string]any{
		"type":         "load",
		"grantId":      "companion",
		"renewalToken": "",
		"renewalUrl":   "",
		"url":          uri,
		"mediaKind":    inferMediaKind(uri),
		"title":        "Bånder",
		"position":     0,
		"paused":       !play,
	}); err != nil {
		return err
	}
	c.setState(channel.Observation{State: stateForPlaying(play), Position: 0})
	return nil
}

func stateForPlaying(play bool) string {
	if play {
		return "playing"
	}
	return "paused"
}

// Play resumes playback.
func (c *Controller) Play(ctx context.Context) error {
	if err := c.sendCustom(ctx, map[string]any{"type": "play"}); err != nil {
		return err
	}
	c.updateState(func(obs *channel.Observation) { obs.State = "playing"; obs.Fault = false })
	return nil
}

// Pause pauses playback.
func (c *Controller) Pause(ctx context.Context) error {
	if err := c.sendCustom(ctx, map[string]any{"type": "pause"}); err != nil {
		return err
	}
	c.updateState(func(obs *channel.Observation) { obs.State = "paused"; obs.Fault = false })
	return nil
}

// Stop stops playback and leaves the receiver app loaded.
func (c *Controller) Stop(ctx context.Context) error {
	if err := c.sendCustom(ctx, map[string]any{"type": "stop"}); err != nil {
		return err
	}
	c.updateState(func(obs *channel.Observation) { obs.State = "stopped"; obs.Fault = true })
	return nil
}

// Seek seeks the receiver to an absolute position in seconds.
func (c *Controller) Seek(ctx context.Context, seconds float64) error {
	if err := c.sendCustom(ctx, map[string]any{"type": "seek", "position": seconds}); err != nil {
		return err
	}
	c.updateState(func(obs *channel.Observation) { obs.Position = seconds })
	return nil
}

// SetVolume sets the receiver element volume in the 0..1 range.
func (c *Controller) SetVolume(ctx context.Context, volume float64) (float64, error) {
	if volume < 0 {
		volume = 0
	}
	if volume > 1 {
		volume = 1
	}
	if err := c.sendCustom(ctx, map[string]any{"type": "volume", "volume": volume}); err != nil {
		return 0, err
	}
	c.updateState(func(obs *channel.Observation) { obs.Volume = volume; obs.HasVolume = true })
	return volume, nil
}

// SetNextURI is not supported by the custom Cast receiver.
func (c *Controller) SetNextURI(context.Context, string) error {
	return errors.New("cast receiver does not support next URI")
}

// Observe returns the latest receiver state reported on the custom namespace.
// It never launches the receiver application; an idle Cast device stays idle.
func (c *Controller) Observe(_ context.Context) (channel.Observation, error) {
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.appTransport == "" {
		return channel.Observation{State: "unknown"}, nil
	}
	obs := c.state
	if !c.hasState {
		obs.State = "unknown"
	}
	select {
	case <-c.transport.Done():
		obs.State = "unknown"
		obs.Fault = true
	default:
	}
	return obs, nil
}

// Close stops the receiver and closes the Cast connection.
func (c *Controller) Close() error {
	c.mu.Lock()
	if c.closed {
		c.mu.Unlock()
		return nil
	}
	c.closed = true
	transport := c.transport
	appTransport := c.appTransport
	c.mu.Unlock()
	if transport == nil {
		return nil
	}
	stopCtx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	if appTransport != "" {
		_ = transport.Send(stopCtx, c.namespace, appTransport, map[string]any{"type": "stop"})
		_ = transport.Send(stopCtx, namespaceConnection, appTransport, map[string]any{"type": "CLOSE"})
	}
	cancel()
	return transport.Close()
}

func (c *Controller) setState(obs channel.Observation) {
	c.mu.Lock()
	c.state = obs
	c.hasState = true
	c.mu.Unlock()
}

func (c *Controller) updateState(update func(*channel.Observation)) {
	c.mu.Lock()
	update(&c.state)
	c.hasState = true
	c.mu.Unlock()
}

func (c *Controller) handleCustomMessage(_ string, payload []byte) {
	var state struct {
		Type     string  `json:"type"`
		State    string  `json:"state"`
		Position float64 `json:"position"`
		Paused   bool    `json:"paused"`
		Ended    bool    `json:"ended"`
		Error    string  `json:"error"`
		Volume   float64 `json:"volume"`
		Duration float64 `json:"duration"`
	}
	decoded := payload
	var encodedString string
	if err := json.Unmarshal(payload, &encodedString); err == nil && strings.TrimSpace(encodedString) != "" {
		decoded = []byte(encodedString)
	}
	if err := json.Unmarshal(decoded, &state); err != nil || state.Type != "state" {
		return
	}
	observed := channel.Observation{
		State:     state.State,
		Position:  state.Position,
		Duration:  state.Duration,
		Volume:    state.Volume,
		HasVolume: state.Volume > 0 || !state.Paused,
		Fault:     state.Error != "",
	}
	if state.State == "stopped" && state.Ended && state.Error == "" {
		observed.Fault = false
	}
	if observed.State == "" {
		observed.State = "unknown"
	}
	c.setState(observed)
}

func (c *Controller) String() string {
	return fmt.Sprintf("cast controller %s (%s)", c.device.FriendlyName, c.device.EndpointID)
}
