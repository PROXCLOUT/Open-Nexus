package ticket

import (
	"testing"
	"time"
)

func TestTicketWorksOnceForItsKindOnly(t *testing.T) {
	s := New()
	tk, exp, ok := s.Issue("download", "data")
	if !ok || len(tk) < 40 || exp.Before(time.Now()) {
		t.Fatalf("%q %v %v", tk, exp, ok)
	}
	if v, ok := s.Redeem("download", tk); !ok || v != "data" {
		t.Fatalf("%v %v", v, ok)
	}
	if _, ok := s.Redeem("download", tk); ok {
		t.Error("second use")
	}
	other, _, _ := s.Issue("terminal", 1)
	if _, ok := s.Redeem("download", other); ok {
		t.Error("wrong kind")
	}
	if _, ok := s.Redeem("terminal", other); ok {
		t.Error("a wrong-kind attempt burns the ticket")
	}
}

func TestTicketExpiresAndTheStoreIsBounded(t *testing.T) {
	s := New()
	now := time.Now()
	s.SetClock(func() time.Time { return now })
	tk, _, _ := s.Issue("upload", 1)
	now = now.Add(TTL + time.Second)
	if _, ok := s.Redeem("upload", tk); ok {
		t.Error("expired")
	}
	for i := 0; i < maxOpen; i++ {
		if _, _, ok := s.Issue("x", i); !ok {
			t.Fatalf("issue %d refused", i)
		}
	}
	if _, _, ok := s.Issue("x", 0); ok {
		t.Error("too many open tickets must be refused")
	}
	now = now.Add(TTL + time.Second) // everything expired: room again
	if _, _, ok := s.Issue("x", 0); !ok {
		t.Error("expired tickets make room")
	}
}

func TestOnlyTheHashIsKept(t *testing.T) {
	s := New()
	tk, _, _ := s.Issue("terminal", nil)
	s.mu.Lock()
	defer s.mu.Unlock()
	for h := range s.m {
		if string(h[:]) == tk {
			t.Error("the ticket itself must not be a key")
		}
	}
}
