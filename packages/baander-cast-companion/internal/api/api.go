// Package api contains the shared HTTP and URL helpers used to talk to a
// Bånder server, including base-path resolution and credential error mapping.
package api

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
)

// ErrCredentialRejected marks a server response that refused the companion
// credential. Callers treat it as a terminal error rather than a transient
// connection failure.
var ErrCredentialRejected = errors.New("companion credential rejected")

// HTTPError describes a non-2xx response whose body is not surfaced.
type HTTPError struct {
	StatusCode int
	Status     string
}

func (e *HTTPError) Error() string {
	return fmt.Sprintf("server returned HTTP %s", e.Status)
}

// IsHTTPStatus reports whether err is an HTTPError with the given status code.
func IsHTTPStatus(err error, code int) bool {
	var httpErr *HTTPError
	return errors.As(err, &httpErr) && httpErr.StatusCode == code
}

// ParseBase validates and normalizes a server base URL. A server base may
// include a path prefix; trailing slashes, queries and fragments are removed.
func ParseBase(raw string) (*url.URL, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return nil, errors.New("server URL is required")
	}
	u, err := url.Parse(raw)
	if err != nil {
		return nil, fmt.Errorf("parse server URL: %w", err)
	}
	if u.Scheme != "http" && u.Scheme != "https" {
		return nil, fmt.Errorf("server URL must use http or https")
	}
	if u.Host == "" {
		return nil, errors.New("server URL is missing a host")
	}
	if u.User != nil {
		return nil, errors.New("server URL must not include user information")
	}
	u.Path = strings.TrimRight(u.Path, "/")
	u.RawPath = ""
	u.RawQuery = ""
	u.Fragment = ""
	return u, nil
}

// Endpoint resolves an API path beneath the server base, preserving any path
// prefix in the base URL.
func Endpoint(base *url.URL, apiPath string) string {
	u := *base
	u.Path = joinPaths(base.Path, apiPath)
	u.RawPath = ""
	u.RawQuery = ""
	u.Fragment = ""
	return u.String()
}

func joinPaths(basePath, extra string) string {
	basePart := strings.TrimRight(basePath, "/")
	extraPart := strings.TrimLeft(extra, "/")
	if basePart == "" {
		return "/" + extraPart
	}
	if extraPart == "" {
		return basePart
	}
	return basePart + "/" + extraPart
}

// Origin returns the HTTP origin of the server base, without a path or
// trailing slash.
func Origin(base *url.URL) string {
	return base.Scheme + "://" + base.Host
}

// ResolveTicketURL resolves the server-provided WebSocket URL against the
// server base. Returned URLs may be absolute ws/wss/http/https URLs, or paths
// rooted at the server host (with or without the server base path prefix).
func ResolveTicketURL(base *url.URL, raw string) (string, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return "", errors.New("empty websocket URL")
	}
	ref, err := url.Parse(raw)
	if err != nil {
		return "", fmt.Errorf("parse websocket URL: %w", err)
	}
	if ref.IsAbs() {
		switch strings.ToLower(ref.Scheme) {
		case "ws", "wss":
			return ref.String(), nil
		case "http":
			ref.Scheme = "ws"
			return ref.String(), nil
		case "https":
			ref.Scheme = "wss"
			return ref.String(), nil
		default:
			return "", fmt.Errorf("unsupported websocket URL scheme %q", ref.Scheme)
		}
	}

	basePath := strings.TrimRight(base.Path, "/")
	path := ref.Path
	if strings.HasPrefix(path, "/") {
		if basePath != "" && path != basePath && !strings.HasPrefix(path, basePath+"/") {
			path = basePath + path
		}
	} else if path != "" {
		path = joinPaths(basePath, path)
	} else {
		path = basePath + "/api/ws"
	}
	scheme := "ws"
	if strings.EqualFold(base.Scheme, "https") {
		scheme = "wss"
	}
	resolved := &url.URL{
		Scheme:   scheme,
		Host:     base.Host,
		Path:     path,
		RawQuery: ref.RawQuery,
	}
	return resolved.String(), nil
}

// ExtractReceiverPath returns the /api/receiver/... path and raw query from a
// grant URL. Any scheme, host or server path prefix is discarded.
func ExtractReceiverPath(raw string) (string, error) {
	u, err := url.Parse(strings.TrimSpace(raw))
	if err != nil {
		return "", fmt.Errorf("parse receiver URL: %w", err)
	}
	path := u.EscapedPath()
	const marker = "/api/receiver/"
	index := strings.Index(path, marker)
	if index < 0 {
		return "", errors.New("receiver URL path is not under /api/receiver/")
	}
	path = path[index:]
	out := path
	if u.RawQuery != "" {
		out += "?" + u.RawQuery
	}
	return out, nil
}

// JoinUpstream combines a server base URL (including its path prefix) with a
// normalized /api/receiver/... path and raw query.
func JoinUpstream(base *url.URL, receiverPathAndQuery string) (*url.URL, error) {
	ref, err := url.Parse(receiverPathAndQuery)
	if err != nil {
		return nil, fmt.Errorf("parse receiver request: %w", err)
	}
	if ref.IsAbs() || ref.Host != "" || !strings.HasPrefix(ref.Path, "/api/receiver/") {
		return nil, errors.New("receiver path must be under /api/receiver/")
	}
	out := *base
	out.Path = joinPaths(base.Path, ref.Path)
	out.RawPath = ""
	out.RawQuery = ref.RawQuery
	out.Fragment = ""
	return &out, nil
}

// Client performs JSON API calls beneath a server base.
type Client struct {
	Base       *url.URL
	HTTPClient *http.Client
}

func (c *Client) httpClient() *http.Client {
	if c.HTTPClient != nil {
		return c.HTTPClient
	}
	return http.DefaultClient
}

// Do sends an optional JSON body and decodes an optional JSON response into
// out. Authentication refusals map to ErrCredentialRejected and other non-2xx
// responses map to *HTTPError without echoing response bodies.
func (c *Client) Do(ctx context.Context, method, apiPath string, headers http.Header, body any, out any) error {
	var requestBody io.Reader
	if body != nil {
		encoded, err := json.Marshal(body)
		if err != nil {
			return fmt.Errorf("encode request: %w", err)
		}
		requestBody = bytes.NewReader(encoded)
	}
	req, err := http.NewRequestWithContext(ctx, method, Endpoint(c.Base, apiPath), requestBody)
	if err != nil {
		return err
	}
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	req.Header.Set("Accept", "application/json")
	for name, values := range headers {
		for _, value := range values {
			req.Header.Add(name, value)
		}
	}
	resp, err := c.httpClient().Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()

	if resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 4096))
		return fmt.Errorf("%w: HTTP %d", ErrCredentialRejected, resp.StatusCode)
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 4096))
		return &HTTPError{StatusCode: resp.StatusCode, Status: resp.Status}
	}
	if out == nil {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 1<<20))
		return nil
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if err != nil {
		return fmt.Errorf("read response: %w", err)
	}
	if len(bytes.TrimSpace(data)) == 0 {
		return errors.New("server returned an empty response")
	}
	if err := json.Unmarshal(data, out); err != nil {
		return fmt.Errorf("decode response: %w", err)
	}
	return nil
}
