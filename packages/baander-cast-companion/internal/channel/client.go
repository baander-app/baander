package channel

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"

	"baander.app/cast-companion/internal/api"
)

// CompanionCredentialHeader authenticates companion API calls.
const CompanionCredentialHeader = "X-Baander-Companion-Credential"

// Ticket is a short-lived WebSocket connection ticket.
type Ticket struct {
	Ticket    string `json:"ticket"`
	URL       string `json:"url"`
	ExpiresAt string `json:"expiresAt"`
}

type ticketEnvelope struct {
	Data Ticket `json:"data"`
}

type ticketRequest struct {
	CompanionID string `json:"companionId"`
}

// RequestTicket asks the server for a one-use WebSocket channel ticket.
func RequestTicket(ctx context.Context, base *url.URL, httpClient *http.Client, companionID, credential string) (Ticket, error) {
	client := &api.Client{Base: base, HTTPClient: httpClient}
	headers := make(http.Header)
	headers.Set(CompanionCredentialHeader, credential)
	var response ticketEnvelope
	if err := client.Do(ctx, http.MethodPost, "/api/companions/channel", headers, ticketRequest{CompanionID: companionID}, &response); err != nil {
		return Ticket{}, fmt.Errorf("request channel ticket: %w", err)
	}
	ticket := response.Data
	if strings.TrimSpace(ticket.URL) == "" && strings.TrimSpace(ticket.Ticket) != "" {
		ticket.URL = "/api/ws?ticket=" + url.QueryEscape(ticket.Ticket)
	}
	if strings.TrimSpace(ticket.URL) == "" {
		return Ticket{}, errors.New("request channel ticket: server response has no websocket URL")
	}
	return ticket, nil
}

type wsClient struct {
	conn *websocket.Conn
	mu   sync.Mutex
}

func (c *wsClient) writeJSON(value any) error {
	payload, err := json.Marshal(value)
	if err != nil {
		return err
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	_ = c.conn.SetWriteDeadline(time.Now().Add(10 * time.Second))
	return c.conn.WriteMessage(websocket.TextMessage, payload)
}

func (c *wsClient) close() {
	_ = c.conn.Close()
}

func dialChannel(ctx context.Context, base *url.URL, ticket Ticket) (*wsClient, error) {
	wsURL, err := api.ResolveTicketURL(base, ticket.URL)
	if err != nil {
		return nil, err
	}
	headers := make(http.Header)
	headers.Set("Origin", api.Origin(base))
	dialer := websocket.Dialer{HandshakeTimeout: 10 * time.Second}
	conn, response, err := dialer.DialContext(ctx, wsURL, headers)
	if err != nil {
		if response != nil {
			status := response.StatusCode
			if response.Body != nil {
				_ = response.Body.Close()
			}
			if status == http.StatusUnauthorized || status == http.StatusForbidden {
				return nil, fmt.Errorf("%w: websocket handshake HTTP %d", api.ErrCredentialRejected, status)
			}
		}
		return nil, fmt.Errorf("connect companion channel: %w", err)
	}
	conn.SetReadLimit(4 << 20)
	return &wsClient{conn: conn}, nil
}
