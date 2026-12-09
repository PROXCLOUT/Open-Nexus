package main

import (
	"errors"
	"os"
	"path/filepath"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/hostexec"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/installer"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
)

// HP-08: with release-mldsa.pub next to release.pub, update-run needs SHA256SUMS.mldsa.sig too; without it nothing runs.
func TestUpdateRunHybridReleaseKey(t *testing.T) {
	sk, err := pqsig.GenerateKey()
	if err != nil {
		t.Fatal(err)
	}
	pubPEM, _ := pqsig.MarshalPublicKeyPEM(sk.PublicKey())
	other, _ := pqsig.GenerateKey()
	setup := func(t *testing.T) *urEnv {
		e := newUREnv(t, "1.3.0")
		if err := os.WriteFile(installer.PQPubKeyPathFor(e.pub), pubPEM, 0o600); err != nil {
			t.Fatal(err)
		}
		return e
	}
	sums := func(e *urEnv) []byte { b, _ := os.ReadFile(filepath.Join(e.stage, "SHA256SUMS")); return b }

	e := setup(t)
	if err := e.run("1.3.0"); err == nil || len(e.r.scripts) != 0 {
		t.Fatalf("missing ML-DSA signature: %v", err)
	}

	e = setup(t)
	bad, _ := pqsig.Sign(other, sums(e))
	e.put(installer.PQSigName, string(bad))
	if err := e.run("1.3.0"); !errors.Is(err, hostexec.ErrVerify) || len(e.r.scripts) != 0 {
		t.Fatalf("ML-DSA signature of another key: %v", err)
	}

	e = setup(t)
	good, _ := pqsig.Sign(sk, sums(e))
	e.put(installer.PQSigName, string(good))
	if err := e.run("1.3.0"); err != nil || len(e.r.scripts) != 1 {
		t.Fatalf("both signatures valid: %v", err)
	}

	// a damaged key file is an error, never a quiet fall back to Ed25519 only
	e = setup(t)
	if err := os.WriteFile(installer.PQPubKeyPathFor(e.pub), []byte("garbage"), 0o600); err != nil {
		t.Fatal(err)
	}
	e.put(installer.PQSigName, string(good))
	if err := e.run("1.3.0"); err == nil || len(e.r.scripts) != 0 {
		t.Fatalf("damaged ML-DSA key accepted: %v", err)
	}
}
