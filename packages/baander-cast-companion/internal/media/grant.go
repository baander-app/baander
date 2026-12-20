package media

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"sync"

	"baander.app/cast-companion/internal/api"
)

// CompanionCredentialHeader authenticates companion API calls.
const CompanionCredentialHeader = "X-Baander-Companion-Credential"

// IssueRequest is the body sent when issuing a receiver media grant.
type IssueRequest struct {
	DestinationID string `json:"destinationId"`
	MediaKind     string `json:"mediaKind"`
	MediaPublicID string `json:"mediaPublicId"`
	Delivery      string `json:"delivery"`
}

// Grant is a receiver media grant returned by the server.
type Grant struct {
	ID            string          `json:"id"`
	Token         string          `json:"token"`
	URL           string          `json:"url"`
	ExpiresAt     string          `json:"expiresAt"`
	MediaKind     string          `json:"mediaKind"`
	MediaPublicID string          `json:"mediaPublicId"`
	DestinationID string          `json:"destinationId"`
	Delivery      json.RawMessage `json:"delivery"`
}

type grantEnvelope struct {
	Data Grant `json:"data"`
}

// Client issues, renews and revokes receiver media grants for one companion.
type Client struct {
	api         *api.Client
	base        *url.URL
	companionID string
	credential  string
}

// NewGrantClient creates a grant API client. The credential is sent in the
// X-Baander-Companion-Credential header and is never part of a URL.
func NewGrantClient(base *url.URL, companionID, credential string, httpClient *http.Client) *Client {
	return &Client{
		api:         &api.Client{Base: base, HTTPClient: httpClient},
		base:        base,
		companionID: companionID,
		credential:  credential,
	}
}

func (c *Client) headers() http.Header {
	headers := make(http.Header)
	headers.Set(CompanionCredentialHeader, c.credential)
	return headers
}

func (c *Client) companionPath(suffix string) string {
	return "/api/companions/" + url.PathEscape(c.companionID) + suffix
}

// IssueGrant creates a new receiver media grant for the destination.
func (c *Client) IssueGrant(ctx context.Context, request IssueRequest) (Grant, error) {
	if strings.TrimSpace(request.DestinationID) == "" {
		return Grant{}, errors.New("destination id is required")
	}
	if request.MediaKind != "song" && request.MediaKind != "video" {
		return Grant{}, errors.New("media kind must be song or video")
	}
	if strings.TrimSpace(request.MediaPublicID) == "" {
		return Grant{}, errors.New("media public id is required")
	}
	if request.Delivery == "" {
		request.Delivery = "original"
	}
	var response grantEnvelope
	if err := c.api.Do(ctx, http.MethodPost, c.companionPath("/receiver-grants"), c.headers(), request, &response); err != nil {
		return Grant{}, fmt.Errorf("issue receiver grant: %w", err)
	}
	grant := response.Data
	if strings.TrimSpace(grant.ID) == "" || strings.TrimSpace(grant.Token) == "" || strings.TrimSpace(grant.URL) == "" {
		return Grant{}, errors.New("issue receiver grant: server response is incomplete")
	}
	return grant, nil
}

// RenewGrant extends an active grant without changing its token or URL.
func (c *Client) RenewGrant(ctx context.Context, grantID string) (Grant, error) {
	if strings.TrimSpace(grantID) == "" {
		return Grant{}, errors.New("grant id is required")
	}
	var response grantEnvelope
	path := c.companionPath("/receiver-grants/" + url.PathEscape(grantID) + "/renew")
	if err := c.api.Do(ctx, http.MethodPost, path, c.headers(), nil, &response); err != nil {
		return Grant{}, fmt.Errorf("renew receiver grant: %w", err)
	}
	if strings.TrimSpace(response.Data.ExpiresAt) == "" && strings.TrimSpace(response.Data.ID) == "" {
		return Grant{}, errors.New("renew receiver grant: server response is incomplete")
	}
	return response.Data, nil
}

// RevokeGrant stops a receiver media grant.
func (c *Client) RevokeGrant(ctx context.Context, grantID string) error {
	if strings.TrimSpace(grantID) == "" {
		return errors.New("grant id is required")
	}
	path := c.companionPath("/receiver-grants/" + url.PathEscape(grantID))
	if err := c.api.Do(ctx, http.MethodDelete, path, c.headers(), nil, nil); err != nil {
		return fmt.Errorf("revoke receiver grant: %w", err)
	}
	return nil
}

// GrantRegistry tracks tokens issued by this companion. Tokens live only in
// memory and are never logged.
type GrantRegistry struct {
	mu     sync.RWMutex
	grants map[string]Grant
}

// NewGrantRegistry creates an empty token registry.
func NewGrantRegistry() *GrantRegistry {
	return &GrantRegistry{grants: make(map[string]Grant)}
}

// Register records a token for proxy forwarding.
func (r *GrantRegistry) Register(grant Grant) {
	if strings.TrimSpace(grant.Token) == "" {
		return
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.grants == nil {
		r.grants = make(map[string]Grant)
	}
	r.grants[grant.Token] = grant
}

// Unregister removes a token from the proxy allowlist.
func (r *GrantRegistry) Unregister(token string) {
	if token == "" {
		return
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	delete(r.grants, token)
}

// Lookup returns the grant for a known token.
func (r *GrantRegistry) Lookup(token string) (Grant, bool) {
	if token == "" {
		return Grant{}, false
	}
	r.mu.RLock()
	defer r.mu.RUnlock()
	grant, ok := r.grants[token]
	return grant, ok
}

// IsKnown reports whether token is currently allowed by the proxy.
func (r *GrantRegistry) IsKnown(token string) bool {
	_, ok := r.Lookup(token)
	return ok
}

// GrantSession manages the active receiver grants of one playback endpoint.
type GrantSession struct {
	client     *Client
	registry   *GrantRegistry
	proxyBase  string
	receiverID string
	mu         sync.Mutex
	active     map[string]Grant
}

// NewGrantSession creates a grant session for one receiver endpoint. The proxy
// base is the local LAN origin (http://<ip>:<port>) used to build receiver-facing
// URLs.
func NewGrantSession(client *Client, registry *GrantRegistry, receiverID, proxyBase string) *GrantSession {
	return &GrantSession{
		client:     client,
		registry:   registry,
		proxyBase:  strings.TrimRight(proxyBase, "/"),
		receiverID: receiverID,
		active:     make(map[string]Grant),
	}
}

// Arm issues a grant for media, registers its token with the local proxy and
// returns the local proxy URL to hand to the renderer. Previously active grants
// are revoked and removed.
func (s *GrantSession) Arm(ctx context.Context, destinationID, mediaKind, mediaPublicID string) (string, error) {
	if s.client == nil || s.registry == nil {
		return "", errors.New("grant session is not configured")
	}
	if s.proxyBase == "" {
		return "", errors.New("proxy base URL is unavailable")
	}
	grant, err := s.client.IssueGrant(ctx, IssueRequest{
		DestinationID: destinationID,
		MediaKind:     mediaKind,
		MediaPublicID: mediaPublicID,
		Delivery:      "original",
	})
	if err != nil {
		return "", err
	}
	receiverPath, err := api.ExtractReceiverPath(grant.URL)
	if err != nil {
		return "", fmt.Errorf("invalid receiver grant URL: %w", err)
	}

	s.mu.Lock()
	old := make([]Grant, 0, len(s.active))
	for id, activeGrant := range s.active {
		old = append(old, activeGrant)
		delete(s.active, id)
	}
	s.active[grant.ID] = grant
	s.mu.Unlock()

	for _, activeGrant := range old {
		s.registry.Unregister(activeGrant.Token)
		if err := s.client.RevokeGrant(ctx, activeGrant.ID); err != nil && errors.Is(err, api.ErrCredentialRejected) {
			s.registry.Unregister(grant.Token)
			s.mu.Lock()
			delete(s.active, grant.ID)
			s.mu.Unlock()
			return "", err
		}
	}
	s.registry.Register(grant)
	return s.proxyBase + receiverPath, nil
}

// Renew extends all active grants and refreshes their expiry in memory.
func (s *GrantSession) Renew(ctx context.Context) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if len(s.active) == 0 {
		return nil
	}
	var firstErr error
	for id, current := range s.active {
		renewed, err := s.client.RenewGrant(ctx, id)
		if err != nil {
			if errors.Is(err, api.ErrCredentialRejected) {
				return err
			}
			if api.IsHTTPStatus(err, http.StatusConflict) || api.IsHTTPStatus(err, http.StatusNotFound) {
				s.registry.Unregister(current.Token)
				delete(s.active, id)
				continue
			}
			if firstErr == nil {
				firstErr = err
			}
			continue
		}
		updated := current
		if renewed.ID != "" {
			updated.ID = renewed.ID
		}
		if renewed.Token != "" && renewed.Token != current.Token {
			s.registry.Unregister(current.Token)
			updated.Token = renewed.Token
		}
		if renewed.URL != "" {
			updated.URL = renewed.URL
		}
		if renewed.ExpiresAt != "" {
			updated.ExpiresAt = renewed.ExpiresAt
		}
		if renewed.MediaKind != "" {
			updated.MediaKind = renewed.MediaKind
		}
		if renewed.MediaPublicID != "" {
			updated.MediaPublicID = renewed.MediaPublicID
		}
		if renewed.DestinationID != "" {
			updated.DestinationID = renewed.DestinationID
		}
		if len(renewed.Delivery) > 0 {
			updated.Delivery = renewed.Delivery
		}
		if updated.ID != id {
			delete(s.active, id)
		}
		s.active[updated.ID] = updated
		s.registry.Register(updated)
	}
	return firstErr
}

// Release unregisters local tokens and revokes every active grant.
func (s *GrantSession) Release(ctx context.Context) error {
	s.mu.Lock()
	active := make([]Grant, 0, len(s.active))
	for id, grant := range s.active {
		active = append(active, grant)
		delete(s.active, id)
	}
	s.mu.Unlock()

	var firstErr error
	for _, grant := range active {
		s.registry.Unregister(grant.Token)
		if err := s.client.RevokeGrant(ctx, grant.ID); err != nil {
			if errors.Is(err, api.ErrCredentialRejected) {
				return err
			}
			if firstErr == nil {
				firstErr = err
			}
		}
	}
	return firstErr
}

// ActiveGrants returns a copy of the active grants, primarily for tests.
func (s *GrantSession) ActiveGrants() []Grant {
	s.mu.Lock()
	defer s.mu.Unlock()
	out := make([]Grant, 0, len(s.active))
	for _, grant := range s.active {
		out = append(out, grant)
	}
	return out
}
