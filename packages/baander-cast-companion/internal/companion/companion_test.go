package companion

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"baander.app/cast-companion/internal/api"
)

func TestSaveCredentialPermissionsAndLoad(t *testing.T) {
	root := t.TempDir()
	path := filepath.Join(root, "config", "credential.json")
	credential := Credential{
		ServerBase:  "https://baander.example/prefix",
		CompanionID: "11111111-1111-4111-8111-111111111111",
		Credential:  strings.Repeat("c", 64),
		DeviceID:    "22222222-2222-4222-8222-222222222222",
		Name:        "Lounge",
	}
	if err := SaveCredential(path, credential); err != nil {
		t.Fatalf("SaveCredential: %v", err)
	}
	fileInfo, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if got := fileInfo.Mode().Perm(); got != 0o600 {
		t.Fatalf("credential mode = %o, want 600", got)
	}
	dirInfo, err := os.Stat(filepath.Dir(path))
	if err != nil {
		t.Fatal(err)
	}
	if got := dirInfo.Mode().Perm(); got != 0o700 {
		t.Fatalf("credential directory mode = %o, want 700", got)
	}
	raw, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	var decoded map[string]string
	if err := json.Unmarshal(raw, &decoded); err != nil {
		t.Fatalf("credential is not plain JSON object: %v", err)
	}
	if decoded["credential"] != credential.Credential || decoded["serverBase"] != credential.ServerBase {
		t.Fatalf("stored JSON = %v", decoded)
	}
	loaded, err := LoadCredential(path)
	if err != nil {
		t.Fatalf("LoadCredential: %v", err)
	}
	if loaded != credential {
		t.Fatalf("loaded = %+v, want %+v", loaded, credential)
	}

	if err := os.Chmod(path, 0o644); err != nil {
		t.Fatal(err)
	}
	if err := SaveCredential(path, credential); err != nil {
		t.Fatalf("SaveCredential overwrite: %v", err)
	}
	fileInfo, err = os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if got := fileInfo.Mode().Perm(); got != 0o600 {
		t.Fatalf("credential mode after overwrite = %o, want 600", got)
	}
}

func TestDefaultCredentialPathHonorsXDGConfigHome(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("XDG_CONFIG_HOME", dir)
	got, err := DefaultCredentialPath()
	if err != nil {
		t.Fatal(err)
	}
	want := filepath.Join(dir, "baander-cast-companion", "credential.json")
	if got != want {
		t.Fatalf("DefaultCredentialPath = %q, want %q", got, want)
	}
}

func TestLoadCredentialRejectsIncompleteFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "credential.json")
	if err := os.WriteFile(path, []byte(`{"serverBase":"https://baander.example","companionId":""}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := LoadCredential(path); err == nil {
		t.Fatal("expected incomplete credential error")
	}
}

func TestPairResolvesPrefixedBaseAndStoresFields(t *testing.T) {
	var gotPath, gotMethod, gotContentType string
	var gotBody map[string]string
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotPath = r.URL.Path
		gotMethod = r.Method
		gotContentType = r.Header.Get("Content-Type")
		_ = json.NewDecoder(r.Body).Decode(&gotBody)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"data":{"id":"companion-1","credential":"` + strings.Repeat("d", 64) + `","deviceId":"device-1","name":"Lounge"}}`))
	}))
	defer server.Close()
	credential, err := Pair(context.Background(), server.Client(), server.URL+"/prefix/", "ABCD-EFGH", "Ignored Name")
	if err != nil {
		t.Fatalf("Pair: %v", err)
	}
	if gotPath != "/prefix/api/companions/register" || gotMethod != http.MethodPost || !strings.HasPrefix(gotContentType, "application/json") {
		t.Fatalf("pair request = %s %s %s", gotMethod, gotPath, gotContentType)
	}
	if gotBody["code"] != "ABCD-EFGH" || gotBody["name"] != "Ignored Name" {
		t.Fatalf("pair body = %v", gotBody)
	}
	if credential.ServerBase != server.URL+"/prefix" || credential.CompanionID != "companion-1" ||
		credential.DeviceID != "device-1" || credential.Name != "Lounge" ||
		credential.Credential != strings.Repeat("d", 64) {
		t.Fatalf("credential = %+v", credential)
	}
}

func TestPairRejectsInvalidCodeWithoutLeakingResponseBody(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Error(w, "body-secret-value", http.StatusConflict)
	}))
	defer server.Close()
	_, err := Pair(context.Background(), server.Client(), server.URL, "BAD-CODE", "Lounge")
	if err == nil {
		t.Fatal("expected pairing error")
	}
	if strings.Contains(err.Error(), "body-secret-value") {
		t.Fatalf("pairing error leaked response body: %v", err)
	}
	if !api.IsHTTPStatus(err, http.StatusConflict) {
		t.Fatalf("pair error does not wrap HTTPError: %v", err)
	}
}

func TestSaveCredentialRejectsMissingFields(t *testing.T) {
	if err := SaveCredential(filepath.Join(t.TempDir(), "credential.json"), Credential{}); err == nil {
		t.Fatal("expected validation error")
	}
}
