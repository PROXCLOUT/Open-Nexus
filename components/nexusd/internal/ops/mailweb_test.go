package ops

import (
	"strings"
	"testing"
)

func TestMailWebmailSetValidation(t *testing.T) {
	ok := `{"enabled":true,"hostname":"webmail.host.example","calendar":true,"contacts":true,"productName":"Post","logoUrl":"https://host.example/l.png"}`
	if _, e := Specs["mail.webmail.set"].Decode([]byte(ok)); e != nil {
		t.Fatal(e)
	}
	for name, raw := range map[string]string{
		"hostname with space":  `{"enabled":true,"hostname":"web mail.example","calendar":true,"contacts":true,"productName":"P","logoUrl":null}`,
		"hostname upper":       `{"enabled":true,"hostname":"Webmail.Example","calendar":true,"contacts":true,"productName":"P","logoUrl":null}`,
		"empty product":        `{"enabled":true,"hostname":null,"calendar":true,"contacts":true,"productName":"","logoUrl":null}`,
		"long product":         `{"enabled":true,"hostname":null,"calendar":true,"contacts":true,"productName":"` + strings.Repeat("x", 41) + `","logoUrl":null}`,
		"html product":         `{"enabled":true,"hostname":null,"calendar":true,"contacts":true,"productName":"<b>x</b>","logoUrl":null}`,
		"control char product": `{"enabled":true,"hostname":null,"calendar":true,"contacts":true,"productName":"a\nb","logoUrl":null}`,
		"http logo":            `{"enabled":true,"hostname":null,"calendar":true,"contacts":true,"productName":"P","logoUrl":"http://host.example/l.png"}`,
		"logo with quote":      `{"enabled":true,"hostname":null,"calendar":true,"contacts":true,"productName":"P","logoUrl":"https://host.example/l\".png"}`,
		"unknown field":        `{"enabled":true,"hostname":null,"calendar":true,"contacts":true,"productName":"P","logoUrl":null,"shell":"id"}`,
	} {
		if _, e := Specs["mail.webmail.set"].Decode([]byte(raw)); e == nil || (e.Code != CodeArgsInvalid && e.Code != CodeOpInvalid) {
			t.Errorf("%s: must be rejected, got %v", name, e)
		}
	}
}

func TestMailWebmailLoginSetValidation(t *testing.T) {
	hash := strings.Repeat("ab", 32)
	good := `{"tokenHash":"` + hash + `","address":"info@alpha.example","expiresInSeconds":120}`
	if _, e := Specs["mail.webmail.login.set"].Decode([]byte(good)); e != nil {
		t.Fatal(e)
	}
	for name, raw := range map[string]string{
		"token instead of hash": `{"tokenHash":"` + strings.Repeat("A", 43) + `","address":"info@alpha.example","expiresInSeconds":120}`,
		"upper hex":             `{"tokenHash":"` + strings.ToUpper(hash) + `","address":"info@alpha.example","expiresInSeconds":120}`,
		"address with newline":  `{"tokenHash":"` + hash + `","address":"info@alpha.example\nBcc: x@y.z","expiresInSeconds":120}`,
		"not an address":        `{"tokenHash":"` + hash + `","address":"info","expiresInSeconds":120}`,
		"too short lifetime":    `{"tokenHash":"` + hash + `","address":"info@alpha.example","expiresInSeconds":5}`,
		"too long lifetime":     `{"tokenHash":"` + hash + `","address":"info@alpha.example","expiresInSeconds":3600}`,
		"a password field":      `{"tokenHash":"` + hash + `","address":"info@alpha.example","expiresInSeconds":120,"password":"x"}`,
	} {
		if _, e := Specs["mail.webmail.login.set"].Decode([]byte(raw)); e == nil || (e.Code != CodeArgsInvalid && e.Code != CodeOpInvalid) {
			t.Errorf("%s: must be rejected, got %v", name, e)
		}
	}
}
