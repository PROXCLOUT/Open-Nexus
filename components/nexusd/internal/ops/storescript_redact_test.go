package ops

import (
	"encoding/base64"
	"encoding/hex"
	"net/url"
	"strings"
	"testing"
)

// Checkpoint 2 (ST-08): the usual encodings of a secret and the header forms tools print are redacted too.
func TestRedactCoversEncodingsOfASecret(t *testing.T) {
	secret := "ghp_s3cr3t/Value+with=chars"
	basic := base64.StdEncoding.EncodeToString([]byte("x-access-token:" + secret))
	out, _ := Redact(strings.Join([]string{
		"plain " + secret,
		"b64 " + base64.StdEncoding.EncodeToString([]byte(secret)),
		"b64url " + base64.RawURLEncoding.EncodeToString([]byte(secret)),
		"hex " + hex.EncodeToString([]byte(secret)),
		"query https://example.org/?t=" + url.QueryEscape(secret),
		"> Authorization: Basic " + basic,
		"fatal: unable to access 'https://x-access-token:" + url.PathEscape(secret) + "@github.com/acme/app.git/'",
		"Admin password: Welcome-123", // printed on purpose: stays
	}, "\n"), []string{secret})
	for _, leak := range []string{secret, base64.StdEncoding.EncodeToString([]byte(secret)), base64.RawURLEncoding.EncodeToString([]byte(secret)), hex.EncodeToString([]byte(secret)), url.QueryEscape(secret), basic, "x-access-token:"} {
		if strings.Contains(out, leak) {
			t.Fatalf("output still holds %q:\n%s", leak, out)
		}
	}
	if !strings.Contains(out, "Admin password: Welcome-123") || !strings.Contains(out, "https://***@github.com/acme/app.git") {
		t.Fatalf("redaction took too much or too little:\n%s", out)
	}
	// a short secret has no encoded forms that could hit ordinary text
	if out, _ := Redact("abc 616263 YWJj", []string{"abc"}); out != "*** 616263 YWJj" {
		t.Fatalf("short secret: %q", out)
	}
}
