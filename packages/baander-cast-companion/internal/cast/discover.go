// Package cast discovers Chromecast devices over mDNS and controls the custom
// Bånder CAF receiver with a bounded, serialized Cast V2 transport.
package cast

import (
	"context"
	"errors"
	"strings"
	"time"

	"github.com/google/uuid"
	"github.com/vishen/go-chromecast/dns"
)

const (
	// DefaultPort is the Cast V2 control port.
	DefaultPort = 8009
	// DefaultNamespace is the custom CAF receiver namespace.
	DefaultNamespace = "urn:x-cast:app.baander.playback"
)

// Device is one discovered Chromecast device.
type Device struct {
	UUID         string
	FriendlyName string
	EndpointID   string
	Host         string
	Port         int
}

// Discovery finds Cast devices on the LAN.
type Discovery interface {
	Discover(ctx context.Context) ([]Device, error)
}

// EndpointIDForUUID derives a stable UUID v5 from a Cast device UUID.
func EndpointIDForUUID(id string) string {
	normalized := strings.ToLower(strings.TrimSpace(id))
	return uuid.NewSHA1(uuid.NameSpaceURL, []byte("baander.app/cast/"+normalized)).String()
}

// MDNSDiscoverer discovers _googlecast._tcp devices with zeroconf.
type MDNSDiscoverer struct {
	// Timeout bounds one discovery round (default 3 seconds).
	Timeout time.Duration
}

func (d *MDNSDiscoverer) Discover(ctx context.Context) ([]Device, error) {
	if ctx.Err() != nil {
		return nil, ctx.Err()
	}
	timeout := d.Timeout
	if timeout <= 0 {
		timeout = 3 * time.Second
	}
	roundCtx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	entries, err := dns.DiscoverCastDNSEntries(roundCtx, nil)
	if err != nil {
		return nil, err
	}
	seen := make(map[string]bool)
	devices := make([]Device, 0, 4)
	for {
		select {
		case <-roundCtx.Done():
			return devices, nil
		case entry, ok := <-entries:
			if !ok {
				return devices, nil
			}
			host := castEntryHost(entry)
			if host == "" || strings.TrimSpace(entry.UUID) == "" {
				continue
			}
			if seen[entry.UUID] {
				continue
			}
			seen[entry.UUID] = true
			name := strings.TrimSpace(entry.DeviceName)
			if name == "" {
				name = strings.TrimSpace(entry.Name)
			}
			if name == "" {
				name = entry.UUID
			}
			port := entry.Port
			if port <= 0 {
				port = DefaultPort
			}
			devices = append(devices, Device{
				UUID:         entry.UUID,
				FriendlyName: name,
				EndpointID:   EndpointIDForUUID(entry.UUID),
				Host:         host,
				Port:         port,
			})
		}
	}
}

func castEntryHost(entry dns.CastEntry) string {
	if entry.AddrV4 != nil {
		return entry.AddrV4.String()
	}
	if entry.AddrV6 != nil {
		return entry.AddrV6.String()
	}
	return ""
}

var errTransportClosed = errors.New("cast transport is closed")
