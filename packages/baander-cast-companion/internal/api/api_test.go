package api

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestParseBaseAndEndpointPreservePathPrefix(t *testing.T) {
	base, err := ParseBase("https://example.com/baander/")
	if err != nil {
		t.Fatalf("ParseBase: %v", err)
	}
	if got, want := Endpoint(base, "/api/companions/register"), "https://example.com/baander/api/companions/register"; got != want {
		t.Fatalf("Endpoint = %q, want %q", got, want)
	}
	if got, want := Origin(base), "https://example.com"; got != want {
		t.Fatalf("Origin = %q, want %q", got, want)
	}
	if _, err := ParseBase("ftp://example.com"); err == nil {
		t.Fatal("expected unsupported scheme error")
	}
	if _, err := ParseBase("https://user:pass@example.com"); err == nil {
		t.Fatal("expected userinfo rejection")
	}
}

func TestResolveTicketURL(t *testing.T) {
	base, err := ParseBase("https://example.com/prefix")
	if err != nil {
		t.Fatal(err)
	}
	cases := []struct {
		raw  string
		want string
	}{
		{"/api/ws?ticket=abc", "wss://example.com/prefix/api/ws?ticket=abc"},
		{"/prefix/api/ws?ticket=abc", "wss://example.com/prefix/api/ws?ticket=abc"},
		{"api/ws?ticket=abc", "wss://example.com/prefix/api/ws?ticket=abc"},
		{"wss://other.example/ws?ticket=abc", "wss://other.example/ws?ticket=abc"},
		{"https://example.com/api/ws?ticket=abc", "wss://example.com/api/ws?ticket=abc"},
	}
	for _, tc := range cases {
		got, err := ResolveTicketURL(base, tc.raw)
		if err != nil {
			t.Fatalf("ResolveTicketURL(%q): %v", tc.raw, err)
		}
		if got != tc.want {
			t.Errorf("ResolveTicketURL(%q) = %q, want %q", tc.raw, got, tc.want)
		}
	}
	httpBase, _ := ParseBase("http://127.0.0.1:8080")
	got, err := ResolveTicketURL(httpBase, "/api/ws?ticket=x")
	if err != nil || got != "ws://127.0.0.1:8080/api/ws?ticket=x" {
		t.Fatalf("http base ticket = %q, %v", got, err)
	}
}

func TestExtractReceiverPathAndJoinUpstream(t *testing.T) {
	path, err := ExtractReceiverPath("https://example.com/prefix/api/receiver/transcode/v/master.m3u8?token=abc")
	if err != nil {
		t.Fatalf("ExtractReceiverPath: %v", err)
	}
	if want := "/api/receiver/transcode/v/master.m3u8?token=abc"; path != want {
		t.Fatalf("path = %q, want %q", path, want)
	}
	base, _ := ParseBase("https://example.com/prefix")
	upstream, err := JoinUpstream(base, path)
	if err != nil {
		t.Fatal(err)
	}
	if want := "https://example.com/prefix/api/receiver/transcode/v/master.m3u8?token=abc"; upstream.String() != want {
		t.Fatalf("upstream = %q, want %q", upstream.String(), want)
	}
	if _, err := ExtractReceiverPath("https://example.com/other?token=abc"); err == nil {
		t.Fatal("expected receiver path rejection")
	}
	if _, err := JoinUpstream(base, "https://evil.example/api/receiver/x"); err == nil {
		t.Fatal("expected absolute upstream rejection")
	}
}

func TestClientMapsCredentialRefusal(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Error(w, "denied secret", http.StatusForbidden)
	}))
	defer server.Close()
	base, _ := ParseBase(server.URL)
	client := &Client{Base: base, HTTPClient: server.Client()}
	err := client.Do(context.Background(), http.MethodPost, "/x", nil, map[string]string{"a": "b"}, nil)
	if err == nil || !strings.Contains(err.Error(), ErrCredentialRejected.Error()) {
		t.Fatalf("expected credential rejection, got %v", err)
	}
	if strings.Contains(err.Error(), "secret") {
		t.Fatalf("error echoed response body: %v", err)
	}
}
