package media

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"baander.app/cast-companion/internal/api"
)

func proxyTestBase(t *testing.T, serverURL, prefix string) *url.URL {
	t.Helper()
	base, err := api.ParseBase(serverURL + prefix)
	if err != nil {
		t.Fatal(err)
	}
	return base
}

func TestProxyForwardingRangeHeadAndRejections(t *testing.T) {
	var mu sync.Mutex
	var upstreamHits int
	var lastRange, lastIfRange, lastMethod string
	manifest := strings.Join([]string{
		"#EXTM3U",
		"#EXT-X-STREAM-INF:BANDWIDTH=1280000",
		"/api/receiver/transcode/vid/media.m3u8?token=known-token&variant=low",
		"https://server.example/prefix/api/receiver/transcode/vid/sub.m3u8?token=known-token",
		"http://server.example/api/receiver/segment.ts?token=known-token",
		"URI=\"/api/receiver/transcode/vid/subtitles/en/playlist.m3u8?token=known-token\"",
	}, "\n")

	redirectTargetHits := atomic.Int64{}
	redirectTarget := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		redirectTargetHits.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer redirectTarget.Close()

	upstream := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		upstreamHits++
		lastRange = r.Header.Get("Range")
		lastIfRange = r.Header.Get("If-Range")
		lastMethod = r.Method
		mu.Unlock()
		switch r.URL.Path {
		case "/prefix/api/receiver/track":
			w.Header().Set("Content-Type", "audio/mpeg")
			w.Header().Set("Accept-Ranges", "bytes")
			w.Header().Set("ETag", `"etag-1"`)
			w.Header().Set("Last-Modified", "Mon, 02 Jan 2006 15:04:05 GMT")
			if r.Header.Get("Range") == "bytes=2-5" {
				w.Header().Set("Content-Range", "bytes 2-5/10")
				w.Header().Set("Content-Length", "4")
				w.WriteHeader(http.StatusPartialContent)
				if r.Method != http.MethodHead {
					_, _ = w.Write([]byte("2345"))
				}
				return
			}
			w.Header().Set("Content-Length", "10")
			w.WriteHeader(http.StatusOK)
			if r.Method != http.MethodHead {
				_, _ = w.Write([]byte("0123456789"))
			}
		case "/prefix/api/receiver/transcode/vid/master.m3u8":
			w.Header().Set("Content-Type", "application/vnd.apple.mpegurl")
			w.WriteHeader(http.StatusOK)
			if r.Method != http.MethodHead {
				_, _ = w.Write([]byte(manifest))
			}
		case "/prefix/api/receiver/redirect":
			http.Redirect(w, r, redirectTarget.URL+"/api/receiver/track?token=known-token", http.StatusFound)
		default:
			http.NotFound(w, r)
		}
	}))
	defer upstream.Close()

	registry := NewGrantRegistry()
	registry.Register(Grant{ID: "grant-1", Token: "known-token", URL: "/api/receiver/track?token=known-token"})
	proxy, err := NewProxy(ProxyConfig{
		Upstream:   proxyTestBase(t, upstream.URL, "/prefix"),
		Registry:   registry,
		ListenAddr: "127.0.0.1:0",
	})
	if err != nil {
		t.Fatal(err)
	}
	if err := proxy.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = proxy.Close(ctx)
	})
	base := proxy.BaseFor("127.0.0.1")
	if !strings.HasPrefix(base, "http://127.0.0.1:") {
		t.Fatalf("proxy base = %q", base)
	}
	httpClient := &http.Client{Timeout: 3 * time.Second}

	rangeRequest, _ := http.NewRequest(http.MethodGet, base+"/api/receiver/track?token=known-token", nil)
	rangeRequest.Header.Set("Range", "bytes=2-5")
	rangeRequest.Header.Set("If-Range", `"etag-1"`)
	rangeResponse, err := httpClient.Do(rangeRequest)
	if err != nil {
		t.Fatalf("range request: %v", err)
	}
	rangeBody, _ := io.ReadAll(rangeResponse.Body)
	rangeResponse.Body.Close()
	if rangeResponse.StatusCode != http.StatusPartialContent || string(rangeBody) != "2345" {
		t.Fatalf("range response = %d %q", rangeResponse.StatusCode, rangeBody)
	}
	if got := rangeResponse.Header.Get("Content-Type"); got != "audio/mpeg" {
		t.Fatalf("Content-Type = %q", got)
	}
	if got := rangeResponse.Header.Get("Content-Range"); got != "bytes 2-5/10" {
		t.Fatalf("Content-Range = %q", got)
	}
	if got := rangeResponse.Header.Get("Accept-Ranges"); got != "bytes" {
		t.Fatalf("Accept-Ranges = %q", got)
	}
	if got := rangeResponse.Header.Get("ETag"); got != `"etag-1"` {
		t.Fatalf("ETag = %q", got)
	}
	if got := rangeResponse.Header.Get("Last-Modified"); got != "Mon, 02 Jan 2006 15:04:05 GMT" {
		t.Fatalf("Last-Modified = %q", got)
	}
	if got := rangeResponse.Header.Get("Content-Length"); got != "4" {
		t.Fatalf("Content-Length = %q", got)
	}
	mu.Lock()
	if lastRange != "bytes=2-5" || lastIfRange != `"etag-1"` {
		t.Fatalf("upstream headers Range=%q If-Range=%q", lastRange, lastIfRange)
	}
	mu.Unlock()

	headRequest, _ := http.NewRequest(http.MethodHead, base+"/api/receiver/track?token=known-token", nil)
	headResponse, err := httpClient.Do(headRequest)
	if err != nil {
		t.Fatalf("head request: %v", err)
	}
	headBody, _ := io.ReadAll(headResponse.Body)
	headResponse.Body.Close()
	if headResponse.StatusCode != http.StatusOK || len(headBody) != 0 {
		t.Fatalf("head response = %d body %q", headResponse.StatusCode, headBody)
	}
	if got := headResponse.Header.Get("Content-Length"); got != "10" {
		t.Fatalf("head Content-Length = %q", got)
	}
	mu.Lock()
	if lastMethod != http.MethodHead {
		t.Fatalf("upstream method = %q", lastMethod)
	}
	hitsBeforeBadRequests := upstreamHits
	mu.Unlock()

	for _, path := range []string{
		"/api/other?token=known-token",
		"/api/receiverx/track?token=known-token",
		"/api/receiver/../admin?token=known-token",
		"/other",
	} {
		recorder := httptest.NewRecorder()
		request := httptest.NewRequest(http.MethodGet, path, nil)
		proxy.ServeHTTP(recorder, request)
		if recorder.Code != http.StatusNotFound && recorder.Code != http.StatusForbidden {
			t.Fatalf("path %q status = %d, want 404/403", path, recorder.Code)
		}
	}
	recorder := httptest.NewRecorder()
	request := httptest.NewRequest(http.MethodGet, "/api/receiver/track?token=unknown", nil)
	proxy.ServeHTTP(recorder, request)
	if recorder.Code != http.StatusForbidden {
		t.Fatalf("unknown token status = %d, want 403", recorder.Code)
	}
	recorder = httptest.NewRecorder()
	request = httptest.NewRequest(http.MethodGet, "/api/receiver/track", nil)
	proxy.ServeHTTP(recorder, request)
	if recorder.Code != http.StatusForbidden {
		t.Fatalf("missing token status = %d, want 403", recorder.Code)
	}
	recorder = httptest.NewRecorder()
	request = httptest.NewRequest(http.MethodGet, "/api/receiver/track?token=known-token&token=known-token", nil)
	proxy.ServeHTTP(recorder, request)
	if recorder.Code != http.StatusForbidden {
		t.Fatalf("duplicate token status = %d, want 403", recorder.Code)
	}
	recorder = httptest.NewRecorder()
	request = httptest.NewRequest(http.MethodPost, "/api/receiver/track?token=known-token", nil)
	proxy.ServeHTTP(recorder, request)
	if recorder.Code != http.StatusMethodNotAllowed {
		t.Fatalf("POST status = %d, want 405", recorder.Code)
	}
	recorder = httptest.NewRecorder()
	request = httptest.NewRequest(http.MethodGet, "/api/receiver/track?token=known-token", nil)
	request.URL.Scheme = "http"
	request.URL.Host = "evil.example"
	proxy.ServeHTTP(recorder, request)
	if recorder.Code != http.StatusNotFound {
		t.Fatalf("absolute URL status = %d, want 404", recorder.Code)
	}
	mu.Lock()
	if upstreamHits != hitsBeforeBadRequests {
		t.Fatalf("upstream hits changed from %d to %d after rejected requests", hitsBeforeBadRequests, upstreamHits)
	}
	mu.Unlock()

	redirectRequest, _ := http.NewRequest(http.MethodGet, base+"/api/receiver/redirect?token=known-token", nil)
	noRedirectClient := &http.Client{
		Timeout:   3 * time.Second,
		Transport: httpClient.Transport,
		CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}
	redirectResponse, err := noRedirectClient.Do(redirectRequest)
	if err != nil {
		t.Fatalf("redirect request: %v", err)
	}
	redirectResponse.Body.Close()
	if redirectResponse.StatusCode != http.StatusFound {
		t.Fatalf("redirect status = %d, want 302", redirectResponse.StatusCode)
	}
	if redirectTargetHits.Load() != 0 {
		t.Fatalf("proxy followed upstream redirect to target %d times", redirectTargetHits.Load())
	}

	manifestResponse, err := httpClient.Get(base + "/api/receiver/transcode/vid/master.m3u8?token=known-token")
	if err != nil {
		t.Fatalf("manifest request: %v", err)
	}
	manifestBody, _ := io.ReadAll(manifestResponse.Body)
	manifestResponse.Body.Close()
	if manifestResponse.StatusCode != http.StatusOK {
		t.Fatalf("manifest status = %d", manifestResponse.StatusCode)
	}
	if got := manifestResponse.Header.Get("Content-Type"); !strings.Contains(strings.ToLower(got), "mpegurl") {
		t.Fatalf("manifest Content-Type = %q", got)
	}
	text := string(manifestBody)
	for _, want := range []string{
		base + "/api/receiver/transcode/vid/media.m3u8?token=known-token&variant=low",
		base + "/api/receiver/transcode/vid/sub.m3u8?token=known-token",
		base + "/api/receiver/segment.ts?token=known-token",
		base + "/api/receiver/transcode/vid/subtitles/en/playlist.m3u8?token=known-token",
	} {
		if !strings.Contains(text, want) {
			t.Fatalf("rewritten manifest missing %q:\n%s", want, text)
		}
	}
	if strings.Contains(text, "server.example") || strings.Contains(text, "/prefix/") {
		t.Fatalf("manifest retained upstream host/prefix:\n%s", text)
	}
	if got := manifestResponse.Header.Get("Content-Length"); got != strconv.Itoa(len(manifestBody)) {
		t.Fatalf("manifest Content-Length header = %q, want %d", got, len(manifestBody))
	}
	if got := manifestResponse.ContentLength; got != int64(len(manifestBody)) {
		t.Fatalf("manifest Content-Length = %d, want %d", got, len(manifestBody))
	}
}

func TestRewriteManifestPreservesTokensAndHandlesRelative(t *testing.T) {
	body := []byte("#EXTM3U\n/api/receiver/a.m3u8?token=abc\nhttps://host/prefix/api/receiver/b.ts?token=def\n")
	rewritten := string(RewriteManifest(body, "http://192.168.1.10:8099/"))
	want := "#EXTM3U\nhttp://192.168.1.10:8099/api/receiver/a.m3u8?token=abc\nhttp://192.168.1.10:8099/api/receiver/b.ts?token=def\n"
	if rewritten != want {
		t.Fatalf("rewrite = %q, want %q", rewritten, want)
	}
}

func TestProxyRejectsUnknownTokenWithoutTouchingUpstream(t *testing.T) {
	var hits atomic.Int64
	upstream := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer upstream.Close()
	registry := NewGrantRegistry()
	registry.Register(Grant{Token: "good-token", URL: "/api/receiver/track?token=good-token"})
	proxy, err := NewProxy(ProxyConfig{
		Upstream:   proxyTestBase(t, upstream.URL, ""),
		Registry:   registry,
		ListenAddr: "127.0.0.1:0",
	})
	if err != nil {
		t.Fatal(err)
	}
	if err := proxy.Start(); err != nil {
		t.Fatal(err)
	}
	defer func() {
		ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = proxy.Close(ctx)
	}()
	response, err := http.Get(proxy.BaseFor("127.0.0.1") + "/api/receiver/track?token=expired")
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusForbidden {
		t.Fatalf("status = %d, want 403", response.StatusCode)
	}
	if hits.Load() != 0 {
		t.Fatalf("upstream hits = %d, want 0", hits.Load())
	}
}
