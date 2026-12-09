package approvepage

import (
	"crypto/ed25519"
	"encoding/base64"
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// HP-08: with an ML-DSA-65 key in the trusted set the ticket needs its third part; a classical set ignores it.
func TestVerifyTicketHybrid(t *testing.T) {
	sk, err := pqsig.GenerateKey()
	if err != nil {
		t.Fatal(err)
	}
	mk, _ := pqsig.PublicKey(sk)
	hybrid, err := pqsig.NewVerifierFrom([]ed25519.PublicKey{testPub}, []pubkey.Key{mk})
	if err != nil {
		t.Fatal(err)
	}
	classic, _ := pqsig.NewVerifierFrom([]ed25519.PublicKey{testPub}, nil)
	aud := "https://approve.example.com"
	edOnly := mintWith(testPriv, approveClaims())
	payload, _, _ := strings.Cut(edOnly, ".")
	pq, _ := pqsig.Sign(sk, []byte(TicketDomain+payload))
	both := edOnly + "." + base64.RawURLEncoding.EncodeToString(pq)
	if len(both) > MaxTicketBytes {
		t.Fatalf("hybrid ticket %d bytes exceeds the limit", len(both))
	}
	now := time.Now()
	if _, err := VerifyTicket(both, hybrid, aud, now); err != nil {
		t.Fatalf("hybrid ticket: %v", err)
	}
	if _, err := VerifyTicket(edOnly, hybrid, aud, now); !errors.Is(err, ErrTicketInvalid) {
		t.Fatalf("ticket without ML-DSA part accepted by a hybrid set: %v", err)
	}
	if _, err := VerifyTicket(edOnly+".", hybrid, aud, now); !errors.Is(err, ErrTicketInvalid) {
		t.Fatalf("empty ML-DSA part accepted: %v", err)
	}
	otherPQ, _ := pqsig.Sign(sk, []byte("other"))
	if _, err := VerifyTicket(edOnly+"."+base64.RawURLEncoding.EncodeToString(otherPQ), hybrid, aud, now); !errors.Is(err, ErrTicketInvalid) {
		t.Fatalf("foreign ML-DSA signature accepted: %v", err)
	}
	if _, err := VerifyTicket(both+".x", hybrid, aud, now); !errors.Is(err, ErrTicketInvalid) {
		t.Fatalf("four parts accepted: %v", err)
	}
	if _, err := VerifyTicket(both, classic, aud, now); err != nil {
		t.Fatalf("classical set must accept a hybrid ticket: %v", err)
	}
	if _, err := VerifyTicket(both, nil, aud, now); err == nil {
		t.Fatal("nil key set accepted")
	}
}
