package dlna

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/google/uuid"
)

type soapCall struct {
	Action string
	Body   string
}

type dlnaFixture struct {
	t           *testing.T
	mu          sync.Mutex
	seek        bool
	volumeSvc   bool
	volume      bool
	nextURI     bool
	connMgr     bool
	controlURL  string
	scpdURL     string
	transport   string
	status      string
	position    string
	duration    string
	volumeValue uint16
	failActions map[string]bool
	calls       []soapCall
	server      *httptest.Server
}

func newDLNAFixture(t *testing.T, seek, volumeSvc, volume, nextURI, connMgr bool) *dlnaFixture {
	t.Helper()
	fixture := &dlnaFixture{
		t:           t,
		seek:        seek,
		volumeSvc:   volumeSvc,
		volume:      volume,
		nextURI:     nextURI,
		connMgr:     connMgr,
		transport:   "PLAYING",
		status:      "OK",
		position:    "00:00:12.500",
		duration:    "00:01:40",
		volumeValue: 40,
		failActions: make(map[string]bool),
	}
	mux := http.NewServeMux()
	mux.HandleFunc("/desc.xml", fixture.handleDescription)
	mux.HandleFunc("/av/scpd.xml", fixture.handleAVSCPD)
	mux.HandleFunc("/av/control", fixture.handleSOAP)
	mux.HandleFunc("/rc/scpd.xml", fixture.handleRCSCPD)
	mux.HandleFunc("/rc/control", fixture.handleSOAP)
	mux.HandleFunc("/cm/scpd.xml", fixture.handleCMSCPD)
	mux.HandleFunc("/cm/control", fixture.handleSOAP)
	fixture.server = httptest.NewServer(mux)
	t.Cleanup(fixture.server.Close)
	return fixture
}

func (f *dlnaFixture) device() Device {
	f.t.Helper()
	location, err := url.Parse(f.server.URL + "/desc.xml")
	if err != nil {
		f.t.Fatal(err)
	}
	root, err := FetchDescription(context.Background(), location, f.server.Client())
	if err != nil {
		f.t.Fatalf("FetchDescription: %v", err)
	}
	device, err := DeviceFromRoot(root, location)
	if err != nil {
		f.t.Fatalf("DeviceFromRoot: %v", err)
	}
	return device
}

func (f *dlnaFixture) handleDescription(w http.ResponseWriter, r *http.Request) {
	controlURL := f.controlURL
	if controlURL == "" {
		controlURL = "/av/control"
	}
	scpdURL := f.scpdURL
	if scpdURL == "" {
		scpdURL = "/av/scpd.xml"
	}
	var services strings.Builder
	services.WriteString(`<service><serviceType>urn:schemas-upnp-org:service:AVTransport:1</serviceType><serviceId>urn:upnp-org:serviceId:AVTransport</serviceId><SCPDURL>` + scpdURL + `</SCPDURL><controlURL>` + controlURL + `</controlURL><eventSubURL>/av/event</eventSubURL></service>`)
	if f.volumeSvc {
		services.WriteString(`<service><serviceType>urn:schemas-upnp-org:service:RenderingControl:1</serviceType><serviceId>urn:upnp-org:serviceId:RenderingControl</serviceId><SCPDURL>/rc/scpd.xml</SCPDURL><controlURL>/rc/control</controlURL><eventSubURL>/rc/event</eventSubURL></service>`)
	}
	if f.connMgr {
		services.WriteString(`<service><serviceType>urn:schemas-upnp-org:service:ConnectionManager:1</serviceType><serviceId>urn:upnp-org:serviceId:ConnectionManager</serviceId><SCPDURL>/cm/scpd.xml</SCPDURL><controlURL>/cm/control</controlURL><eventSubURL>/cm/event</eventSubURL></service>`)
	}
	body := `<?xml version="1.0"?>
<root xmlns="urn:schemas-upnp-org:device-1-0">
 <specVersion><major>1</major><minor>0</minor></specVersion>
 <device>
  <deviceType>urn:schemas-upnp-org:device:MediaRenderer:1</deviceType>
  <friendlyName>Fixture Renderer</friendlyName>
  <manufacturer>Baander Tests</manufacturer>
  <modelName>Fixture</modelName>
  <UDN>uuid:12345678-1234-4234-8234-123456789abc</UDN>
  <serviceList>` + services.String() + `</serviceList>
 </device>
</root>`
	w.Header().Set("Content-Type", "text/xml; charset=utf-8")
	_, _ = io.WriteString(w, body)
}

func scpdXML(actions []string) string {
	var actionXML strings.Builder
	for _, action := range actions {
		actionXML.WriteString(`<action><name>` + action + `</name></action>`)
	}
	return `<?xml version="1.0"?>
<scpd xmlns="urn:schemas-upnp-org:service-1-0">
 <specVersion><major>1</major><minor>0</minor></specVersion>
 <actionList>` + actionXML.String() + `</actionList>
 <serviceStateTable></serviceStateTable>
</scpd>`
}

func (f *dlnaFixture) handleAVSCPD(w http.ResponseWriter, r *http.Request) {
	actions := []string{"SetAVTransportURI", "Play", "Pause", "Stop", "GetTransportInfo", "GetPositionInfo"}
	if f.seek {
		actions = append(actions, "Seek")
	}
	if f.nextURI {
		actions = append(actions, "SetNextAVTransportURI")
	}
	w.Header().Set("Content-Type", "text/xml")
	_, _ = io.WriteString(w, scpdXML(actions))
}

func (f *dlnaFixture) handleRCSCPD(w http.ResponseWriter, r *http.Request) {
	actions := []string{"GetMute"}
	if f.volume {
		actions = append(actions, "GetVolume", "SetVolume")
	}
	w.Header().Set("Content-Type", "text/xml")
	_, _ = io.WriteString(w, scpdXML(actions))
}

func (f *dlnaFixture) handleCMSCPD(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Content-Type", "text/xml")
	_, _ = io.WriteString(w, scpdXML([]string{"GetProtocolInfo"}))
}

var desiredVolumePattern = regexp.MustCompile(`<DesiredVolume>(\d+)</DesiredVolume>`)
var seekTargetPattern = regexp.MustCompile(`<Target>([^<]+)</Target>`)

func (f *dlnaFixture) handleSOAP(w http.ResponseWriter, r *http.Request) {
	body, _ := io.ReadAll(r.Body)
	action := strings.Trim(r.Header.Get("SOAPACTION"), `"`)
	if index := strings.LastIndex(action, "#"); index >= 0 {
		action = action[index+1:]
	}
	f.mu.Lock()
	f.calls = append(f.calls, soapCall{Action: action, Body: string(body)})
	failed := f.failActions[action]
	if failed {
		f.mu.Unlock()
		w.Header().Set("Content-Type", "text/xml; charset=utf-8")
		w.WriteHeader(http.StatusInternalServerError)
		_, _ = io.WriteString(w, `<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"><s:Body><s:Fault><faultcode>s:Client</faultcode><faultstring>UPnPError</faultstring><detail><UPnPError xmlns="urn:schemas-upnp-org:control-1-0"><errorCode>501</errorCode><errorDescription>Action Failed</errorDescription></UPnPError></detail></s:Fault></s:Body></s:Envelope>`)
		return
	}
	response := ""
	switch action {
	case "SetAVTransportURI":
		response = `<u:SetAVTransportURIResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"/>`
	case "SetNextAVTransportURI":
		response = `<u:SetNextAVTransportURIResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"/>`
	case "Play":
		f.transport = "PLAYING"
		response = `<u:PlayResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"/>`
	case "Pause":
		f.transport = "PAUSED_PLAYBACK"
		response = `<u:PauseResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"/>`
	case "Stop":
		f.transport = "STOPPED"
		response = `<u:StopResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"/>`
	case "Seek":
		if match := seekTargetPattern.FindStringSubmatch(string(body)); len(match) == 2 {
			f.position = match[1]
		}
		response = `<u:SeekResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"/>`
	case "GetTransportInfo":
		response = fmt.Sprintf(`<u:GetTransportInfoResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"><CurrentTransportState>%s</CurrentTransportState><CurrentTransportStatus>%s</CurrentTransportStatus><CurrentSpeed>1</CurrentSpeed></u:GetTransportInfoResponse>`, f.transport, f.status)
	case "GetPositionInfo":
		response = fmt.Sprintf(`<u:GetPositionInfoResponse xmlns:u="urn:schemas-upnp-org:service:AVTransport:1"><Track>1</Track><TrackDuration>%s</TrackDuration><TrackMetaData></TrackMetaData><TrackURI>http://receiver/media</TrackURI><RelTime>%s</RelTime><AbsTime>NOT_IMPLEMENTED</AbsTime><RelCount>1</RelCount><AbsCount>1</AbsCount></u:GetPositionInfoResponse>`, f.duration, f.position)
	case "GetVolume":
		response = fmt.Sprintf(`<u:GetVolumeResponse xmlns:u="urn:schemas-upnp-org:service:RenderingControl:1"><CurrentVolume>%d</CurrentVolume></u:GetVolumeResponse>`, f.volumeValue)
	case "SetVolume":
		if match := desiredVolumePattern.FindStringSubmatch(string(body)); len(match) == 2 {
			var value uint16
			_, _ = fmt.Sscanf(match[1], "%d", &value)
			f.volumeValue = value
		}
		response = `<u:SetVolumeResponse xmlns:u="urn:schemas-upnp-org:service:RenderingControl:1"/>`
	case "GetProtocolInfo":
		response = `<u:GetProtocolInfoResponse xmlns:u="urn:schemas-upnp-org:service:ConnectionManager:1"><Source></Source><Sink>audio/mpeg,video/mp4</Sink></u:GetProtocolInfoResponse>`
	default:
		f.mu.Unlock()
		http.Error(w, "unknown action", http.StatusBadRequest)
		return
	}
	f.mu.Unlock()
	w.Header().Set("Content-Type", "text/xml; charset=utf-8")
	_, _ = io.WriteString(w, `<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"><s:Body>`+response+`</s:Body></s:Envelope>`)
}

func (f *dlnaFixture) callsSnapshot() []soapCall {
	f.mu.Lock()
	defer f.mu.Unlock()
	return append([]soapCall(nil), f.calls...)
}

func (f *dlnaFixture) callActions() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	actions := make([]string, 0, len(f.calls))
	for _, call := range f.calls {
		actions = append(actions, call.Action)
	}
	return actions
}

func (f *dlnaFixture) setState(transport, status, position, duration string, volume uint16) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.transport = transport
	f.status = status
	f.position = position
	f.duration = duration
	f.volumeValue = volume
}

func (f *dlnaFixture) fail(action string, fail bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.failActions[action] = fail
}

func TestEndpointIDForUDNIsStableUUIDv5(t *testing.T) {
	udn := "uuid:12345678-1234-4234-8234-123456789abc"
	first := EndpointIDForUDN(udn)
	second := EndpointIDForUDN("URN:UUID:12345678-1234-4234-8234-123456789ABC")
	if first != second {
		t.Fatalf("endpoint ids differ: %q vs %q", first, second)
	}
	parsed, err := uuid.Parse(first)
	if err != nil {
		t.Fatalf("parse endpoint id: %v", err)
	}
	if parsed.Version() != 5 {
		t.Fatalf("UUID version = %d, want 5", parsed.Version())
	}
	if first == EndpointIDForUDN("uuid:00000000-0000-0000-0000-000000000000") {
		t.Fatal("distinct UDNs produced the same endpoint id")
	}
}

func TestValidateLANURLAndNoRedirect(t *testing.T) {
	for _, raw := range []string{"http://127.0.0.1:1234/desc", "http://192.168.1.4/desc", "http://10.0.0.2/desc", "http://[fc00::1]/desc", "http://localhost/desc"} {
		parsed, _ := url.Parse(raw)
		if err := ValidateLANURL(parsed); err != nil {
			t.Errorf("ValidateLANURL(%q) = %v, want nil", raw, err)
		}
	}
	for _, raw := range []string{"http://8.8.8.8/desc", "http://example.com/desc", "ftp://192.168.1.4/desc"} {
		parsed, _ := url.Parse(raw)
		if err := ValidateLANURL(parsed); err == nil {
			t.Errorf("ValidateLANURL(%q) succeeded, want error", raw)
		}
	}

	targetHits := 0
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		targetHits++
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()
	redirector := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, target.URL+"/desc.xml", http.StatusFound)
	}))
	defer redirector.Close()
	location, _ := url.Parse(redirector.URL + "/desc.xml")
	if _, err := FetchDescription(context.Background(), location, redirector.Client()); err == nil {
		t.Fatal("FetchDescription followed a redirect")
	}
	if targetHits != 0 {
		t.Fatalf("redirect target hit %d times", targetHits)
	}
}

func TestFetchDescriptionRejectsPublicLocationWithoutFetching(t *testing.T) {
	location, _ := url.Parse("http://8.8.8.8/desc.xml")
	if _, err := FetchDescription(context.Background(), location, nil); err == nil {
		t.Fatal("expected public location rejection")
	}
}

func TestRendererFullCapabilitiesAndControl(t *testing.T) {
	fixture := newDLNAFixture(t, true, true, true, true, true)
	device := fixture.device()
	if device.FriendlyName != "Fixture Renderer" || device.UDN != "uuid:12345678-1234-4234-8234-123456789abc" {
		t.Fatalf("device = %+v", device)
	}
	if device.EndpointID != EndpointIDForUDN(device.UDN) {
		t.Fatalf("endpoint id = %q", device.EndpointID)
	}
	renderer, err := NewRenderer(context.Background(), device, RendererOptions{HTTPClient: fixture.server.Client()})
	if err != nil {
		t.Fatalf("NewRenderer: %v", err)
	}
	defer renderer.Close()
	caps := renderer.Capabilities()
	if !caps.Seek || !caps.Volume || !caps.NextURI {
		t.Fatalf("capabilities = %+v, want all true", caps)
	}
	if renderer.EndpointID() != device.EndpointID || renderer.Name() != "Fixture Renderer" || renderer.Host() != "127.0.0.1" {
		t.Fatalf("renderer metadata = %q %q %q", renderer.EndpointID(), renderer.Name(), renderer.Host())
	}
	ctx := context.Background()
	if err := renderer.Prepare(ctx, "http://proxy/api/receiver/track?token=t1"); err != nil {
		t.Fatalf("Prepare: %v", err)
	}
	if err := renderer.Load(ctx, "http://proxy/api/receiver/track?token=t2", true); err != nil {
		t.Fatalf("Load play: %v", err)
	}
	if err := renderer.Load(ctx, "http://proxy/api/receiver/track?token=t3", false); err != nil {
		t.Fatalf("Load pause: %v", err)
	}
	if err := renderer.Play(ctx); err != nil {
		t.Fatalf("Play: %v", err)
	}
	if err := renderer.Pause(ctx); err != nil {
		t.Fatalf("Pause: %v", err)
	}
	if err := renderer.Stop(ctx); err != nil {
		t.Fatalf("Stop: %v", err)
	}
	if err := renderer.Seek(ctx, 65); err != nil {
		t.Fatalf("Seek: %v", err)
	}
	volume, err := renderer.SetVolume(ctx, 0.35)
	if err != nil {
		t.Fatalf("SetVolume: %v", err)
	}
	if volume != 0.35 {
		t.Fatalf("volume = %v, want 0.35", volume)
	}
	if err := renderer.SetNextURI(ctx, "http://proxy/api/receiver/track?token=next"); err != nil {
		t.Fatalf("SetNextURI: %v", err)
	}
	source, sink, err := renderer.GetProtocolInfo(ctx)
	if err != nil {
		t.Fatalf("GetProtocolInfo: %v", err)
	}
	if source != "" || !strings.Contains(sink, "audio/mpeg") {
		t.Fatalf("protocol info = %q %q", source, sink)
	}

	fixture.setState("PLAYING", "OK", "00:00:25.500", "00:02:00", 55)
	observation, err := renderer.Observe(ctx)
	if err != nil {
		t.Fatalf("Observe: %v", err)
	}
	if observation.State != "playing" || observation.Position != 25.5 || observation.Duration != 120 ||
		!observation.HasVolume || observation.Volume != 0.55 || observation.Fault {
		t.Fatalf("observation = %+v", observation)
	}

	fixture.setState("STOPPED", "ERROR_OCCURRED", "00:01:59", "00:02:00", 55)
	observation, err = renderer.Observe(ctx)
	if err != nil {
		t.Fatalf("Observe error status: %v", err)
	}
	if observation.State != "stopped" || !observation.Fault {
		t.Fatalf("error status observation = %+v, want stopped with Fault", observation)
	}

	fixture.setState("PAUSED_PLAYBACK", "OK", "00:00:05", "00:02:00", 55)
	observation, err = renderer.Observe(ctx)
	if err != nil || observation.State != "paused" {
		t.Fatalf("paused observation = %+v, %v", observation, err)
	}

	fixture.fail("GetTransportInfo", true)
	observation, err = renderer.Observe(ctx)
	if err == nil {
		t.Fatal("expected SOAP fault from GetTransportInfo")
	}
	if !observation.Fault || observation.State != "unknown" {
		t.Fatalf("fault observation = %+v", observation)
	}
	fixture.fail("GetTransportInfo", false)

	actions := fixture.callActions()
	count := func(name string) int {
		n := 0
		for _, action := range actions {
			if action == name {
				n++
			}
		}
		return n
	}
	if count("SetAVTransportURI") != 3 || count("Play") < 2 || count("Pause") < 2 || count("Stop") != 1 ||
		count("Seek") != 1 || count("SetVolume") != 1 || count("GetVolume") < 2 ||
		count("SetNextAVTransportURI") != 1 || count("GetProtocolInfo") != 1 {
		t.Fatalf("unexpected SOAP actions: %v", actions)
	}
	for _, call := range fixture.callsSnapshot() {
		if call.Action == "Seek" && (!strings.Contains(call.Body, "<Unit>REL_TIME</Unit>") || !strings.Contains(call.Body, "<Target>00:01:05</Target>")) {
			t.Fatalf("Seek body = %s", call.Body)
		}
		if call.Action == "SetVolume" && !strings.Contains(call.Body, "<DesiredVolume>35</DesiredVolume>") {
			t.Fatalf("SetVolume body = %s", call.Body)
		}
	}
}

func TestRendererOptionalCapabilities(t *testing.T) {
	t.Run("without optional services or actions", func(t *testing.T) {
		fixture := newDLNAFixture(t, false, false, false, false, false)
		renderer, err := NewRenderer(context.Background(), fixture.device(), RendererOptions{HTTPClient: fixture.server.Client()})
		if err != nil {
			t.Fatalf("NewRenderer: %v", err)
		}
		defer renderer.Close()
		caps := renderer.Capabilities()
		if caps.Seek || caps.Volume || caps.NextURI {
			t.Fatalf("capabilities = %+v, want all false", caps)
		}
		if err := renderer.Seek(context.Background(), 10); !errors.Is(err, ErrActionUnsupported) {
			t.Fatalf("Seek error = %v, want ErrActionUnsupported", err)
		}
		if _, err := renderer.SetVolume(context.Background(), 0.5); !errors.Is(err, ErrActionUnsupported) {
			t.Fatalf("SetVolume error = %v, want ErrActionUnsupported", err)
		}
		if err := renderer.SetNextURI(context.Background(), "http://proxy/next"); !errors.Is(err, ErrActionUnsupported) {
			t.Fatalf("SetNextURI error = %v, want ErrActionUnsupported", err)
		}
		if _, _, err := renderer.GetProtocolInfo(context.Background()); !errors.Is(err, ErrActionUnsupported) {
			t.Fatalf("GetProtocolInfo error = %v, want ErrActionUnsupported", err)
		}
		observation, err := renderer.Observe(context.Background())
		if err != nil {
			t.Fatalf("Observe: %v", err)
		}
		if observation.HasVolume {
			t.Fatalf("observation unexpectedly has volume: %+v", observation)
		}
		for _, action := range fixture.callActions() {
			if action == "Seek" || action == "SetVolume" || action == "GetVolume" || action == "SetNextAVTransportURI" {
				t.Fatalf("unsupported action was sent: %v", fixture.callActions())
			}
		}
	})

	t.Run("volume service without volume actions", func(t *testing.T) {
		fixture := newDLNAFixture(t, false, true, false, false, false)
		renderer, err := NewRenderer(context.Background(), fixture.device(), RendererOptions{HTTPClient: fixture.server.Client()})
		if err != nil {
			t.Fatalf("NewRenderer: %v", err)
		}
		defer renderer.Close()
		if renderer.Capabilities().Volume {
			t.Fatal("volume advertised without GetVolume/SetVolume actions")
		}
		if _, err := renderer.SetVolume(context.Background(), 0.5); !errors.Is(err, ErrActionUnsupported) {
			t.Fatalf("SetVolume error = %v", err)
		}
	})

	t.Run("next-uri only", func(t *testing.T) {
		fixture := newDLNAFixture(t, false, false, false, true, false)
		renderer, err := NewRenderer(context.Background(), fixture.device(), RendererOptions{HTTPClient: fixture.server.Client()})
		if err != nil {
			t.Fatalf("NewRenderer: %v", err)
		}
		defer renderer.Close()
		caps := renderer.Capabilities()
		if !caps.NextURI || caps.Seek || caps.Volume {
			t.Fatalf("capabilities = %+v", caps)
		}
		if err := renderer.SetNextURI(context.Background(), "http://proxy/next"); err != nil {
			t.Fatalf("SetNextURI: %v", err)
		}
	})
}

func TestRendererRejectsServiceURLOutsideLAN(t *testing.T) {
	fixture := newDLNAFixture(t, true, false, false, false, false)
	fixture.controlURL = "http://8.8.8.8/av/control"
	location, _ := url.Parse(fixture.server.URL + "/desc.xml")
	root, err := FetchDescription(context.Background(), location, fixture.server.Client())
	if err != nil {
		t.Fatal(err)
	}
	device, err := DeviceFromRoot(root, location)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := NewRenderer(context.Background(), device, RendererOptions{HTTPClient: fixture.server.Client()}); err == nil {
		t.Fatal("expected service URL outside LAN to be rejected")
	}
}

func TestSSDPDiscoverFindsLANRenderer(t *testing.T) {
	fixture := newDLNAFixture(t, true, true, true, false, false)
	responder, err := net.ListenUDP("udp4", &net.UDPAddr{IP: net.ParseIP("127.0.0.1"), Port: 0})
	if err != nil {
		t.Fatal(err)
	}
	defer responder.Close()
	go func() {
		buffer := make([]byte, 2048)
		for {
			_ = responder.SetReadDeadline(time.Now().Add(2 * time.Second))
			_, addr, err := responder.ReadFromUDP(buffer)
			if err != nil {
				return
			}
			response := "HTTP/1.1 200 OK\r\nLOCATION: " + fixture.server.URL + "/desc.xml\r\nST: " + MediaRendererDeviceType + "\r\nUSN: uuid:12345678-1234-4234-8234-123456789abc::urn:schemas-upnp-org:device:MediaRenderer:1\r\n\r\n"
			_, _ = responder.WriteToUDP([]byte(response), addr)
		}
	}()
	discoverer := &SSDPDiscoverer{SSDPAddr: responder.LocalAddr().String(), Timeout: 800 * time.Millisecond}
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	devices, err := discoverer.Discover(ctx)
	if err != nil {
		t.Fatalf("Discover: %v", err)
	}
	if len(devices) != 1 {
		t.Fatalf("devices = %+v, want 1", devices)
	}
	if devices[0].EndpointID != EndpointIDForUDN("uuid:12345678-1234-4234-8234-123456789abc") || devices[0].FriendlyName != "Fixture Renderer" {
		t.Fatalf("discovered device = %+v", devices[0])
	}
}

func TestParseDLNATime(t *testing.T) {
	cases := map[string]float64{
		"00:01:05":        65,
		"01:02:03.5":      3723.5,
		"NOT_IMPLEMENTED": 0,
		"":                0,
		"-1:00:00":        0,
		"12":              12,
	}
	for input, want := range cases {
		if got := parseDLNATime(input); got != want {
			t.Errorf("parseDLNATime(%q) = %v, want %v", input, got, want)
		}
	}
	if got := formatDLNATime(3723.6); got != "01:02:04" {
		t.Errorf("formatDLNATime = %q", got)
	}
}
