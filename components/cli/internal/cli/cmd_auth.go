package cli

import (
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"strings"
)

type loginResult struct {
	Token       string   `json:"token"`
	ExpiresAt   string   `json:"expiresAt"`
	MfaRequired bool     `json:"mfaRequired"`
	ChallengeID string   `json:"challengeId"`
	Methods     []string `json:"methods"`
}

func contains(l []string, s string) bool {
	for _, x := range l {
		if x == s {
			return true
		}
	}
	return false
}

func cmdLogin(a *App, args []string) error {
	fs, g := a.newFlags("login")
	email := fs.String("email", "", "")
	tokenStdin := fs.Bool("token-stdin", false, "")
	method := fs.String("mfa-method", "totp", "")
	code := fs.String("code", "", "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "login [--server URL] [--email E] [--password-stdin | --token-stdin] [--mfa-method totp|recovery] [--code C]"); err != nil {
		return err
	}
	server, _ := a.effective()
	if server == "" {
		return usageErr(a.T("err.no_server"))
	}
	if *tokenStdin {
		return loginWithToken(a, server)
	}
	if *email == "" {
		if a.opts.passwordStdin {
			return usageErr(a.T("err.email_required"))
		}
		fmt.Fprint(a.Stderr, a.T("login.email")+" ")
		if *email, err = readLine(a.reader()); err != nil {
			return err
		}
	}
	*email = strings.TrimSpace(*email)
	var pw string
	if a.opts.passwordStdin {
		pw, err = readLine(a.reader())
	} else {
		fmt.Fprint(a.Stderr, a.T("login.password")+" ")
		pw, err = a.readPassword()
	}
	if err != nil {
		return err
	}
	var res loginResult
	// no stale token on the login request
	saved := a.cfg
	a.cfg.Token = ""
	_, _, err = a.call(http.MethodPost, "/auth/login", map[string]string{"email": *email, "password": pw}, &res)
	a.cfg = saved
	if err != nil {
		return err
	}
	if res.MfaRequired {
		if res, err = a.completeMfa(res, *method, *code); err != nil {
			return err
		}
	}
	if res.Token == "" {
		return errors.New(a.T("err.bad_response"))
	}
	if err := a.saveConfig(Config{Server: server, Token: res.Token}); err != nil {
		return err
	}
	fmt.Fprintln(a.Stdout, a.T("login.ok", "email", *email, "server", server))
	if res.ExpiresAt != "" {
		fmt.Fprintln(a.Stdout, a.T("login.expires", "at", when(res.ExpiresAt)))
	}
	fmt.Fprintln(a.Stderr, a.T("login.tokens_hint"))
	return nil
}

// completeMfa answers the MFA challenge with a TOTP or recovery code. Passkeys
// need a browser (WebAuthn), so they are refused with a pointer to tokens.
func (a *App) completeMfa(ch loginResult, method, code string) (loginResult, error) {
	if method != "totp" && method != "recovery" {
		return ch, usageErr(a.T("err.mfa_method", "method", method))
	}
	if !contains(ch.Methods, method) {
		if contains(ch.Methods, "passkey") && !contains(ch.Methods, "totp") && !contains(ch.Methods, "recovery") {
			return ch, usageErr(a.T("err.mfa_passkey_only"))
		}
		return ch, usageErr(a.T("err.mfa_method_unavailable", "method", method, "methods", strings.Join(ch.Methods, ", ")))
	}
	attempts := 1
	if a.StdinTTY() {
		attempts = 3
	}
	var lastErr error
	for i := 0; i < attempts; i++ {
		c := code
		if c == "" || i > 0 {
			fmt.Fprint(a.Stderr, a.T("login.mfa_"+method)+" ")
			var err error
			if c, err = readLine(a.reader()); err != nil {
				return ch, err
			}
		}
		var res loginResult
		_, _, err := a.call(http.MethodPost, "/auth/mfa/verify", map[string]any{
			"challengeId": ch.ChallengeID, "method": method, "code": strings.TrimSpace(c),
		}, &res)
		if err == nil {
			return res, nil
		}
		lastErr = err
		var pe *APIError
		if !errors.As(err, &pe) || pe.Code != "mfa.invalid_code" {
			break
		}
	}
	return ch, lastErr
}

// loginWithToken stores a personal API token (recommended for scripts).
func loginWithToken(a *App, server string) error {
	tok, err := readLine(a.reader())
	if err != nil {
		return err
	}
	tok = strings.TrimSpace(tok)
	if tok == "" {
		return usageErr(a.T("err.token_empty"))
	}
	var me Me
	// the token read from stdin must win over NEXUS_TOKEN for the check
	a.tokenOverride = tok
	_, err = a.get("/me", &me)
	a.tokenOverride = ""
	if err != nil {
		return err
	}
	if err := a.saveConfig(Config{Server: server, Token: tok}); err != nil {
		return err
	}
	fmt.Fprintln(a.Stdout, a.T("login.ok", "email", me.Email, "server", server))
	return nil
}

// readPassword reads without echo on a terminal; elsewhere it reads a line.
func (a *App) readPassword() (string, error) {
	if a.ReadSecret != nil {
		return a.ReadSecret()
	}
	if f, ok := a.Stdin.(*os.File); ok && a.StdinTTY() {
		var line string
		var rerr error
		called := false
		err := withoutEcho(f.Fd(), func() error {
			called = true
			line, rerr = readLine(a.reader())
			return nil
		})
		fmt.Fprintln(a.Stderr)
		if called {
			return line, rerr
		}
		_ = err
		fmt.Fprintln(a.Stderr, a.T("login.visible_warning"))
	}
	return readLine(a.reader())
}

func cmdLogout(a *App, args []string) error {
	fs, g := a.newFlags("logout")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "logout"); err != nil {
		return err
	}
	server, token := a.effective()
	if server != "" && token != "" {
		if _, _, err := a.call(http.MethodPost, "/auth/logout", nil, nil); err != nil && !isAPIStatus(err, http.StatusUnauthorized) {
			fmt.Fprintln(a.Stderr, a.T("logout.remote_failed", "error", err.Error()))
		}
	}
	if a.cfg.Token != "" {
		c := a.cfg
		c.Token = ""
		if err := a.saveConfig(c); err != nil {
			return err
		}
	}
	fmt.Fprintln(a.Stdout, a.T("logout.ok"))
	return nil
}

func cmdWhoami(a *App, args []string) error {
	fs, g := a.newFlags("whoami")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "whoami"); err != nil {
		return err
	}
	var me Me
	raw, err := a.get("/me", &me)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	roles := make([]string, 0, len(me.Memberships))
	for _, m := range me.Memberships {
		scope := m.Name
		if scope == "" {
			scope = m.ID
		}
		if m.Scope == "platform" || scope == "" {
			scope = a.T("val.platform")
		}
		roles = append(roles, m.Role+" ("+scope+")")
	}
	server, _ := a.effective()
	a.kv(
		[2]string{"email", me.Email},
		[2]string{"name", me.Name},
		[2]string{"locale", me.Locale},
		[2]string{"roles", strings.Join(roles, ", ")},
		[2]string{"mfa", yesNo(a, me.Security.MfaEnabled)},
		[2]string{"capabilities", strings.Join(me.Capabilities, ", ")},
		[2]string{"server", server},
	)
	return nil
}

// ---- tokens ----

func cmdTokens(a *App, args []string) error {
	s, rest := sub(args)
	switch s {
	case "list", "":
		return tokensList(a, rest)
	case "create":
		return tokensCreate(a, rest)
	case "revoke":
		return tokensRevoke(a, rest)
	}
	return usageErr("usage: nexus tokens list|create|revoke")
}

func tokensList(a *App, args []string) error {
	fs, g := a.newFlags("tokens list")
	lf := addListFlags(fs)
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "tokens list"); err != nil {
		return err
	}
	return runList(a, "/me/tokens", nil, lf, []string{"id", "name", "prefix", "status", "expires", "last_used"},
		func(t APIToken) []string {
			return []string{t.ID, t.Name, t.Prefix, t.Status, when(t.ExpiresAt), when(t.LastUsedAt)}
		})
}

func tokensCreate(a *App, args []string) error {
	fs, g := a.newFlags("tokens create")
	caps := fs.String("cap", "", "")
	days := fs.Int("expires-days", 0, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "tokens create <name> --cap a,b [--subscription S [--project P]] [--expires-days N]"); err != nil {
		return err
	}
	var list []string
	for _, c := range strings.Split(*caps, ",") {
		if c = strings.TrimSpace(c); c != "" {
			list = append(list, c)
		}
	}
	if len(list) == 0 {
		return usageErr(a.T("err.cap_required"))
	}
	body := map[string]any{"name": pos[0], "capabilities": list}
	if a.opts.subscription != "" {
		s, err := a.resolveSubscription(a.opts.subscription)
		if err != nil {
			return err
		}
		body["subscriptionId"] = s.ID
	}
	if a.opts.project != "" {
		if a.opts.subscription == "" {
			return usageErr(a.T("err.project_needs_subscription"))
		}
		p, err := a.resolveProject(a.opts.project)
		if err != nil {
			return err
		}
		body["projectId"] = p.ID
	}
	if *days > 0 {
		body["expiresInDays"] = *days
	}
	var tok APIToken
	raw, _, err := a.call(http.MethodPost, "/me/tokens", body, &tok)
	if err != nil {
		return err
	}
	if a.opts.json {
		a.emitJSON(raw)
		return nil
	}
	fmt.Fprintln(a.Stderr, a.T("tokens.shown_once"))
	fmt.Fprintln(a.Stdout, clean(tok.Token))
	fmt.Fprintln(a.Stderr, a.T("tokens.created", "id", tok.ID, "at", when(tok.ExpiresAt)))
	return nil
}

func tokensRevoke(a *App, args []string) error {
	fs, g := a.newFlags("tokens revoke")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "tokens revoke <id|name>"); err != nil {
		return err
	}
	t, err := a.resolveToken(pos[0])
	if err != nil {
		return err
	}
	// protective action: takes effect immediately, no plan
	if _, _, err := a.call(http.MethodDelete, "/me/tokens/"+url.PathEscape(t.ID), nil, nil); err != nil {
		return err
	}
	if !a.opts.json {
		fmt.Fprintln(a.Stdout, a.T("tokens.revoked", "id", t.ID))
	}
	return nil
}
