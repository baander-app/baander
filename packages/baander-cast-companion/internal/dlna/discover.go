// Package dlna discovers DLNA MediaRenderers over SSDP and controls them with
// generated UPnP AVTransport, RenderingControl and ConnectionManager clients.
package dlna

import (
	"bufio"
	"bytes"
	"context"
	"crypto/tls"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/google/uuid"
	"github.com/huin/goupnp"
)

const (
	// MediaRendererDeviceType is the SSDP search target for DLNA renderers.
	MediaRendererDeviceType = "urn:schemas-upnp-org:device:MediaRenderer:1"
	// DefaultSSDPAddr is the IPv4 SSDP multicast endpoint.
	DefaultSSDPAddr = "239.255.255.250:1900"
)

// Device is a discovered DNLA MediaRenderer description.
type Device struct {
	UDN          string
	FriendlyName string
	EndpointID   string
	Host         string
	Location     *url.URL
	Root         *goupnp.RootDevice
}

// Discovery finds MediaRenderer devices on the LAN.
type Discovery interface {
	Discover(ctx context.Context) ([]Device, error)
}

// SSDPDiscoverer discovers MediaRenderer devices with SSDP M-SEARCH.
type SSDPDiscoverer struct {
	// SSDPAddr overrides the multicast endpoint (default DefaultSSDPAddr).
	SSDPAddr string
	// Timeout bounds a discovery round (default 2 seconds).
	Timeout time.Duration
	// HTTPClient is used to fetch device descriptions; redirects are never followed.
	HTTPClient *http.Client
}

// EndpointIDForUDN derives a stable UUID v5 from a receiver UDN.
func EndpointIDForUDN(udn string) string {
	normalized := strings.ToLower(strings.TrimSpace(udn))
	normalized = strings.TrimPrefix(normalized, "urn:")
	return uuid.NewSHA1(uuid.NameSpaceURL, []byte("baander.app/dlna/"+normalized)).String()
}

func defaultHTTPClient() *http.Client {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.DisableCompression = false
	if transport.TLSClientConfig == nil {
		transport.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12}
	}
	return &http.Client{
		Transport: transport,
		CheckRedirect: func(_ *http.Request, _ []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}
}

// ValidateLANURL accepts only http(s) URLs whose host is an IP literal in the
// loopback, private or link-local ranges (or localhost). Public and unresolved
// hosts are rejected so discovered descriptions cannot become a fetch primitive.
func ValidateLANURL(u *url.URL) error {
	if u == nil {
		return errors.New("URL is nil")
	}
	if u.Scheme != "http" && u.Scheme != "https" {
		return fmt.Errorf("unsupported URL scheme %q", u.Scheme)
	}
	host := u.Hostname()
	if host == "" {
		return errors.New("URL has no host")
	}
	if strings.EqualFold(host, "localhost") {
		return nil
	}
	ip := net.ParseIP(host)
	if ip == nil {
		return fmt.Errorf("host %q is not a literal LAN address", host)
	}
	if !isLANIP(ip) {
		return fmt.Errorf("address %q is outside the allowed LAN scope", host)
	}
	return nil
}

func isLANIP(ip net.IP) bool {
	return ip.IsLoopback() || ip.IsPrivate() || ip.IsLinkLocalUnicast()
}

// FetchDescription requests and parses a UPnP root device description from a
// validated LAN Location URL. Redirects are never followed.
func FetchDescription(ctx context.Context, location *url.URL, client *http.Client) (*goupnp.RootDevice, error) {
	if err := ValidateLANURL(location); err != nil {
		return nil, fmt.Errorf("device location rejected: %w", err)
	}
	if client == nil {
		client = defaultHTTPClient()
	} else {
		cloned := *client
		cloned.CheckRedirect = func(_ *http.Request, _ []*http.Request) error {
			return http.ErrUseLastResponse
		}
		client = &cloned
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, location.String(), nil)
	if err != nil {
		return nil, err
	}
	response, err := client.Do(request)
	if err != nil {
		return nil, fmt.Errorf("fetch device description: %w", err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("fetch device description: HTTP %s", response.Status)
	}
	root := new(goupnp.RootDevice)
	decoder := xml.NewDecoder(io.LimitReader(response.Body, 1<<20))
	decoder.DefaultSpace = goupnp.DeviceXMLNamespace
	decoder.CharsetReader = goupnp.CharsetReaderDefault
	if err := decoder.Decode(root); err != nil {
		return nil, fmt.Errorf("decode device description: %w", err)
	}
	var baseURL *url.URL
	if strings.TrimSpace(root.URLBaseStr) != "" {
		parsed, err := url.Parse(strings.TrimSpace(root.URLBaseStr))
		if err != nil {
			return nil, fmt.Errorf("parse URLBase: %w", err)
		}
		if err := ValidateLANURL(parsed); err != nil {
			return nil, fmt.Errorf("device URLBase rejected: %w", err)
		}
		baseURL = parsed
	} else {
		baseURL = location
	}
	root.SetURLBase(baseURL)
	if strings.TrimSpace(root.Device.UDN) == "" {
		return nil, errors.New("device description has no UDN")
	}
	return root, nil
}

// DeviceFromRoot builds a Device from a parsed root description.
func DeviceFromRoot(root *goupnp.RootDevice, location *url.URL) (Device, error) {
	if root == nil || location == nil {
		return Device{}, errors.New("root device and location are required")
	}
	udn := strings.TrimSpace(root.Device.UDN)
	if udn == "" {
		return Device{}, errors.New("device has no UDN")
	}
	name := strings.TrimSpace(root.Device.FriendlyName)
	if name == "" {
		name = udn
	}
	return Device{
		UDN:          udn,
		FriendlyName: name,
		EndpointID:   EndpointIDForUDN(udn),
		Host:         location.Hostname(),
		Location:     location,
		Root:         root,
	}, nil
}

// Discover performs one SSDP M-SEARCH round and fetches unique device
// descriptions. Responses whose description cannot be validated or fetched are
// skipped.
func (d *SSDPDiscoverer) Discover(ctx context.Context) ([]Device, error) {
	if ctx.Err() != nil {
		return nil, ctx.Err()
	}
	ssdpAddr := strings.TrimSpace(d.SSDPAddr)
	if ssdpAddr == "" {
		ssdpAddr = DefaultSSDPAddr
	}
	timeout := d.Timeout
	if timeout <= 0 {
		timeout = 2 * time.Second
	}
	deadline := time.Now().Add(timeout)
	if ctxDeadline, ok := ctx.Deadline(); ok && ctxDeadline.Before(deadline) {
		deadline = ctxDeadline
	}
	conn, err := net.ListenPacket("udp4", ":0")
	if err != nil {
		return nil, fmt.Errorf("open SSDP socket: %w", err)
	}
	defer conn.Close()
	if err := conn.SetDeadline(deadline); err != nil {
		return nil, err
	}
	mx := int(time.Until(deadline).Seconds())
	if mx < 1 {
		mx = 1
	}
	message := fmt.Sprintf("M-SEARCH * HTTP/1.1\r\nHOST: %s\r\nMAN: \"ssdp:discover\"\r\nMX: %d\r\nST: %s\r\n\r\n", ssdpAddr, mx, MediaRendererDeviceType)
	destination, err := net.ResolveUDPAddr("udp4", ssdpAddr)
	if err != nil {
		return nil, fmt.Errorf("resolve SSDP address: %w", err)
	}
	for i := 0; i < 2; i++ {
		if _, err := conn.WriteTo([]byte(message), destination); err != nil {
			return nil, fmt.Errorf("send SSDP search: %w", err)
		}
	}
	client := d.HTTPClient
	if client == nil {
		client = defaultHTTPClient()
	}
	seen := make(map[string]bool)
	devices := make([]Device, 0)
	buffer := make([]byte, 4096)
	for {
		if ctx.Err() != nil {
			return devices, ctx.Err()
		}
		n, _, err := conn.ReadFrom(buffer)
		if err != nil {
			var netErr net.Error
			if errors.As(err, &netErr) && netErr.Timeout() {
				break
			}
			break
		}
		location, searchTarget, usn := parseSSDPResponse(buffer[:n])
		if location == "" {
			continue
		}
		if searchTarget != "" && searchTarget != MediaRendererDeviceType && !strings.Contains(searchTarget, "MediaRenderer") {
			continue
		}
		if seen[location] {
			continue
		}
		seen[location] = true
		parsed, err := url.Parse(location)
		if err != nil {
			continue
		}
		if err := ValidateLANURL(parsed); err != nil {
			continue
		}
		fetchCtx, cancel := context.WithTimeout(ctx, 3*time.Second)
		root, err := FetchDescription(fetchCtx, parsed, client)
		cancel()
		if err != nil {
			continue
		}
		device, err := DeviceFromRoot(root, parsed)
		if err != nil {
			continue
		}
		if strings.TrimSpace(device.UDN) == "" && usn != "" {
			device.UDN = strings.SplitN(usn, "::", 2)[0]
			device.EndpointID = EndpointIDForUDN(device.UDN)
		}
		devices = append(devices, device)
	}
	return devices, nil
}

func parseSSDPResponse(packet []byte) (location, searchTarget, usn string) {
	response, err := http.ReadResponse(bufio.NewReader(bytes.NewReader(packet)), &http.Request{Method: http.MethodGet})
	if err != nil {
		return "", "", ""
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return "", "", ""
	}
	return response.Header.Get("Location"), response.Header.Get("ST"), response.Header.Get("USN")
}
