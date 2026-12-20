// Package channel implements the companion WebSocket protocol and the
// per-receiver command runner.
package channel

import (
	"encoding/json"
	"time"
)

// Media identifies the selected media in a command or snapshot.
type Media struct {
	Kind     string          `json:"kind"`
	PublicID string          `json:"publicId"`
	Viewing  json.RawMessage `json:"viewing,omitempty"`
}

// CommandPayload is the playback state attached to a session command.
type CommandPayload struct {
	Media             *Media   `json:"media"`
	Queue             []string `json:"queue"`
	CurrentTrackIndex int      `json:"currentTrackIndex"`
	Position          float64  `json:"position"`
	DesiredState      string   `json:"desiredState"`
	Volume            *float64 `json:"volume,omitempty"`
}

// Command is one server command addressed to the receiver endpoint.
type Command struct {
	ID            string         `json:"id"`
	AttemptID     string         `json:"attemptId"`
	Revision      int64          `json:"revision"`
	IncarnationID string         `json:"incarnationId"`
	Epoch         int64          `json:"epoch"`
	Type          string         `json:"type"`
	Payload       CommandPayload `json:"payload"`
	ExpiresAt     time.Time      `json:"expiresAt"`
}

// EndpointBinding is the registration answer for this receiver endpoint.
type EndpointBinding struct {
	DestinationID string `json:"destinationId"`
	IncarnationID string `json:"incarnationId"`
	Epoch         int64  `json:"epoch"`
	Capability    string `json:"capability"`
}

// SnapshotData is the session snapshot carried by a session.snapshot frame.
type SnapshotData struct {
	Revision            int64            `json:"revision"`
	ActiveIncarnationID string           `json:"activeIncarnationId"`
	Endpoint            *EndpointBinding `json:"endpoint,omitempty"`
	Commands            []Command        `json:"commands"`
	Media               *Media           `json:"media"`
	Queue               []string         `json:"queue"`
	CurrentTrackIndex   int              `json:"currentTrackIndex"`
	Position            float64          `json:"position"`
	DesiredState        string           `json:"desiredState"`
}

// EndpointFrame registers this receiver as a DLNA or Cast playback endpoint.
type EndpointFrame struct {
	Type         string   `json:"type"`
	DeviceID     string   `json:"deviceId"`
	EndpointID   string   `json:"endpointId"`
	Name         string   `json:"name"`
	Kind         string   `json:"kind"`
	Capabilities []string `json:"capabilities"`
}

// AckFrame answers one command.
type AckFrame struct {
	Type            string   `json:"type"`
	CommandID       string   `json:"commandId"`
	AttemptID       string   `json:"attemptId"`
	Revision        int64    `json:"revision"`
	IncarnationID   string   `json:"incarnationId"`
	Epoch           int64    `json:"epoch"`
	Outcome         string   `json:"outcome"`
	Position        *float64 `json:"position,omitempty"`
	Volume          *float64 `json:"volume,omitempty"`
	RejectionReason string   `json:"rejectionReason,omitempty"`
}

// ObserveFrame reports the receiver's observed transport state.
type ObserveFrame struct {
	Type             string   `json:"type"`
	IncarnationID    string   `json:"incarnationId"`
	ExpectedRevision int64    `json:"expectedRevision"`
	ObservedState    string   `json:"observedState"`
	Position         float64  `json:"position"`
	Volume           *float64 `json:"volume,omitempty"`
}

// ControlFrame requests a session control (used for song queue advancement).
type ControlFrame struct {
	Type              string   `json:"type"`
	RequestID         string   `json:"requestId"`
	ExpectedRevision  int64    `json:"expectedRevision"`
	IncarnationID     string   `json:"incarnationId"`
	Action            string   `json:"action"`
	Media             *Media   `json:"media"`
	Queue             []string `json:"queue"`
	CurrentTrackIndex int      `json:"currentTrackIndex"`
	Position          float64  `json:"position"`
	DesiredState      string   `json:"desiredState"`
}

type serverMessage struct {
	Type string          `json:"type"`
	Data json.RawMessage `json:"data"`
}
