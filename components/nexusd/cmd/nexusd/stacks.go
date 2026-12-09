package main

import (
	"bufio"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/rootfile"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/stackapprove"
)

// stacksCmd manages the node's own approval of operator compose stacks (ADR-0030 2.4): a console command run by root on the host,
// never an operation. It mirrors `nexusd images approve` (BC-04): the panel shows a command to copy, the operator runs it here.
//
//	sudo nexusd stacks approve st-<ulid> --repo ssh://git@github.com/<owner>/<repo>.git --ref refs/heads/main [--signers] [--comment TEXT] [--yes]
//	sudo nexusd stacks revoke  st-<ulid>
//	nexusd stacks list
//
// The key fingerprint is never an argument: the command reads it from the server's own deploy key file of the stack. The panel
// cannot choose which key, repository or ref is approved; it can only show a command, and the command shows what it will write.
func stacksCmd(args []string) error {
	return runStacksCmd(args, os.Stdin, os.Stdout, os.Geteuid())
}

func runStacksCmd(args []string, in io.Reader, out io.Writer, euid int) error {
	if len(args) == 0 {
		return errors.New("stacks: approve | revoke | list")
	}
	fs := flag.NewFlagSet("stacks "+args[0], flag.ContinueOnError)
	file := fs.String("file", env("NEXUSD_APPROVED_STACKS", stackapprove.DefaultPath), "list of approved stacks")
	keysDir := fs.String("keys-dir", env("NEXUSD_STACK_KEYS_DIR", stackapprove.DefaultKeysDir), "directory of the stacks' deploy keys")
	signersDir := fs.String("signers-dir", env("NEXUSD_STACK_SIGNERS_DIR", stackapprove.DefaultSignersDir), "directory of the allowed_signers files")
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory (event log)")
	repo := fs.String("repo", "", "repository: ssh://git@github.com/<owner>/<repo>.git")
	ref := fs.String("ref", "", "ref rule: refs/heads/<branch>, refs/tags/<pattern> or a 40-character commit")
	signers := fs.Bool("signers", false, "require signed commits (allowed_signers file in --signers-dir/<stackId>, root only)")
	comment := fs.String("comment", "", "note for the list (who or why), up to 200 characters")
	yes := fs.Bool("yes", false, "approve without asking (scripts); compare repository, ref and fingerprint with a second source first")
	asUID := fs.Int("owner-uid", 0, "uid that must own the list and the key (0 = root; only other values for development and tests)")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	positional := fs.Args()
	if len(positional) > 1 { // flags may also follow the stack id
		if err := fs.Parse(positional[1:]); err != nil {
			return err
		}
		positional = append(positional[:1], fs.Args()...)
	}
	pol := stackapprove.Policy{UID: *asUID, SignersDir: *signersDir}
	switch args[0] {
	case "list":
		l := stackapprove.Load(*file, pol)
		fmt.Fprintf(out, "list: %s\nstate: %s\n", *file, l.State)
		if l.Err != nil {
			fmt.Fprintf(out, "problem: %v\n", l.Err)
		}
		for _, e := range l.Entries {
			fmt.Fprintf(out, "%s\t%s\t%s\t%s\t%s\n", e.StackID, e.Repo, e.Ref, e.Key, e.Comment)
		}
		return nil
	case "approve", "revoke":
	default:
		return fmt.Errorf("stacks: unknown subcommand %q", args[0])
	}
	if len(positional) != 1 {
		return fmt.Errorf("stacks %s: exactly one stack id (st-<ulid>)", args[0])
	}
	if euid != pol.UID {
		return fmt.Errorf("stacks %s must run as uid %d (use sudo): the list is the node's own trust anchor", args[0], pol.UID)
	}
	id := positional[0]
	if err := ops.ValidStackID(id); err != nil {
		return fmt.Errorf("stacks %s: %v", args[0], err)
	}
	who := cleanUser(os.Getenv("SUDO_USER"))
	var entry *stackapprove.Entry
	if args[0] == "approve" {
		e, err := stackEntry(id, *repo, *ref, *keysDir, *signers, pol)
		if err != nil {
			return fmt.Errorf("stacks approve: %w", err)
		}
		if n := utf8.RuneCountInString(cleanText(*comment)); n > maxCommentLen {
			return fmt.Errorf("stacks approve: the comment has %d characters, at most %d", n, maxCommentLen)
		}
		if !*yes {
			if err := confirmStack(in, out, e); err != nil {
				return err
			}
		}
		entry = &e
	}
	changed, err := editStackList(*file, pol, id, entry, *comment, who, time.Now().UTC())
	if err != nil {
		return err
	}
	if !changed {
		fmt.Fprintf(out, "nothing to do: %s is already %s\n", id, map[string]string{"approve": "approved like this", "revoke": "absent"}[args[0]])
		return nil
	}
	verb := map[string]string{"approve": "approved", "revoke": "revoked"}[args[0]]
	fmt.Fprintf(out, "%s %s\n", verb, id)
	meta := map[string]any{"stackId": id}
	if entry != nil {
		meta["repo"], meta["ref"], meta["key"], meta["signed"] = entry.Repo, entry.Ref, entry.Key, entry.Signers != ""
		fmt.Fprintln(out, "Next: in the panel, \"Ref pruefen\" (stack.inspect) and deploy. A stack that was stopped because it was not approved is NOT started again by this.")
	} else {
		switch nexusdState() {
		case "active":
			fmt.Fprintln(out, "nexusd is running: the running services of this stack are stopped by its next check, within five minutes (nothing is deleted)")
		default:
			fmt.Fprintln(out, "WARNING: nexusd does not answer. Nothing stops the running services of this stack until nexusd runs again (it checks at start and every five minutes).")
		}
		fmt.Fprintln(out, "Also remove the deploy key from the repository in GitHub (Settings > Deploy keys).")
	}
	if err := recordConsoleEvent(*stateDir, "nexusd.stack."+verb, meta, who); err != nil {
		slog.Warn("the list was changed but the event could not be written", "err", err)
	}
	return nil
}

// stackEntry builds the line to approve. The fingerprint comes from the server's deploy key file of the stack, never from the
// caller; with --signers the allowed_signers file must exist and be root's.
func stackEntry(id, repo, ref, keysDir string, signers bool, pol stackapprove.Policy) (stackapprove.Entry, error) {
	e := stackapprove.Entry{StackID: id}
	var err error
	if e.Repo, err = stackapprove.NormalizeRepo(repo); err != nil {
		return e, err
	}
	if e.RefKind, err = stackapprove.ParseRef(ref); err != nil {
		return e, err
	}
	e.Ref = ref
	if _, e.Key, err = stackapprove.ReadKeyFingerprint(keysDir, id, pol.UID); err != nil {
		var oe *ops.Error
		if errors.As(err, &oe) && oe.Code == ops.CodeStackKeyMissing {
			return e, fmt.Errorf("this server has no deploy key for %s (%s): create it in the panel first (\"Deploy-Key erzeugen\"), then run this again", id, stackapprove.KeyPath(keysDir, id))
		}
		return e, err
	}
	if signers {
		e.Signers = pol.SignersPath(id)
		if _, state, err := rootfile.Read(e.Signers, rootfile.Options{UID: pol.UID, Max: 64 << 10}); state != rootfile.StateOK {
			return e, fmt.Errorf("--signers: %s must exist, belong to uid %d and not be writable by others (%v)", e.Signers, pol.UID, err)
		}
	}
	// what nexusd will read back must be exactly this line
	if back, err := stackapprove.ParseLine(e.Line(), pol); err != nil || back.Line() != e.Line() {
		return e, fmt.Errorf("the line does not read back as intended: %v", err)
	}
	return e, nil
}

// lineHash is the "set hash" of an approval: SHA-256 over the canonical line. The operator types its last eight characters.
func lineHash(line string) string {
	sum := sha256.Sum256([]byte(line))
	return hex.EncodeToString(sum[:])
}

// confirmStack shows what will be approved and asks for the last eight characters of the set hash (BC-23 pattern): the command
// usually comes from the panel, and a compromised panel can show any repository. Typing forces a look at what is written.
func confirmStack(in io.Reader, out io.Writer, e stackapprove.Entry) error {
	h := lineHash(e.Line())
	kind := map[string]string{stackapprove.RefBranch: "branch (follows its head)", stackapprove.RefTag: "tag pattern", stackapprove.RefCommit: "fixed commit"}[e.RefKind]
	fmt.Fprintf(out, "\nYOU ARE ABOUT TO ALLOW THIS REPOSITORY TO BE BUILT AND RUN ON THIS SERVER\n\n")
	fmt.Fprintf(out, "  stack:      %s\n  repository: %s\n  ref:        %s  (%s)\n  deploy key: %s  (read from this server)\n", e.StackID, e.Repo, e.Ref, kind, e.Key)
	if e.Signers != "" {
		fmt.Fprintf(out, "  signatures: required (%s)\n", e.Signers)
	} else {
		fmt.Fprintln(out, "  signatures: not required")
	}
	fmt.Fprintf(out, "  set hash:   %s\n\n", h)
	fmt.Fprintln(out, "Everything pushed to this ref will run here with the variables of this stack. The panel is NOT a trusted source:")
	fmt.Fprintln(out, "check the repository and ref yourself, and that GitHub shows the same key fingerprint under Settings > Deploy keys.")
	fmt.Fprint(out, "\nTo confirm, type the last 8 characters of the set hash shown above, or press Ctrl-C: ")
	line, err := bufio.NewReader(io.LimitReader(in, 1024)).ReadString('\n')
	if err != nil && line == "" {
		return errors.New("stacks approve: no confirmation (no terminal input); run it again interactively, or with --yes in a script")
	}
	if strings.TrimSpace(line) != h[len(h)-8:] {
		return errors.New("stacks approve: the confirmation does not match the end of the set hash; nothing was changed")
	}
	return nil
}

// editStackList adds, replaces (entry != nil) or removes (entry == nil) the line of one stack, with the same safeguards as the
// image list: lock, the existing list must pass nexusd's own check, temporary file, fsync, read back and compare, rename, fsync of
// the directory.
func editStackList(path string, pol stackapprove.Policy, id string, entry *stackapprove.Entry, comment, who string, now time.Time) (bool, error) {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return false, err
	}
	unlock, err := lockFile(dir, ".approved-stacks.lock")
	if err != nil {
		return false, fmt.Errorf("cannot lock the list: %w", err)
	}
	defer unlock()
	cur := stackapprove.Load(path, pol)
	if cur.State == stackapprove.StateInsecure {
		return false, fmt.Errorf("%s cannot be used as it is (%v): fix it (root:root, 0644, one valid line per stack) and run it again", path, cur.Err)
	}
	want := map[string]stackapprove.Entry{}
	for _, e := range cur.Entries {
		want[e.StackID] = e
	}
	old, present := want[id]
	if entry == nil {
		if !present {
			return false, nil
		}
		delete(want, id)
	} else {
		if present && old.Line() == entry.Line() {
			return false, nil
		}
		e := *entry
		e.Comment = cleanText(comment)
		if e.Comment == "" {
			e.Comment = "approved " + now.Format("2006-01-02")
			if who != "" {
				e.Comment += " by " + who
			}
		}
		want[id] = e
	}
	var b strings.Builder
	b.WriteString("# OpenNexus: approved compose stacks of THIS node (nexusd stacks approve|revoke). Root only; nexusd only reads it.\n")
	for _, e := range sortedEntries(want) {
		fmt.Fprintf(&b, "%s # %s\n", e.Line(), e.Comment)
	}
	tmp, err := os.CreateTemp(dir, ".approved-stacks-*")
	if err != nil {
		return false, err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.WriteString(b.String()); err == nil {
		err = tmp.Chmod(0o644)
		if err == nil {
			err = tmp.Sync()
		}
		if cerr := tmp.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			return false, err
		}
	} else {
		tmp.Close()
		return false, err
	}
	chk := stackapprove.Load(tmp.Name(), pol)
	if chk.State != stackapprove.StateOK || len(chk.Entries) != len(want) {
		return false, fmt.Errorf("the new list did not pass the check (state %s, %v); the old list is unchanged", chk.State, chk.Err)
	}
	for _, e := range chk.Entries {
		if w, ok := want[e.StackID]; !ok || w.Line() != e.Line() || w.Comment != e.Comment {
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

func sortedEntries(m map[string]stackapprove.Entry) []stackapprove.Entry {
	out := make([]stackapprove.Entry, 0, len(m))
	for _, e := range m {
		out = append(out, e)
	}
	for i := 1; i < len(out); i++ {
		for j := i; j > 0 && out[j].StackID < out[j-1].StackID; j-- {
			out[j], out[j-1] = out[j-1], out[j]
		}
	}
	return out
}
