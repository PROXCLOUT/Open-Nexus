package node

import (
	"crypto/ed25519"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

func TestIdentityIsAKeySetWithAFingerprint(t *testing.T) {
	dir := t.TempDir()
	// an old node still has WireGuard files: they are removed, nothing reads them any more
	for _, f := range []string{"wireguard.key", "wireguard.json"} {
		if err := os.WriteFile(filepath.Join(dir, f), []byte("x"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	id, err := EnsureIdentity(dir)
	if err != nil {
		t.Fatal(err)
	}
	if len(id.Keys) != 2 || id.Keys[0].Algorithm != pubkey.Ed25519 || id.Keys[1].Algorithm != pubkey.MLDSA65 || !strings.Contains(id.PublicKeyPEM, "PUBLIC KEY") {
		t.Fatalf("%+v", id)
	}
	if id.SetFP != pubkey.SetFingerprint(id.Keys) || len(id.Fingerprint()) != 64 {
		t.Fatal("fingerprint")
	}
	for _, f := range []string{"wireguard.key", "wireguard.json"} {
		if _, err := os.Stat(filepath.Join(dir, f)); !os.IsNotExist(err) {
			t.Errorf("%s still there", f)
		}
	}
	again, err := EnsureIdentity(dir)
	if err != nil || again.Fingerprint() != id.Fingerprint() {
		t.Fatal("identity must be stable")
	}
	if fi, _ := os.Stat(filepath.Join(dir, KeyFile)); fi.Mode().Perm() != 0o600 {
		t.Fatalf("node.key mode %v", fi.Mode())
	}
}

func TestIdentityRefusesAForeignPublicKeyFile(t *testing.T) {
	dir := t.TempDir()
	if _, err := EnsureIdentity(dir); err != nil {
		t.Fatal(err)
	}
	other := t.TempDir()
	if _, err := EnsureIdentity(other); err != nil {
		t.Fatal(err)
	}
	foreign, _ := os.ReadFile(filepath.Join(other, PubFile))
	os.WriteFile(filepath.Join(dir, PubFile), foreign, 0o644)
	if _, err := EnsureIdentity(dir); err == nil {
		t.Fatal("node.pub of another key accepted")
	}
	os.WriteFile(filepath.Join(dir, PubFile), append(foreign, []byte("junk")...), 0o644)
	if _, err := EnsureIdentity(dir); err == nil {
		t.Fatal("damaged node.pub accepted")
	}
}

func TestCertificateIsSelfSignedForTheIdentityKeyAndRenewedWithTheSameKey(t *testing.T) {
	dir := t.TempDir()
	now := time.Now()
	id, err := EnsureIdentity(dir)
	if err != nil {
		t.Fatal(err)
	}
	c1, err := Certificate(dir, now)
	if err != nil {
		t.Fatal(err)
	}
	leaf, _ := x509.ParseCertificate(c1.Certificate[0])
	if pk, ok := leaf.PublicKey.(ed25519.PublicKey); !ok || string(leaf.RawSubjectPublicKeyInfo) != string(id.Keys[0].DER) || !pk.Equal(c1.PrivateKey.(ed25519.PrivateKey).Public()) {
		t.Fatal("the certificate does not carry the identity key")
	}
	if err := leaf.CheckSignature(leaf.SignatureAlgorithm, leaf.RawTBSCertificate, leaf.Signature); err != nil {
		t.Fatalf("not self-signed: %v", err)
	}
	c2, _ := Certificate(dir, now.Add(24*time.Hour))
	if string(c1.Certificate[0]) != string(c2.Certificate[0]) {
		t.Fatal("a valid certificate must be reused")
	}
	c3, err := Certificate(dir, now.Add(2*365*24*time.Hour-10*24*time.Hour)) // less than 30 days left: renewed
	if err != nil || string(c3.Certificate[0]) == string(c1.Certificate[0]) {
		t.Fatalf("expected a renewed certificate: %v", err)
	}
	l3, _ := x509.ParseCertificate(c3.Certificate[0])
	if string(l3.RawSubjectPublicKeyInfo) != string(id.Keys[0].DER) {
		t.Fatal("renewal changed the key")
	}
	// a certificate of another key in node.crt is replaced, never served
	other := t.TempDir()
	oc, _ := Certificate(other, now)
	os.WriteFile(filepath.Join(dir, CertFile), pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: oc.Certificate[0]}), 0o644)
	c4, _ := Certificate(dir, now)
	l4, _ := x509.ParseCertificate(c4.Certificate[0])
	if string(l4.RawSubjectPublicKeyInfo) != string(id.Keys[0].DER) {
		t.Fatal("a foreign certificate was served")
	}
}

func TestInfoHasNoWireGuardAndShowsTheKeySet(t *testing.T) {
	dir := t.TempDir()
	info, err := Info(dir, "standalone")
	if err != nil {
		t.Fatal(err)
	}
	raw, _ := json.Marshal(info)
	if strings.Contains(strings.ToLower(string(raw)), "wireguard") {
		t.Fatalf("node.info still names WireGuard: %s", raw)
	}
	if len(info.Keys) != 2 || info.Keys[0] != info.PublicKey || len(info.Fingerprint) != 64 || info.APILevel != 1 || info.Joined || info.Active {
		t.Fatalf("%+v", info)
	}
}

func TestActivateAndDecommission(t *testing.T) {
	dir := t.TempDir()
	if _, err := Activate(dir, time.Now()); err == nil {
		t.Fatal("activation without join")
	}
	j, _ := json.Marshal(Joined{NodeID: "node_x", Name: "w", Roles: []string{"web"}, Address: "203.0.113.7:7701"})
	os.WriteFile(filepath.Join(dir, JoinedFile), j, 0o640)
	os.WriteFile(filepath.Join(dir, JoinProofFile), []byte("{}"), 0o600)
	os.WriteFile(filepath.Join(dir, PeerTLSFile), []byte("x"), 0o644)
	got, err := Activate(dir, time.Now())
	if err != nil || !got.Active || got.ActivatedAt == "" {
		t.Fatalf("%+v %v", got, err)
	}
	if _, err := os.Stat(filepath.Join(dir, JoinProofFile)); !os.IsNotExist(err) {
		t.Error("the join proof must go with the activation")
	}
	info, _ := Info(dir, "worker")
	if !info.Joined || !info.Active || info.NodeID != "node_x" {
		t.Fatalf("%+v", info)
	}
	if err := Decommission(dir, ""); err != nil {
		t.Fatal(err)
	}
	for _, f := range []string{JoinedFile, PeerTLSFile} {
		if _, err := os.Stat(filepath.Join(dir, f)); !os.IsNotExist(err) {
			t.Errorf("%s survived node.decommission", f)
		}
	}
	if _, err := os.Stat(filepath.Join(dir, KeyFile)); err != nil {
		t.Error("the identity must survive node.decommission")
	}
}
