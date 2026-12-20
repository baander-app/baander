package media

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"

	"baander.app/cast-companion/internal/api"
)

func grantTestBase(t *testing.T, serverURL, prefix string) *url.URL {
	t.Helper()
	base, err := api.ParseBase(serverURL + prefix)
	if err != nil {
		t.Fatal(err)
	}
	return base
}

func TestGrantClientIssueRenewRevoke(t *testing.T) {
	var mu sync.Mutex
	var requests []string
	var bodies []IssueRequest
	var headers []string
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		requests = append(requests, r.Method+" "+r.URL.Path)
		headers = append(headers, r.Header.Get(CompanionCredentialHeader))
		mu.Unlock()
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/prefix/api/companions/comp-1/receiver-grants":
			var body IssueRequest
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
				t.Errorf("decode issue request: %v", err)
			}
			mu.Lock()
			bodies = append(bodies, body)
			mu.Unlock()
			w.Header().Set("Content-Type", "application/json")
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
				"id":            "grant-1",
				"token":         strings.Repeat("b", 64),
				"url":           "/api/receiver/track?token=" + strings.Repeat("b", 64),
				"expiresAt":     "2030-01-01T00:00:00Z",
				"mediaKind":     "song",
				"mediaPublicId": "song-1",
				"destinationId": "dest-1",
				"delivery":      map[string]any{"kind": "original"},
			}})
		case r.Method == http.MethodPost && r.URL.Path == "/prefix/api/companions/comp-1/receiver-grants/grant-1/renew":
			w.Header().Set("Content-Type", "application/json")
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
				"id":        "grant-1",
				"expiresAt": "2030-01-01T01:00:00Z",
			}})
		case r.Method == http.MethodDelete && r.URL.Path == "/prefix/api/companions/comp-1/receiver-grants/grant-1":
			w.WriteHeader(http.StatusNoContent)
		case r.URL.Path == "/prefix/api/companions/comp-401/receiver-grants":
			http.Error(w, "no", http.StatusUnauthorized)
		default:
			http.NotFound(w, r)
		}
	}))
	defer server.Close()
	base := grantTestBase(t, server.URL, "/prefix")
	client := NewGrantClient(base, "comp-1", "secret-credential", server.Client())

	grant, err := client.IssueGrant(context.Background(), IssueRequest{
		DestinationID: "dest-1",
		MediaKind:     "song",
		MediaPublicID: "song-1",
	})
	if err != nil {
		t.Fatalf("IssueGrant: %v", err)
	}
	if grant.ID != "grant-1" || grant.Token != strings.Repeat("b", 64) || grant.URL == "" || string(grant.Delivery) != `{"kind":"original"}` {
		t.Fatalf("grant = %+v", grant)
	}
	mu.Lock()
	if len(bodies) != 1 || bodies[0].Delivery != "original" || bodies[0].DestinationID != "dest-1" {
		t.Fatalf("issue bodies = %+v", bodies)
	}
	mu.Unlock()

	renewed, err := client.RenewGrant(context.Background(), "grant-1")
	if err != nil {
		t.Fatalf("RenewGrant: %v", err)
	}
	if renewed.ExpiresAt != "2030-01-01T01:00:00Z" {
		t.Fatalf("renewed = %+v", renewed)
	}
	if err := client.RevokeGrant(context.Background(), "grant-1"); err != nil {
		t.Fatalf("RevokeGrant: %v", err)
	}

	mu.Lock()
	wantRequests := []string{
		"POST /prefix/api/companions/comp-1/receiver-grants",
		"POST /prefix/api/companions/comp-1/receiver-grants/grant-1/renew",
		"DELETE /prefix/api/companions/comp-1/receiver-grants/grant-1",
	}
	if strings.Join(requests, "|") != strings.Join(wantRequests, "|") {
		t.Fatalf("requests = %v, want %v", requests, wantRequests)
	}
	for _, header := range headers {
		if header != "secret-credential" {
			t.Fatalf("credential header = %q", header)
		}
	}
	mu.Unlock()

	unauthorized := NewGrantClient(base, "comp-401", "bad", server.Client())
	if _, err := unauthorized.IssueGrant(context.Background(), IssueRequest{DestinationID: "dest-1", MediaKind: "song", MediaPublicID: "song-1"}); !strings.Contains(err.Error(), api.ErrCredentialRejected.Error()) {
		t.Fatalf("expected credential rejection, got %v", err)
	}
}

func TestGrantSessionArmRenewRelease(t *testing.T) {
	var mu sync.Mutex
	next := 0
	revoked := make(map[string]bool)
	renewed := make(map[string]string)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch {
		case r.Method == http.MethodPost && strings.HasSuffix(r.URL.Path, "/receiver-grants"):
			mu.Lock()
			next++
			id := "grant-" + string(rune('0'+next))
			token := "token-" + string(rune('0'+next))
			mu.Unlock()
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
				"id":            id,
				"token":         token,
				"url":           "/api/receiver/track?token=" + token,
				"expiresAt":     "2030-01-01T00:00:00Z",
				"mediaKind":     "song",
				"mediaPublicId": "song-" + string(rune('0'+next)),
				"destinationId": "dest-1",
				"delivery":      map[string]any{"kind": "original"},
			}})
		case r.Method == http.MethodPost && strings.HasSuffix(r.URL.Path, "/renew"):
			parts := strings.Split(r.URL.Path, "/")
			id := parts[len(parts)-2]
			mu.Lock()
			renewed[id] = "2030-01-01T02:00:00Z"
			mu.Unlock()
			_ = json.NewEncoder(w).Encode(map[string]any{"data": map[string]any{
				"id":        id,
				"expiresAt": "2030-01-01T02:00:00Z",
			}})
		case r.Method == http.MethodDelete:
			parts := strings.Split(r.URL.Path, "/")
			id := parts[len(parts)-1]
			mu.Lock()
			revoked[id] = true
			mu.Unlock()
			w.WriteHeader(http.StatusNoContent)
		default:
			http.NotFound(w, r)
		}
	}))
	defer server.Close()
	base := grantTestBase(t, server.URL, "/prefix")
	client := NewGrantClient(base, "comp-1", "secret", server.Client())
	registry := NewGrantRegistry()
	session := NewGrantSession(client, registry, "receiver-1", "http://192.168.1.20:8099")

	firstURL, err := session.Arm(context.Background(), "dest-1", "song", "song-1")
	if err != nil {
		t.Fatalf("Arm: %v", err)
	}
	if firstURL != "http://192.168.1.20:8099/api/receiver/track?token=token-1" {
		t.Fatalf("first URL = %q", firstURL)
	}
	if !registry.IsKnown("token-1") {
		t.Fatal("token-1 not registered")
	}

	secondURL, err := session.Arm(context.Background(), "dest-1", "song", "song-2")
	if err != nil {
		t.Fatalf("Arm second: %v", err)
	}
	if secondURL != "http://192.168.1.20:8099/api/receiver/track?token=token-2" {
		t.Fatalf("second URL = %q", secondURL)
	}
	if registry.IsKnown("token-1") {
		t.Fatal("old token remained registered")
	}
	if !registry.IsKnown("token-2") {
		t.Fatal("new token not registered")
	}
	mu.Lock()
	if !revoked["grant-1"] {
		t.Fatal("old grant was not revoked")
	}
	mu.Unlock()

	if err := session.Renew(context.Background()); err != nil {
		t.Fatalf("Renew: %v", err)
	}
	mu.Lock()
	if renewed["grant-2"] == "" {
		t.Fatal("grant-2 was not renewed")
	}
	mu.Unlock()
	active := session.ActiveGrants()
	if len(active) != 1 || active[0].ExpiresAt != "2030-01-01T02:00:00Z" || active[0].Token != "token-2" {
		t.Fatalf("active grants = %+v", active)
	}

	if err := session.Release(context.Background()); err != nil {
		t.Fatalf("Release: %v", err)
	}
	if registry.IsKnown("token-2") {
		t.Fatal("released token remained registered")
	}
	mu.Lock()
	if !revoked["grant-2"] {
		t.Fatal("grant-2 was not revoked")
	}
	mu.Unlock()
	if len(session.ActiveGrants()) != 0 {
		t.Fatal("active grants remain after release")
	}
}
