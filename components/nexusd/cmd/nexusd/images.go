package main

import (
	"bufio"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"net"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"
	"unicode"
	"unicode/utf8"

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
//	sudo nexusd images approve registry.gitlab.com/crafty-controller/crafty-4@sha256:<digest> [--comment TEXT] [--yes]
//	sudo nexusd images revoke  registry.gitlab.com/crafty-controller/crafty-4@sha256:<digest>
//	nexusd images list
func imagesCmd(args []string) error {
	return runImagesCmd(args, os.Stdin, os.Stdout, os.Geteuid())
}

// maxCommentLen limits the note of a list line (BC-27a): one line over 64 KiB makes nexusd refuse the WHOLE list, so the writer
// never produces a long one.
const maxCommentLen = 200

// nexusdState says whether the daemon runs, for the message after a revoke (BC-22c): something accepts a connection on the listen
// address of nexusd (the shell is not used: nexusd has no exec). A variable for the tests.
var nexusdState = func() string {
	listen := env("NEXUSD_LISTEN", "127.0.0.1:7701")
	for _, addr := range strings.Split(listen, ",") {
		addr = strings.TrimSpace(addr)
		network := "tcp"
		if p, ok := strings.CutPrefix(addr, "unix:"); ok {
			network, addr = "unix", p
		}
		if c, err := net.DialTimeout(network, addr, 2*time.Second); err == nil {
			c.Close()
			return "active"
		}
	}
	return "inactive"
}

// cleanText keeps printable characters only, folds line breaks and '#' (the comment mark) to blanks and trims.
func cleanText(s string) string {
	return strings.TrimSpace(strings.Map(func(r rune) rune {
		switch {
		case r == '#' || r == '\n' || r == '\r' || r == '\t':
			return ' '
		case r == utf8.RuneError || !unicode.IsPrint(r):
			return -1
		}
		return r
	}, s))
}

// cleanUser reduces SUDO_USER to what a login name may contain (BC-27b): it is an environment variable, set by whoever starts us.
func cleanUser(s string) string {
	var b strings.Builder
	for _, r := range s {
		if b.Len() >= 64 {
			break
		}
		if r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '.' || r == '_' || r == '-' {
			b.WriteRune(r)
		}
	}
	return b.String()
}

func runImagesCmd(args []string, in io.Reader, out io.Writer, euid int) error {
	if len(args) == 0 {
		return errors.New("images: approve | revoke | list")
	}
	fs := flag.NewFlagSet("images "+args[0], flag.ContinueOnError)
	file := fs.String("file", env("NEXUSD_APPROVED_IMAGES", imageapproval.DefaultPath), "list of approved images")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory (event log)")
	comment := fs.String("comment", "", "note for the list (who or why), up to 200 characters")
	yes := fs.Bool("yes", false, "approve without asking (scripts); the digest must have been compared with a second source first")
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
		who := cleanUser(os.Getenv("SUDO_USER"))
		if args[0] == "approve" {
			if n := utf8.RuneCountInString(cleanText(*comment)); n > maxCommentLen {
				return fmt.Errorf("images approve: the comment has %d characters, at most %d (a long line would make the whole list unusable)", n, maxCommentLen)
			}
			if !*yes {
				if err := confirmApprove(in, out, key); err != nil {
					return err
				}
			}
		}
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
			switch nexusdState() {
			case "active":
				fmt.Fprintln(out, "nexusd is running: a running service of this image is stopped by its next check, within five minutes")
			case "inactive":
				fmt.Fprintln(out, "WARNING: nexusd is NOT running (nothing answers on its listen address). Nothing stops a running service of this image until nexusd runs again (it checks at start and then every five minutes). Start nexusd, or stop the instance yourself (incus stop <instance>). Incus does not start services by itself after a reboot.")
			default:
				fmt.Fprintln(out, "could not find out whether nexusd is running. A running service of this image is stopped by nexusd's next check (every five minutes), but only if nexusd runs. Check: systemctl status nexusd")
			}
		}
		if args[0] == "approve" {
			fmt.Fprintln(out, "services that were stopped because this image was not approved are NOT started again by this: start them with workload.start (nexusd checks again)")
		}
		if err := recordImageEvent(*stateDir, "nexusd.image."+verb, key, who); err != nil {
			slog.Warn("the list was changed but the event could not be written", "err", err)
		}
		return nil
	}
	return fmt.Errorf("images: unknown subcommand %q", args[0])
}

// confirmApprove shows name and digest big and asks for the last eight characters of the digest (BC-23). The key usually comes
// from the panel (a command to copy): a compromised control plane can show any name and digest. Typing part of the digest forces the
// operator to look at it, and the text says where to compare it.
func confirmApprove(in io.Reader, out io.Writer, key string) error {
	name, digest, _ := strings.Cut(key, "@")
	hex := strings.TrimPrefix(digest, "sha256:")
	tail := hex[len(hex)-8:]
	fmt.Fprintf(out, "\nYOU ARE ABOUT TO ALLOW THIS IMAGE TO RUN ON THIS SERVER\n\n  name:   %s\n  digest: %s\n\n", name, digest)
	fmt.Fprintln(out, "The panel is NOT a trusted source for this: if it is compromised it shows a name and digest of its choosing.")
	fmt.Fprintln(out, "Compare the digest with a second source first: the registry's own web page, `skopeo inspect docker://"+name+":<tag>` run on")
	fmt.Fprintln(out, "another machine, or the vendor's release notes / your handbook.")
	fmt.Fprint(out, "\nTo confirm, type the last 8 characters of the digest shown above, or press Ctrl-C: ")
	line, err := bufio.NewReader(io.LimitReader(in, 1024)).ReadString('\n')
	if err != nil && line == "" {
		return errors.New("images approve: no confirmation (no terminal input); run it again interactively, or with --yes in a script after comparing the digest")
	}
	if strings.TrimSpace(line) != tail {
		return errors.New("images approve: the confirmation does not match the end of the digest; nothing was changed")
	}
	return nil
}

// lockList takes an exclusive lock on a lock file next to the list: two console runs at the same time would each read the old
// list and the second rename would drop the change of the first (BC-27c).
func lockList(dir string) (func(), error) { return lockFile(dir, ".approved-images.lock") }

// lockFile takes an exclusive lock on dir/name (shared by images and stacks approve).
func lockFile(dir, name string) (func(), error) {
	f, err := os.OpenFile(filepath.Join(dir, name), os.O_CREATE|os.O_RDWR|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		f.Close()
		return nil, err
	}
	return func() { syscall.Flock(int(f.Fd()), syscall.LOCK_UN); f.Close() }, nil
}

// editList adds or removes one key. The existing file must pass the same checks nexusd applies (a list that nexusd would refuse is
// not edited silently); a missing file is created, owner root (the caller's uid), mode 0644, in a directory that is 0755.
// The write is atomic and checked: exclusive lock, temporary file, fsync, read back with the loader of nexusd and compared with
// what was meant (BC-27e), rename, fsync of the directory (BC-27d).
func editList(path string, pol imageapproval.Policy, key string, add bool, comment, who string, now time.Time) (bool, error) {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return false, err
	}
	unlock, err := lockList(dir)
	if err != nil {
		return false, fmt.Errorf("cannot lock the list: %w", err)
	}
	defer unlock()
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
		note := cleanText(comment)
		if utf8.RuneCountInString(note) > maxCommentLen {
			return false, fmt.Errorf("the comment is longer than %d characters", maxCommentLen)
		}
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
	// what nexusd would read from this file must be exactly what was meant, or the old list stays
	chk := imageapproval.Load(tmp.Name(), pol)
	if chk.State != imageapproval.StateOK || len(chk.Entries) != len(entries) {
		return false, fmt.Errorf("the new list did not pass the check (state %s, %v); the old list is unchanged", chk.State, chk.Err)
	}
	for _, e := range chk.Entries {
		if c, ok := entries[e.Image]; !ok || c != e.Comment {
			return false, errors.New("the new list does not read back as intended; the old list is unchanged")
		}
	}
	if err := os.Rename(tmp.Name(), path); err != nil {
		return false, err
	}
	if d, err := os.Open(dir); err == nil {
		err = d.Sync()
		d.Close()
		if err != nil {
			return true, fmt.Errorf("the list was written but the directory could not be synced: %w", err)
		}
	}
	return true, nil
}

func recordImageEvent(stateDir, action, key, who string) error {
	return recordConsoleEvent(stateDir, action, map[string]any{"image": key}, who)
}

// recordConsoleEvent writes a security event of a console command (images, stacks) into the node's event log.
func recordConsoleEvent(stateDir, action string, meta map[string]any, who string) error {
	l, err := eventlog.Open(filepath.Join(stateDir, api.EventLogFile), func() string { return node.ID(stateDir) })
	if err != nil {
		return err
	}
	if who != "" {
		meta["operator"] = who
	}
	_, err = l.Append(eventlog.Event{Severity: "warning", Category: "security", Action: action, Result: "success", Actor: eventlog.Actor{Type: "system", ID: "console"}, Metadata: meta})
	return err
}
