package channel

import "context"

// Capabilities describes optional renderer controls.
type Capabilities struct {
	Seek    bool
	Volume  bool
	NextURI bool
}

// Observation is a renderer transport observation.
type Observation struct {
	// State is one of playing, paused, stopped or unknown.
	State     string
	Position  float64
	Duration  float64
	Volume    float64
	HasVolume bool
	// Fault marks a transport/error state that must not be treated as natural
	// end of playback.
	Fault bool
}

// Controller is implemented by external receiver adapters (DLNA) and by test
// fakes in channel tests.
type Controller interface {
	Capabilities() Capabilities
	Prepare(ctx context.Context, uri string) error
	Load(ctx context.Context, uri string, play bool) error
	Play(ctx context.Context) error
	Pause(ctx context.Context) error
	Stop(ctx context.Context) error
	Seek(ctx context.Context, seconds float64) error
	SetVolume(ctx context.Context, volume float64) (float64, error)
	SetNextURI(ctx context.Context, uri string) error
	Observe(ctx context.Context) (Observation, error)
	Close() error
}

// MediaManager arms media grants for a receiver, renews active grants and
// revokes them when playback stops or the connection closes.
type MediaManager interface {
	Arm(ctx context.Context, destinationID string, media Media) (string, error)
	Renew(ctx context.Context) error
	Release(ctx context.Context) error
}
