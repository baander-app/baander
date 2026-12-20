package media

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"path"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"baander.app/cast-companion/internal/api"
)

// ProxyConfig configures the scoped LAN receiver media proxy.
type ProxyConfig struct {
	// Upstream is the Bånder server base, including any path prefix.
	Upstream *url.URL
	// Registry is the in-memory allowlist of grant tokens issued by this companion.
	Registry *GrantRegistry
	// ListenAddr defaults to 0.0.0.0:8099 when empty.
	ListenAddr string
	// HTTPClient is optional; redirects are never followed regardless.
	HTTPClient *http.Client
	// ProxyBaseOverride fixes the advertised proxy base, mainly for tests.
	ProxyBaseOverride string
	// AdvertiseIP optionally selects the advertised LAN IP for a receiver host.
	AdvertiseIP func(receiverHost string) string
}

// Proxy is the scoped LAN media proxy. It forwards only GET/HEAD requests for
// /api/receiver/ paths carrying a currently known grant token.
type Proxy struct {
	cfg        ProxyConfig
	client     *http.Client
	listenHost string
	port       int

	mu       sync.Mutex
	listener net.Listener
	server   *http.Server
	serving  chan error
}

var manifestReceiverPattern = regexp.MustCompile(`(?i)(?:(?:https?:)?//[^\s"'<>]*?)?(/api/receiver/[^\s"'<>]*)`)

var forwardedResponseHeaders = []string{
	"Content-Type",
	"Content-Length",
	"Content-Range",
	"Accept-Ranges",
	"ETag",
	"Last-Modified",
}

// NewProxy constructs a proxy without binding its listener.
func NewProxy(cfg ProxyConfig) (*Proxy, error) {
	if cfg.Upstream == nil {
		return nil, errors.New("proxy upstream server base is required")
	}
	if cfg.Registry == nil {
		return nil, errors.New("proxy grant registry is required")
	}
	listenAddr := strings.TrimSpace(cfg.ListenAddr)
	if listenAddr == "" {
		listenAddr = "0.0.0.0:8099"
	}
	host, portText, err := net.SplitHostPort(listenAddr)
	if err != nil {
		return nil, fmt.Errorf("invalid listen address: %w", err)
	}
	port, err := strconv.Atoi(portText)
	if err != nil || port < 0 || port > 65535 {
		return nil, errors.New("invalid listen port")
	}
	client := cfg.HTTPClient
	if client == nil {
		client = defaultUpstreamClient()
	} else {
		// Copy the value so the caller's client is not mutated and ensure
		// redirects are never followed.
		cloned := *client
		cloned.CheckRedirect = noRedirect
		client = &cloned
	}
	return &Proxy{
		cfg:        cfg,
		client:     client,
		listenHost: host,
		port:       port,
	}, nil
}

func noRedirect(_ *http.Request, _ []*http.Request) error {
	return http.ErrUseLastResponse
}

func defaultUpstreamClient() *http.Client {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.DisableCompression = true
	transport.ResponseHeaderTimeout = 15 * time.Second
	transport.DialContext = (&net.Dialer{Timeout: 10 * time.Second, KeepAlive: 30 * time.Second}).DialContext
	return &http.Client{Transport: transport, CheckRedirect: noRedirect}
}

// Start binds the listen address and starts serving in a background goroutine.
func (p *Proxy) Start() error {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.listener != nil {
		return errors.New("proxy is already started")
	}
	listener, err := net.Listen("tcp", p.listenAddress())
	if err != nil {
		return fmt.Errorf("listen for proxy: %w", err)
	}
	if tcpAddr, ok := listener.Addr().(*net.TCPAddr); ok {
		p.port = tcpAddr.Port
	}
	p.listener = listener
	server := &http.Server{
		Handler:           p,
		ReadHeaderTimeout: 10 * time.Second,
	}
	p.server = server
	serving := make(chan error, 1)
	p.serving = serving
	go func() {
		err := server.Serve(listener)
		if errors.Is(err, http.ErrServerClosed) {
			err = nil
		}
		serving <- err
		close(serving)
	}()
	return nil
}

func (p *Proxy) listenAddress() string {
	return net.JoinHostPort(p.listenHost, strconv.Itoa(p.port))
}

// Addr returns the bound listener address, or an empty string before Start.
func (p *Proxy) Addr() string {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.listener == nil {
		return ""
	}
	return p.listener.Addr().String()
}

// Close gracefully stops the proxy HTTP server.
func (p *Proxy) Close(ctx context.Context) error {
	p.mu.Lock()
	server := p.server
	listener := p.listener
	serving := p.serving
	p.server = nil
	p.listener = nil
	p.serving = nil
	p.mu.Unlock()

	if server == nil {
		if listener != nil {
			return listener.Close()
		}
		return nil
	}
	err := server.Shutdown(ctx)
	if err != nil {
		_ = server.Close()
	}
	if serving != nil {
		serveErr := <-serving
		if err == nil {
			err = serveErr
		}
	}
	if err != nil && !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}

// BaseFor returns the proxy origin a renderer at receiverHost should use.
func (p *Proxy) BaseFor(receiverHost string) string {
	if override := strings.TrimSpace(p.cfg.ProxyBaseOverride); override != "" {
		return strings.TrimRight(override, "/")
	}
	p.mu.Lock()
	host := p.listenHost
	port := p.port
	p.mu.Unlock()

	advertised := host
	if advertised == "" || isUnspecifiedHost(advertised) {
		if p.cfg.AdvertiseIP != nil {
			advertised = p.cfg.AdvertiseIP(receiverHost)
		} else {
			advertised = DetermineAdvertisedIP(receiverHost)
		}
	}
	return "http://" + net.JoinHostPort(advertised, strconv.Itoa(port))
}

func isUnspecifiedHost(host string) bool {
	if host == "" {
		return true
	}
	trimmed := strings.Trim(host, "[]")
	if ip := net.ParseIP(trimmed); ip != nil {
		return ip.IsUnspecified()
	}
	return false
}

// DetermineAdvertisedIP picks the local LAN address used to reach a receiver.
// It first asks the routing table by UDP-dialing the receiver host (no packets
// are sent), then falls back to the first non-loopback interface address.
func DetermineAdvertisedIP(receiverHost string) string {
	if strings.TrimSpace(receiverHost) != "" {
		conn, err := net.DialTimeout("udp4", net.JoinHostPort(strings.Trim(receiverHost, "[]"), "9"), 300*time.Millisecond)
		if err == nil {
			if local, ok := conn.LocalAddr().(*net.UDPAddr); ok && local.IP != nil && !local.IP.IsUnspecified() {
				_ = conn.Close()
				return local.IP.String()
			}
			_ = conn.Close()
		}
	}
	interfaces, err := net.Interfaces()
	if err == nil {
		var ipv6 string
		for _, iface := range interfaces {
			if iface.Flags&net.FlagUp == 0 || iface.Flags&net.FlagLoopback != 0 {
				continue
			}
			addrs, err := iface.Addrs()
			if err != nil {
				continue
			}
			for _, addr := range addrs {
				var ip net.IP
				switch value := addr.(type) {
				case *net.IPNet:
					ip = value.IP
				case *net.IPAddr:
					ip = value.IP
				}
				if ip == nil || ip.IsLoopback() || ip.IsUnspecified() || ip.IsLinkLocalUnicast() {
					continue
				}
				if v4 := ip.To4(); v4 != nil {
					return v4.String()
				}
				if ipv6 == "" {
					ipv6 = ip.String()
				}
			}
		}
		if ipv6 != "" {
			return ipv6
		}
	}
	return "127.0.0.1"
}

func (p *Proxy) publicBase(r *http.Request) string {
	if override := strings.TrimSpace(p.cfg.ProxyBaseOverride); override != "" {
		return strings.TrimRight(override, "/")
	}
	if r != nil && strings.TrimSpace(r.Host) != "" {
		return "http://" + r.Host
	}
	return p.BaseFor("")
}

// RewriteManifest rewrites /api/receiver/ URLs in an HLS manifest to the local
// proxy base, preserving query strings (including grant tokens).
func RewriteManifest(body []byte, proxyBase string) []byte {
	base := strings.TrimRight(proxyBase, "/")
	return manifestReceiverPattern.ReplaceAllFunc(body, func(match []byte) []byte {
		sub := manifestReceiverPattern.FindSubmatch(match)
		if len(sub) < 2 {
			return match
		}
		suffix := strings.TrimPrefix(string(sub[1]), "/")
		replaced := base + "/" + suffix
		return []byte(replaced)
	})
}

// ServeHTTP handles scoped proxy requests.
func (p *Proxy) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		w.Header().Set("Allow", "GET, HEAD")
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	if r.URL == nil || r.URL.IsAbs() || r.URL.Scheme != "" || r.URL.Host != "" {
		http.Error(w, "not found", http.StatusNotFound)
		return
	}
	requestPath := r.URL.Path
	if strings.Contains(requestPath, "\\") || !strings.HasPrefix(requestPath, "/api/receiver/") {
		http.Error(w, "not found", http.StatusNotFound)
		return
	}
	if cleaned := path.Clean(requestPath); cleaned != requestPath || !strings.HasPrefix(cleaned, "/api/receiver/") {
		http.Error(w, "not found", http.StatusNotFound)
		return
	}
	query, err := url.ParseQuery(r.URL.RawQuery)
	if err != nil {
		http.Error(w, "forbidden", http.StatusForbidden)
		return
	}
	tokens := query["token"]
	if len(tokens) != 1 || tokens[0] == "" || !p.cfg.Registry.IsKnown(tokens[0]) {
		http.Error(w, "forbidden", http.StatusForbidden)
		return
	}

	upstream, err := api.JoinUpstream(p.cfg.Upstream, r.URL.EscapedPath()+"?"+r.URL.RawQuery)
	if err != nil {
		http.Error(w, "not found", http.StatusNotFound)
		return
	}
	// The escaped path is used to build the upstream URL; query comes from
	// RawQuery above. JoinUpstream parses the relative reference, so reset the
	// raw query explicitly to preserve the exact incoming encoding.
	upstream.RawQuery = r.URL.RawQuery

	request, err := http.NewRequestWithContext(r.Context(), r.Method, upstream.String(), nil)
	if err != nil {
		http.Error(w, "bad gateway", http.StatusBadGateway)
		return
	}
	if value := r.Header.Get("Range"); value != "" {
		request.Header.Set("Range", value)
	}
	if value := r.Header.Get("If-Range"); value != "" {
		request.Header.Set("If-Range", value)
	}

	response, err := p.client.Do(request)
	if err != nil {
		http.Error(w, "bad gateway", http.StatusBadGateway)
		return
	}
	defer response.Body.Close()

	contentType := response.Header.Get("Content-Type")
	isManifest := strings.Contains(strings.ToLower(contentType), "mpegurl")
	if isManifest && r.Method == http.MethodGet && response.StatusCode == http.StatusOK {
		body, err := io.ReadAll(io.LimitReader(response.Body, (64<<20)+1))
		if err != nil || len(body) > 64<<20 {
			http.Error(w, "bad gateway", http.StatusBadGateway)
			return
		}
		rewritten := RewriteManifest(body, p.publicBase(r))
		w.Header().Set("Content-Type", contentType)
		w.Header().Set("Content-Length", strconv.Itoa(len(rewritten)))
		if value := response.Header.Get("Accept-Ranges"); value != "" {
			w.Header().Set("Accept-Ranges", value)
		}
		w.WriteHeader(response.StatusCode)
		_, _ = w.Write(rewritten)
		return
	}

	for _, name := range forwardedResponseHeaders {
		if values := response.Header.Values(name); len(values) > 0 {
			w.Header().Del(name)
			for _, value := range values {
				w.Header().Add(name, value)
			}
		}
	}
	w.WriteHeader(response.StatusCode)
	if r.Method == http.MethodHead {
		return
	}
	_, _ = io.Copy(w, response.Body)
}
