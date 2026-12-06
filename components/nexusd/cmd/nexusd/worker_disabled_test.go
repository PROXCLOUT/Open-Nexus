package main

import "testing"

// MN-00: a worker never starts with the old plaintext listener.
func TestWorkerModeDoesNotStartWithoutMTLS(t *testing.T) {
	dir := t.TempDir()
	err := serve([]string{"--mode", "worker", "--listen", "127.0.0.1:0", "--state-dir", dir, "--trusted-keys", dir + "/k.pem"})
	if err != errMultiNodeDisabled {
		t.Fatalf("got %v", err)
	}
}
