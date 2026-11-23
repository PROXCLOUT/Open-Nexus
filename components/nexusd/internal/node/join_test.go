package node

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func cpKeyPEM(t *testing.T) string {
	t.Helper()
	pub, _, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}))
}

// controlPlane fakes POST /api/v1/nodes/register and records what it got.
func controlPlane(t *testing.T, status int, cpKey string, got *map[string]any, hits *int) *httptest.Server {
	return httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		*hits++
		if r.Method != "POST" || r.URL.Path != "/api/v1/nodes/register" {
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
		}
		if r.Header.Get("Authorization") != "" {
			t.Error("register must be sent without bearer")
		}
		json.NewDecoder(r.Body).Decode(got)
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(status)
		if status != 201 {
			w.Write([]byte(`{"code":"jointoken.used"}`))
			return
		}
		json.NewEncoder(w).Encode(map[string]any{
			"nodeId": "01J0000000000000000000NODE", "name": "worker-1", "roles": []string{"web"},
			"wireguard": map[string]any{
				"address": "10.77.0.5/32", "peerPublicKey": "cpwg=", "endpoint": "cp.example.com:51820",
				"allowedIps": []string{"10.77.0.0/24"}, "keepaliveSeconds": 25,
			},
			"controlPlanePublicKey": cpKey, "nexusdListen": "10.77.0.5:7701",
		})
	}))
}

func opts(t *testing.T, url string) JoinOptions {
	dir := t.TempDir()
	return JoinOptions{
		ControlPlane: url, Token: "nxjt_secret-token", StateDir: filepath.Join(dir, "state"),
		TrustedKeys: filepath.Join(dir, "etc", "trusted-keys.pem"), InsecureDev: true,
	}
}

func TestJoinHappyPath(t *testing.T) {
	var got map[string]any
	hits := 0
	cpKey := cpKeyPEM(t)
	srv := controlPlane(t, 201, cpKey, &got, &hits)
	srv.Start()
	defer srv.Close()

	o := opts(t, srv.URL)
	res, err := Join(context.Background(), o)
	if err != nil {
		t.Fatal(err)
	}
	if res.NodeID == "" || got["token"] != "nxjt_secret-token" {
		t.Fatalf("token not sent: %+v", got)
	}
	id, _ := EnsureIdentity(o.StateDir)
	if got["nexusdPublicKey"] != id.PublicKeyPEM || got["wireguardPublicKey"] != id.WireguardPublicKey {
		t.Fatalf("public keys not sent: %+v", got)
	}
	trusted, _ := os.ReadFile(o.TrustedKeys)
	if !bytes.Contains(trusted, []byte(strings.TrimSpace(cpKey))) {
		t.Fatalf("control plane key not trusted: %s", trusted)
	}
	j, err := LoadJoined(o.StateDir)
	if err != nil || j == nil || j.NodeID != "01J0000000000000000000NODE" || j.NexusdListen != "10.77.0.5:7701" {
		t.Fatalf("%+v %v", j, err)
	}
	st, _ := os.Stat(filepath.Join(o.StateDir, KeyFile))
	if st.Mode().Perm() != 0o600 {
		t.Fatalf("private key mode %v", st.Mode())
	}
	// the token must not be persisted
	_ = filepath.Walk(o.StateDir, func(p string, i os.FileInfo, _ error) error {
		if i != nil && !i.IsDir() {
			if b, _ := os.ReadFile(p); bytes.Contains(b, []byte("nxjt_secret-token")) {
				t.Errorf("token found in %s", p)
			}
		}
		return nil
	})
	// a second join is refused without calling the control plane
	before := hits
	if _, err := Join(context.Background(), o); err == nil || hits != before {
		t.Fatalf("second join must fail locally: %v", err)
	}
}

func TestJoinRefusesInsecureHTTP(t *testing.T) {
	var got map[string]any
	hits := 0
	srv := controlPlane(t, 201, cpKeyPEM(t), &got, &hits)
	srv.Start()
	defer srv.Close()
	o := opts(t, srv.URL)
	o.InsecureDev = false
	_, err := Join(context.Background(), o)
	if err == nil || !strings.Contains(err.Error(), "http://") {
		t.Fatalf("want refusal, got %v", err)
	}
	if hits != 0 {
		t.Fatal("no request may leave the node")
	}
	if _, err := os.Stat(o.StateDir); err == nil {
		t.Fatal("no keys should be generated before the URL check passes")
	}
}

func TestJoinOverTLS(t *testing.T) {
	var got map[string]any
	hits := 0
	srv := controlPlane(t, 201, cpKeyPEM(t), &got, &hits)
	srv.StartTLS()
	defer srv.Close()
	o := opts(t, srv.URL)
	o.InsecureDev = false
	o.Client = srv.Client()
	if _, err := Join(context.Background(), o); err != nil {
		t.Fatal(err)
	}
	// untrusted certificate (default client) fails
	o2 := opts(t, srv.URL)
	o2.InsecureDev = false
	if _, err := Join(context.Background(), o2); err == nil {
		t.Fatal("unknown CA must be rejected")
	}
}

func TestJoinRejectedToken(t *testing.T) {
	var got map[string]any
	hits := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(401)
		w.Write([]byte(`{"code":"jointoken.used"}`))
	}))
	defer srv.Close()
	_ = got
	_ = hits
	o := opts(t, srv.URL)
	_, err := Join(context.Background(), o)
	if err == nil || !strings.Contains(err.Error(), "jointoken.used") || strings.Contains(err.Error(), "nxjt_") {
		t.Fatalf("%v", err)
	}
	if _, err := os.Stat(o.TrustedKeys); err == nil {
		t.Fatal("no trust must be written on failure")
	}
	if j, _ := LoadJoined(o.StateDir); j != nil {
		t.Fatal("must not be joined")
	}
}

func TestJoinRejectsBadControlPlaneKey(t *testing.T) {
	var got map[string]any
	hits := 0
	srv := controlPlane(t, 201, "not a key", &got, &hits)
	srv.Start()
	defer srv.Close()
	o := opts(t, srv.URL)
	if _, err := Join(context.Background(), o); err == nil {
		t.Fatal("want error")
	}
	if _, err := os.Stat(o.TrustedKeys); err == nil {
		t.Fatal("nothing may be trusted")
	}
}
