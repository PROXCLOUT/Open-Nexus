package cli

import (
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
)

// Config is persisted in ~/.config/nexus/config.json (mode 0600).
type Config struct {
	Server string `json:"server,omitempty"`
	Token  string `json:"token,omitempty"`
}

// configPath honours XDG_CONFIG_HOME and falls back to ~/.config.
func (a *App) configPath() (string, error) {
	if x := a.Getenv("XDG_CONFIG_HOME"); x != "" {
		return filepath.Join(x, "nexus", "config.json"), nil
	}
	home := a.Getenv("HOME")
	if home == "" {
		h, err := os.UserHomeDir()
		if err != nil {
			return "", err
		}
		home = h
	}
	return filepath.Join(home, ".config", "nexus", "config.json"), nil
}

func (a *App) loadConfig() (Config, error) {
	var c Config
	p, err := a.configPath()
	if err != nil {
		return c, err
	}
	b, err := os.ReadFile(p)
	if errors.Is(err, fs.ErrNotExist) {
		return c, nil
	}
	if err != nil {
		return c, err
	}
	if err := json.Unmarshal(b, &c); err != nil {
		return c, err
	}
	return c, nil
}

// saveConfig writes atomically with mode 0600 (the file holds a bearer token).
func (a *App) saveConfig(c Config) error {
	p, err := a.configPath()
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(p), 0o700); err != nil {
		return err
	}
	b, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(p), ".config-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if err := tmp.Chmod(0o600); err != nil {
		tmp.Close()
		return err
	}
	if _, err := tmp.Write(append(b, '\n')); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), p)
}

// effective returns server and token: flag > environment > config file.
func (a *App) effective() (server, token string) {
	server, token = a.cfg.Server, a.cfg.Token
	if v := a.Getenv("NEXUS_SERVER"); v != "" {
		server = v
	}
	if v := a.Getenv("NEXUS_TOKEN"); v != "" {
		token = v
	}
	if a.opts.server != "" {
		server = a.opts.server
	}
	if a.tokenOverride != "" {
		token = a.tokenOverride
	}
	return server, token
}
