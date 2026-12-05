package main

import (
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/api"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/eventlog"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/imageapproval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// imagesCmd manages the node's own list of approved container images (ADR-0028, BC-04): a console command run by root on the
// host, never an operation and never reachable through the control plane (the daemon only reads the list, and its systemd unit
// cannot write /etc/opennexus).
//
//	sudo nexusd images approve registry.gitlab.com/crafty-controller/crafty-4@sha256:<digest> [--comment TEXT]
//	sudo nexusd images revoke  registry.gitlab.com/crafty-controller/crafty-4@sha256:<digest>
//	nexusd images list
func imagesCmd(args []string) error {
	return runImagesCmd(args, os.Stdout, os.Geteuid())
}

func runImagesCmd(args []string, out io.Writer, euid int) error {
	if len(args) == 0 {
		return errors.New("images: approve | revoke | list")
	}
	fs := flag.NewFlagSet("images "+args[0], flag.ContinueOnError)
	file := fs.String("file", env("NEXUSD_APPROVED_IMAGES", imageapproval.DefaultPath), "list of approved images")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory (event log)")
	comment := fs.String("comment", "", "note for the list (who or why)")
	asUID := fs.Int("owner-uid", 0, "uid that must own the list (0 = root; only other values for development and tests)")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	positional := fs.Args()
	if len(positional) > 1 { // flags may also follow the image: `nexusd images approve KEY --comment TEXT`
		if err := fs.Parse(positional[1:]); err != nil {
			return err
		}
		positional = append(positional[:1], fs.Args()...)
	}
	pol := imageapproval.Policy{UID: *asUID}
	switch args[0] {
	case "list":
		l := imageapproval.Load(*file, pol)
		fmt.Fprintf(out, "list: %s\nstate: %s\n", *file, l.State)
		if l.Err != nil {
			fmt.Fprintf(out, "problem: %v\n", l.Err)
		}
		for _, e := range l.Entries {
			fmt.Fprintf(out, "%s\t%s\n", e.Image, e.Comment)
		}
		return nil
	case "approve", "revoke":
		if len(positional) != 1 {
			return fmt.Errorf("images %s: exactly one registry/name@sha256:<digest>", args[0])
		}
		if euid != pol.UID {
			return fmt.Errorf("images %s must run as uid %d (use sudo): the list is the node's own trust anchor", args[0], pol.UID)
		}
		key, err := imageapproval.ParseKey(positional[0])
		if err != nil {
			return fmt.Errorf("images %s: %w", args[0], err)
		}
		name, _, _ := strings.Cut(key, "@")
		host, _, _ := strings.Cut(name, "/")
		if !ops.RegistryAllowed(host, ops.DefaultRegistryAllowlist) {
			return fmt.Errorf("images %s: registry %q is not on the allowlist of nexusd (%s)", args[0], host, strings.Join(ops.DefaultRegistryAllowlist, ", "))
		}
		who := os.Getenv("SUDO_USER")
		changed, err := editList(*file, pol, key, args[0] == "approve", *comment, who, time.Now().UTC())
		if err != nil {
			return err
		}
		verb := map[string]string{"approve": "approved", "revoke": "revoked"}[args[0]]
		if !changed {
			fmt.Fprintf(out, "nothing to do: %s is already %s\n", key, map[string]string{"approve": "approved", "revoke": "absent"}[args[0]])
			return nil
		}
		fmt.Fprintf(out, "%s %s\n", verb, key)
		if args[0] == "revoke" {
			fmt.Fprintln(out, "a running service of this image stops within five minutes, at the latest at the next start of nexusd")
		}
		if err := recordImageEvent(*stateDir, "nexusd.image."+verb, key, who); err != nil {
			slog.Warn("the list was changed but the event could not be written", "err", err)
		}
		return nil
	}
	return fmt.Errorf("images: unknown subcommand %q", args[0])
}

// editList adds or removes one key. The existing file must pass the same checks nexusd applies (a list that nexusd would refuse is
// not edited silently); a missing file is created, owner root (the caller's uid), mode 0644, in a directory that is 0755.
// The write is atomic (temporary file, fsync, rename).
func editList(path string, pol imageapproval.Policy, key string, add bool, comment, who string, now time.Time) (bool, error) {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return false, err
	}
	cur := imageapproval.Load(path, pol)
	if cur.State == imageapproval.StateInsecure {
		return false, fmt.Errorf("%s cannot be used as it is (%v): fix owner and mode (root:root, 0644, directory not writable by others) and run it again", path, cur.Err)
	}
	entries := map[string]string{}
	for _, e := range cur.Entries {
		entries[e.Image] = e.Comment
	}
	_, present := entries[key]
	if add == present {
		return false, nil
	}
	if add {
		note := strings.TrimSpace(strings.NewReplacer("\n", " ", "\r", " ", "#", " ").Replace(comment))
		if note == "" {
			note = "approved " + now.Format("2006-01-02")
			if who != "" {
				note += " by " + who
			}
		}
		entries[key] = note
	} else {
		delete(entries, key)
	}
	var keys []string
	for k := range entries {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	var b strings.Builder
	b.WriteString("# OpenNexus: approved container images of THIS node (nexusd images approve|revoke). Root only; nexusd only reads it.\n")
	for _, k := range keys {
		fmt.Fprintf(&b, "%s # %s\n", k, entries[k])
	}
	tmp, err := os.CreateTemp(dir, ".approved-images-*")
	if err != nil {
		return false, err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.WriteString(b.String()); err != nil {
		tmp.Close()
		return false, err
	}
	if err := tmp.Chmod(0o644); err != nil {
		tmp.Close()
		return false, err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return false, err
	}
	if err := tmp.Close(); err != nil {
		return false, err
	}
	return true, os.Rename(tmp.Name(), path)
}

func recordImageEvent(stateDir, action, key, who string) error {
	l, err := eventlog.Open(filepath.Join(stateDir, api.EventLogFile), func() string { return node.ID(stateDir) })
	if err != nil {
		return err
	}
	meta := map[string]any{"image": key}
	if who != "" {
		meta["operator"] = who
	}
	_, err = l.Append(eventlog.Event{Severity: "warning", Category: "security", Action: action, Result: "success", Actor: eventlog.Actor{Type: "system", ID: "console"}, Metadata: meta})
	return err
}
