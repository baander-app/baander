package companion

import (
	"context"
	"fmt"
	"net/http"
	"strings"

	"baander.app/cast-companion/internal/api"
)

type pairRequest struct {
	Code string `json:"code"`
	Name string `json:"name"`
}

type pairResponse struct {
	Data struct {
		ID         string `json:"id"`
		Credential string `json:"credential"`
		DeviceID   string `json:"deviceId"`
		Name       string `json:"name"`
	} `json:"data"`
}

// Pair exchanges a one-use pairing code for a companion credential.
func Pair(ctx context.Context, httpClient *http.Client, serverBase, code, name string) (Credential, error) {
	base, err := api.ParseBase(serverBase)
	if err != nil {
		return Credential{}, err
	}
	if strings.TrimSpace(code) == "" {
		return Credential{}, fmt.Errorf("pairing code is required")
	}
	name = strings.TrimSpace(name)
	if name == "" {
		return Credential{}, fmt.Errorf("companion name is required")
	}
	client := &api.Client{Base: base, HTTPClient: httpClient}
	var response pairResponse
	if err := client.Do(ctx, http.MethodPost, "/api/companions/register", nil, pairRequest{Code: code, Name: name}, &response); err != nil {
		return Credential{}, fmt.Errorf("pair companion: %w", err)
	}
	data := response.Data
	if strings.TrimSpace(data.ID) == "" || strings.TrimSpace(data.Credential) == "" || strings.TrimSpace(data.DeviceID) == "" {
		return Credential{}, fmt.Errorf("pair companion: server response is incomplete")
	}
	if strings.TrimSpace(data.Name) == "" {
		data.Name = name
	}
	credential := Credential{
		ServerBase:  base.String(),
		CompanionID: data.ID,
		Credential:  data.Credential,
		DeviceID:    data.DeviceID,
		Name:        data.Name,
	}
	if err := credential.Validate(); err != nil {
		return Credential{}, fmt.Errorf("pair companion: %w", err)
	}
	return credential, nil
}
