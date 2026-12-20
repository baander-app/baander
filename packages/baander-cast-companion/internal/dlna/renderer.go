package dlna

import (
	"context"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"math"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/huin/goupnp"
	"github.com/huin/goupnp/dcps/av1"
	"github.com/huin/goupnp/scpd"

	"baander.app/cast-companion/internal/channel"
)

// ErrActionUnsupported reports an optional renderer action that its SCPD does
// not advertise.
var ErrActionUnsupported = errors.New("renderer does not support this action")

// RendererOptions tunes the DLNA controller.
type RendererOptions struct {
	// HTTPClient is used for SCPD and SOAP requests; redirects are never followed.
	HTTPClient *http.Client
	// Timeout bounds each SOAP call (default 5 seconds).
	Timeout time.Duration
}

type avTransportClient interface {
	SetAVTransportURICtx(ctx context.Context, instanceID uint32, currentURI, currentURIMetaData string) error
	SetNextAVTransportURICtx(ctx context.Context, instanceID uint32, nextURI, nextURIMetaData string) error
	PlayCtx(ctx context.Context, instanceID uint32, speed string) error
	PauseCtx(ctx context.Context, instanceID uint32) error
	StopCtx(ctx context.Context, instanceID uint32) error
	SeekCtx(ctx context.Context, instanceID uint32, unit, target string) error
	GetTransportInfoCtx(ctx context.Context, instanceID uint32) (currentTransportState, currentTransportStatus, currentSpeed string, err error)
	GetPositionInfoCtx(ctx context.Context, instanceID uint32) (track uint32, trackDuration, trackMetaData, trackURI, relTime, absTime string, relCount, absCount int32, err error)
}

type renderingControlClient interface {
	GetVolumeCtx(ctx context.Context, instanceID uint32, channel string) (uint16, error)
	SetVolumeCtx(ctx context.Context, instanceID uint32, channel string, desiredVolume uint16) error
}

type connectionManagerClient interface {
	GetProtocolInfoCtx(ctx context.Context) (source, sink string, err error)
}

// Renderer controls one discovered DLNA MediaRenderer.
type Renderer struct {
	udn          string
	friendlyName string
	endpointID   string
	host         string
	capabilities channel.Capabilities
	av           avTransportClient
	rc           renderingControlClient
	cm           connectionManagerClient
	httpClient   *http.Client
	timeout      time.Duration
}

var _ channel.Controller = (*Renderer)(nil)

// NewRenderer probes the renderer's SCPD documents and builds typed clients for
// its supported services.
func NewRenderer(ctx context.Context, device Device, opts RendererOptions) (*Renderer, error) {
	if device.Root == nil {
		return nil, errors.New("renderer device has no parsed description")
	}
	if device.Location == nil {
		return nil, errors.New("renderer device has no location")
	}
	client := opts.HTTPClient
	if client == nil {
		client = defaultHTTPClient()
	} else {
		cloned := *client
		cloned.CheckRedirect = func(_ *http.Request, _ []*http.Request) error {
			return http.ErrUseLastResponse
		}
		client = &cloned
	}
	timeout := opts.Timeout
	if timeout <= 0 {
		timeout = 5 * time.Second
	}

	avService, avURN := findService(device.Root, av1.URN_AVTransport_1, av1.URN_AVTransport_2)
	if avService == nil {
		return nil, errors.New("renderer has no AVTransport service")
	}
	if err := validateServiceURLs(avService); err != nil {
		return nil, fmt.Errorf("AVTransport %w", err)
	}
	avSCPD, err := fetchSCPD(ctx, avService, client, timeout)
	if err != nil {
		return nil, fmt.Errorf("read AVTransport SCPD: %w", err)
	}
	avActions := actionNames(avSCPD)
	for _, required := range []string{"SetAVTransportURI", "Play", "Pause", "Stop", "GetTransportInfo", "GetPositionInfo"} {
		if !avActions[required] {
			return nil, fmt.Errorf("AVTransport SCPD is missing required action %s", required)
		}
	}

	av, err := newAVTransportClient(device.Root, device.Location, avService, avURN, client)
	if err != nil {
		return nil, err
	}
	renderer := &Renderer{
		udn:          firstNonEmpty(device.UDN, strings.TrimSpace(device.Root.Device.UDN)),
		friendlyName: firstNonEmpty(device.FriendlyName, strings.TrimSpace(device.Root.Device.FriendlyName), device.UDN),
		endpointID:   firstNonEmpty(device.EndpointID, EndpointIDForUDN(device.UDN)),
		host:         firstNonEmpty(device.Host, device.Location.Hostname()),
		av:           av,
		httpClient:   client,
		timeout:      timeout,
		capabilities: channel.Capabilities{
			Seek:    avActions["Seek"],
			NextURI: avActions["SetNextAVTransportURI"],
		},
	}

	if rcService, rcURN := findService(device.Root, av1.URN_RenderingControl_1, av1.URN_RenderingControl_2); rcService != nil {
		if err := validateServiceURLs(rcService); err == nil {
			if rcSCPD, err := fetchSCPD(ctx, rcService, client, timeout); err == nil {
				rcActions := actionNames(rcSCPD)
				if rcActions["GetVolume"] && rcActions["SetVolume"] {
					if rc, err := newRenderingControlClient(device.Root, device.Location, rcService, rcURN, client); err == nil {
						renderer.rc = rc
						renderer.capabilities.Volume = true
					}
				}
			}
		}
	}
	if cmService, cmURN := findService(device.Root, av1.URN_ConnectionManager_1, av1.URN_ConnectionManager_2); cmService != nil {
		if err := validateServiceURLs(cmService); err == nil {
			if cm, err := newConnectionManagerClient(device.Root, device.Location, cmService, cmURN, client); err == nil {
				renderer.cm = cm
			}
		}
	}
	return renderer, nil
}

// EndpointID returns the stable UUID derived from the receiver UDN.
func (r *Renderer) EndpointID() string { return r.endpointID }

// Name returns the receiver friendly name.
func (r *Renderer) Name() string { return r.friendlyName }

// Host returns the receiver host used to select the advertised proxy address.
func (r *Renderer) Host() string { return r.host }

// UDN returns the receiver UDN.
func (r *Renderer) UDN() string { return r.udn }

// Capabilities reports the optional actions detected from SCPD.
func (r *Renderer) Capabilities() channel.Capabilities { return r.capabilities }

func (r *Renderer) withTimeout(ctx context.Context) (context.Context, context.CancelFunc) {
	if ctx == nil {
		ctx = context.Background()
	}
	if r.timeout <= 0 {
		return context.WithCancel(ctx)
	}
	return context.WithTimeout(ctx, r.timeout)
}

// Prepare loads the media URI without starting playback.
func (r *Renderer) Prepare(ctx context.Context, uri string) error {
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	return r.av.SetAVTransportURICtx(callCtx, 0, uri, "")
}

// Load sets the media URI and pauses or plays according to play.
func (r *Renderer) Load(ctx context.Context, uri string, play bool) error {
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	if err := r.av.SetAVTransportURICtx(callCtx, 0, uri, ""); err != nil {
		return err
	}
	if play {
		return r.av.PlayCtx(callCtx, 0, "1")
	}
	return r.av.PauseCtx(callCtx, 0)
}

// Play starts or resumes playback.
func (r *Renderer) Play(ctx context.Context) error {
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	return r.av.PlayCtx(callCtx, 0, "1")
}

// Pause pauses playback.
func (r *Renderer) Pause(ctx context.Context) error {
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	return r.av.PauseCtx(callCtx, 0)
}

// Stop stops playback.
func (r *Renderer) Stop(ctx context.Context) error {
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	return r.av.StopCtx(callCtx, 0)
}

// Seek seeks to an absolute position in seconds when the renderer supports it.
func (r *Renderer) Seek(ctx context.Context, seconds float64) error {
	if !r.capabilities.Seek {
		return ErrActionUnsupported
	}
	if math.IsNaN(seconds) || math.IsInf(seconds, 0) || seconds < 0 {
		seconds = 0
	}
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	return r.av.SeekCtx(callCtx, 0, "REL_TIME", formatDLNATime(seconds))
}

// SetVolume sets master volume in the 0..1 range and returns the reported
// volume when the renderer supports RenderingControl volume.
func (r *Renderer) SetVolume(ctx context.Context, volume float64) (float64, error) {
	if !r.capabilities.Volume || r.rc == nil {
		return 0, ErrActionUnsupported
	}
	if math.IsNaN(volume) || math.IsInf(volume, 0) {
		return 0, errors.New("invalid volume")
	}
	if volume < 0 {
		volume = 0
	}
	if volume > 1 {
		volume = 1
	}
	desired := uint16(math.Round(volume * 100))
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	if err := r.rc.SetVolumeCtx(callCtx, 0, "Master", desired); err != nil {
		return 0, err
	}
	actual, err := r.rc.GetVolumeCtx(callCtx, 0, "Master")
	if err != nil {
		return float64(desired) / 100, nil
	}
	return clampVolume(float64(actual) / 100), nil
}

// SetNextURI queues the next media URI when SetNextAVTransportURI is advertised.
func (r *Renderer) SetNextURI(ctx context.Context, uri string) error {
	if !r.capabilities.NextURI {
		return ErrActionUnsupported
	}
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	return r.av.SetNextAVTransportURICtx(callCtx, 0, uri, "")
}

// GetProtocolInfo returns the Sink protocol list from ConnectionManager when
// the renderer exposes the service.
func (r *Renderer) GetProtocolInfo(ctx context.Context) (source, sink string, err error) {
	if r.cm == nil {
		return "", "", ErrActionUnsupported
	}
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	return r.cm.GetProtocolInfoCtx(callCtx)
}

// Observe reads transport state, position, duration and supported volume.
// A transport error status or SOAP error marks the observation as a fault so it
// is never mistaken for natural end of playback.
func (r *Renderer) Observe(ctx context.Context) (channel.Observation, error) {
	callCtx, cancel := r.withTimeout(ctx)
	defer cancel()
	stateRaw, status, _, err := r.av.GetTransportInfoCtx(callCtx, 0)
	if err != nil {
		return channel.Observation{State: "unknown", Fault: true}, err
	}
	observation := channel.Observation{
		State: mapTransportState(stateRaw),
		Fault: status != "" && !strings.EqualFold(strings.TrimSpace(status), "OK"),
	}
	_, durationRaw, _, _, relTime, _, _, _, err := r.av.GetPositionInfoCtx(callCtx, 0)
	if err != nil {
		observation.Fault = true
		return observation, err
	}
	observation.Position = parseDLNATime(relTime)
	observation.Duration = parseDLNATime(durationRaw)
	if r.capabilities.Volume && r.rc != nil {
		if value, err := r.rc.GetVolumeCtx(callCtx, 0, "Master"); err == nil {
			observation.Volume = clampVolume(float64(value) / 100)
			observation.HasVolume = true
		}
	}
	return observation, nil
}

// Close releases idle HTTP connections held by this renderer.
func (r *Renderer) Close() error {
	if r.httpClient != nil {
		r.httpClient.CloseIdleConnections()
	}
	return nil
}

func findService(root *goupnp.RootDevice, urns ...string) (*goupnp.Service, string) {
	if root == nil {
		return nil, ""
	}
	for _, urn := range urns {
		if services := root.Device.FindService(urn); len(services) > 0 {
			return services[0], urn
		}
	}
	return nil, ""
}

func validateServiceURLs(service *goupnp.Service) error {
	if service == nil {
		return errors.New("service is nil")
	}
	if !service.ControlURL.Ok {
		return errors.New("service has no control URL")
	}
	if err := ValidateLANURL(&service.ControlURL.URL); err != nil {
		return fmt.Errorf("control URL rejected: %w", err)
	}
	if !service.SCPDURL.Ok {
		return errors.New("service has no SCPD URL")
	}
	if err := ValidateLANURL(&service.SCPDURL.URL); err != nil {
		return fmt.Errorf("SCPD URL rejected: %w", err)
	}
	return nil
}

func fetchSCPD(ctx context.Context, service *goupnp.Service, client *http.Client, timeout time.Duration) (*scpd.SCPD, error) {
	requestCtx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	request, err := http.NewRequestWithContext(requestCtx, http.MethodGet, service.SCPDURL.URL.String(), nil)
	if err != nil {
		return nil, err
	}
	response, err := client.Do(request)
	if err != nil {
		return nil, err
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("HTTP %s", response.Status)
	}
	document := new(scpd.SCPD)
	decoder := xml.NewDecoder(io.LimitReader(response.Body, 2<<20))
	decoder.DefaultSpace = scpd.SCPDXMLNamespace
	if err := decoder.Decode(document); err != nil {
		return nil, err
	}
	document.Clean()
	return document, nil
}

func actionNames(document *scpd.SCPD) map[string]bool {
	names := make(map[string]bool)
	if document == nil {
		return names
	}
	for _, action := range document.Actions {
		names[strings.TrimSpace(action.Name)] = true
	}
	return names
}

func serviceClient(root *goupnp.RootDevice, location *url.URL, service *goupnp.Service, client *http.Client) goupnp.ServiceClient {
	soapClient := service.NewSOAPClient()
	soapClient.HTTPClient = *client
	return goupnp.ServiceClient{
		SOAPClient: soapClient,
		RootDevice: root,
		Location:   location,
		Service:    service,
	}
}

func newAVTransportClient(root *goupnp.RootDevice, location *url.URL, service *goupnp.Service, urn string, client *http.Client) (avTransportClient, error) {
	generic := serviceClient(root, location, service, client)
	if urn == av1.URN_AVTransport_2 {
		return &av1.AVTransport2{ServiceClient: generic}, nil
	}
	return &av1.AVTransport1{ServiceClient: generic}, nil
}

func newRenderingControlClient(root *goupnp.RootDevice, location *url.URL, service *goupnp.Service, urn string, client *http.Client) (renderingControlClient, error) {
	generic := serviceClient(root, location, service, client)
	if urn == av1.URN_RenderingControl_2 {
		return &av1.RenderingControl2{ServiceClient: generic}, nil
	}
	return &av1.RenderingControl1{ServiceClient: generic}, nil
}

func newConnectionManagerClient(root *goupnp.RootDevice, location *url.URL, service *goupnp.Service, urn string, client *http.Client) (connectionManagerClient, error) {
	generic := serviceClient(root, location, service, client)
	if urn == av1.URN_ConnectionManager_2 {
		return &av1.ConnectionManager2{ServiceClient: generic}, nil
	}
	return &av1.ConnectionManager1{ServiceClient: generic}, nil
}

func mapTransportState(raw string) string {
	switch strings.ToUpper(strings.TrimSpace(raw)) {
	case "PLAYING":
		return "playing"
	case "PAUSED_PLAYBACK", "PAUSED_RECORD":
		return "paused"
	case "STOPPED", "NO_MEDIA_PRESENT":
		return "stopped"
	default:
		return "unknown"
	}
}

func parseDLNATime(value string) float64 {
	text := strings.TrimSpace(value)
	if text == "" || strings.EqualFold(text, "NOT_IMPLEMENTED") {
		return 0
	}
	parts := strings.Split(text, ":")
	if len(parts) != 3 {
		if parsed, err := strconv.ParseFloat(text, 64); err == nil && parsed >= 0 && !math.IsNaN(parsed) && !math.IsInf(parsed, 0) {
			return parsed
		}
		return 0
	}
	hours, errH := strconv.ParseFloat(strings.TrimSpace(parts[0]), 64)
	minutes, errM := strconv.ParseFloat(strings.TrimSpace(parts[1]), 64)
	seconds, errS := strconv.ParseFloat(strings.TrimSpace(parts[2]), 64)
	if errH != nil || errM != nil || errS != nil || hours < 0 || minutes < 0 || seconds < 0 {
		return 0
	}
	return hours*3600 + minutes*60 + seconds
}

func formatDLNATime(seconds float64) string {
	if seconds < 0 || math.IsNaN(seconds) || math.IsInf(seconds, 0) {
		seconds = 0
	}
	total := int64(math.Round(seconds))
	hours := total / 3600
	minutes := (total % 3600) / 60
	secs := total % 60
	return fmt.Sprintf("%02d:%02d:%02d", hours, minutes, secs)
}

func clampVolume(value float64) float64 {
	if math.IsNaN(value) || value < 0 {
		return 0
	}
	if value > 1 {
		return 1
	}
	return value
}

func firstNonEmpty(values ...string) string {
	for _, value := range values {
		if trimmed := strings.TrimSpace(value); trimmed != "" {
			return trimmed
		}
	}
	return ""
}
