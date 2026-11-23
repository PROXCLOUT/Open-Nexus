package cli

import (
	"errors"
	"fmt"
	"net/http"
	"os"
	"strings"
)

func cmdLogin(a *App, args []string) error {
	fs, g := a.newFlags("login")
	email := fs.String("email", "", "")
	pwStdin := fs.Bool("password-stdin", false, "")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 0, 0, "login [--server URL] [--email E] [--password-stdin]"); err != nil {
		return err
	}
	server, _ := a.effective()
	if server == "" {
		return usageErr(a.T("err.no_server"))
	}
	if *email == "" {
		if *pwStdin {
			return usageErr(a.T("err.email_required"))
		}
		fmt.Fprint(a.Stderr, a.T("login.email")+" ")
		if *email, err = readLine(a.reader()); err != nil {
			return err
		}
	}
	var pw string
	if *pwStdin {
		pw, err = readLine(a.reader())
	} else {
		fmt.Fprint(a.Stderr, a.T("login.password")+" ")
		pw, err = a.readPassword()
	}
	if err != nil {
		return err
	}
	var res struct {
		Token     string `json:"token"`
		ExpiresAt string `json:"expiresAt"`
	}
	// no stale token on the login request
	saved := a.cfg
	a.cfg.Token = ""
	_, _, err = a.call(http.MethodPost, "/auth/login", map[string]string{"email": strings.TrimSpace(*email), "password": pw}, &res)
	a.cfg = saved
	if err != nil {
		return err
	}
	if res.Token == "" {
		return errors.New(a.T("err.bad_response"))
	}
	if err := a.saveConfig(Config{Server: server, Token: res.Token}); err != nil {
		return err
	}
	fmt.Fprintln(a.Stdout, a.T("login.ok", "email", strings.TrimSpace(*email), "server", server))
	if res.ExpiresAt != "" {
		fmt.Fprintln(a.Stdout, a.T("login.expires", "at", when(res.ExpiresAt)))
	}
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
		scope := m.ProjectID
		if scope == "" {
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
		[2]string{"capabilities", strings.Join(me.Capabilities, ", ")},
		[2]string{"server", server},
	)
	return nil
}
