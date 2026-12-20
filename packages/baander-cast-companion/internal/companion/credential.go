package companion

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

// Credential is the local pairing record stored in the credential file.
type Credential struct {
	ServerBase  string `json:"serverBase"`
	CompanionID string `json:"companionId"`
	Credential  string `json:"credential"`
	DeviceID    string `json:"deviceId"`
	Name        string `json:"name"`
}

// Validate checks that the credential carries the fields needed to connect.
func (c Credential) Validate() error {
	if strings.TrimSpace(c.ServerBase) == "" {
		return errors.New("credential has no server base")
	}
	if strings.TrimSpace(c.CompanionID) == "" {
		return errors.New("credential has no companion id")
	}
	if strings.TrimSpace(c.Credential) == "" {
		return errors.New("credential has no credential secret")
	}
	if strings.TrimSpace(c.DeviceID) == "" {
		return errors.New("credential has no device id")
	}
	return nil
}

// DefaultCredentialPath returns ~/.config/baander-cast-companion/credential.json,
// honoring XDG_CONFIG_HOME when it is set.
func DefaultCredentialPath() (string, error) {
	base := strings.TrimSpace(os.Getenv("XDG_CONFIG_HOME"))
	if base == "" {
		home, err := os.UserHomeDir()
		if err != nil {
			return "", fmt.Errorf("resolve home directory: %w", err)
		}
		base = filepath.Join(home, ".config")
	}
	return filepath.Join(base, "baander-cast-companion", "credential.json"), nil
}

// SaveCredential atomically writes the credential JSON with mode 0600. The
// parent directory is created with mode 0700.
func SaveCredential(path string, credential Credential) error {
	if strings.TrimSpace(path) == "" {
		return errors.New("credential file path is required")
	}
	if err := credential.Validate(); err != nil {
		return err
	}
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return fmt.Errorf("create credential directory: %w", err)
	}
	if err := os.Chmod(dir, 0o700); err != nil {
		return fmt.Errorf("protect credential directory: %w", err)
	}
	data, err := json.MarshalIndent(credential, "", "  ")
	if err != nil {
		return fmt.Errorf("encode credential: %w", err)
	}
	data = append(data, '\n')

	tmp, err := os.CreateTemp(dir, ".credential-*.tmp")
	if err != nil {
		return fmt.Errorf("create temporary credential file: %w", err)
	}
	tmpName := tmp.Name()
	cleanup := true
	defer func() {
		if cleanup {
			_ = os.Remove(tmpName)
		}
	}()
	if err := tmp.Chmod(0o600); err != nil {
		_ = tmp.Close()
		return fmt.Errorf("protect temporary credential file: %w", err)
	}
	if _, err := tmp.Write(data); err != nil {
		_ = tmp.Close()
		return fmt.Errorf("write credential: %w", err)
	}
	if err := tmp.Sync(); err != nil {
		_ = tmp.Close()
		return fmt.Errorf("sync credential: %w", err)
	}
	if err := tmp.Close(); err != nil {
		return fmt.Errorf("close credential: %w", err)
	}
	if err := os.Chmod(tmpName, 0o600); err != nil {
		return fmt.Errorf("set credential permissions: %w", err)
	}
	if err := os.Rename(tmpName, path); err != nil {
		return fmt.Errorf("install credential: %w", err)
	}
	cleanup = false
	if err := os.Chmod(path, 0o600); err != nil {
		return fmt.Errorf("set credential permissions: %w", err)
	}
	return nil
}

// LoadCredential reads and validates a credential file.
func LoadCredential(path string) (Credential, error) {
	if strings.TrimSpace(path) == "" {
		return Credential{}, errors.New("credential file path is required")
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return Credential{}, fmt.Errorf("read credential file: %w", err)
	}
	var credential Credential
	if err := json.Unmarshal(data, &credential); err != nil {
		return Credential{}, fmt.Errorf("decode credential file: %w", err)
	}
	if err := credential.Validate(); err != nil {
		return Credential{}, err
	}
	return credential, nil
}
