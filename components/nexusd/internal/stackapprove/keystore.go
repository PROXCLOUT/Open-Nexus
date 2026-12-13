package stackapprove

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"errors"
	"fmt"
	"os"
	"path/filepath"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/fsutil"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/rootfile"
)

// NextKeyFileName is the key a rotation has prepared (stack.key.rotate): the old key stays valid until the new one is promoted.
const NextKeyFileName = "deploy_key.next"

// KeyStore creates, rotates and deletes the deploy keys of stacks under Dir (<Dir>/<stackId>/deploy_key). Keys are generated in
// Go (crypto/ed25519; nexusd never runs ssh-keygen). The private half is written root-owned, 0600, in a 0700 directory, and is
// never part of an answer, an event or a log line.
type KeyStore struct {
	Dir string
	UID int // owner the files must have (0 on a host)
	// Probe, if set, checks that the NEXT key can read the repository (the probe fetch of a rotation, run where git runs). The
	// second stack.key.rotate call promotes the next key only when it passes; without a Probe the key stays pending.
	Probe func(ctx context.Context, stackID, nextKeyPath string) error
	// ValidID and Missing let the same store keep the keys of customer services (ADR-0031: one directory per service, the id is
	// the service name). nil: stack ids and stack.key_missing.
	ValidID func(id string) error
	Missing func(id string) error
}

func (k KeyStore) validID(id string) error {
	if k.ValidID != nil {
		return k.ValidID(id)
	}
	return ops.ValidStackID(id)
}

func (k KeyStore) missing(id string) error {
	if k.Missing != nil {
		return k.Missing(id)
	}
	return missingKey(id)
}

func (k KeyStore) stackDir(id string) string { return filepath.Join(k.Dir, id) }

// ensureDir creates the directories (0700) and refuses a symlink or a directory that group or others can reach.
func (k KeyStore) ensureDir(id string) error {
	for _, d := range []string{k.Dir, k.stackDir(id)} {
		if err := os.MkdirAll(d, 0o700); err != nil {
			return err
		}
		fi, err := os.Lstat(d)
		if err != nil {
			return err
		}
		if !fi.IsDir() {
			return fmt.Errorf("%s is not a directory", d)
		}
		if err := rootfile.CheckOwner(fi, k.UID, "directory "+d); err != nil {
			return err
		}
	}
	return os.Chmod(k.stackDir(id), 0o700)
}

func (k KeyStore) result(pub ed25519.PublicKey, id string, pending bool) ops.StackKeyResult {
	return ops.StackKeyResult{PublicKey: AuthorizedKey(pub, "opennexus-"+id), Fingerprint: Fingerprint(pub), Pending: pending}
}

// generate writes a fresh key to path and returns its public half.
func (k KeyStore) generate(id, path string) (ed25519.PublicKey, error) {
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return nil, err
	}
	pem, err := MarshalPrivateKey(priv, "opennexus-"+id)
	if err != nil {
		return nil, err
	}
	if err := fsutil.WriteAtomic(path, pem, 0o600); err != nil {
		return nil, err
	}
	return pub, nil
}

func (k KeyStore) read(id, name string) (ed25519.PublicKey, error) {
	data, state, err := rootfile.Read(filepath.Join(k.stackDir(id), name), rootfile.Options{UID: k.UID, Max: 16 << 10, Private: true})
	switch state {
	case rootfile.StateOK:
		return ParsePrivateKey(data)
	case rootfile.StateMissing:
		return nil, nil
	}
	return nil, errors.New("the deploy key file cannot be trusted: " + err.Error())
}

func missingKey(id string) error {
	e := ops.Errorf(ops.CodeStackKeyMissing, "no deploy key for %s on this node", id)
	e.Params = map[string]any{"stackId": id}
	return e
}

// Create makes the key of a stack; if there is one, the same key comes back (idempotent).
func (k KeyStore) Create(id string) (ops.StackKeyResult, error) {
	if err := k.validID(id); err != nil {
		return ops.StackKeyResult{}, err
	}
	if err := k.ensureDir(id); err != nil {
		return ops.StackKeyResult{}, err
	}
	pub, err := k.read(id, KeyFileName)
	if err != nil {
		return ops.StackKeyResult{}, err
	}
	if pub == nil {
		if pub, err = k.generate(id, KeyPath(k.Dir, id)); err != nil {
			return ops.StackKeyResult{}, err
		}
	}
	return k.result(pub, id, false), nil
}

// Rotate prepares a new key next to the current one (pending). A second call promotes it when the probe passes. The current
// key stays valid until then, so nothing that runs breaks. Without a current key: stack.key_missing.
func (k KeyStore) Rotate(ctx context.Context, id string) (ops.StackKeyResult, error) {
	if err := k.validID(id); err != nil {
		return ops.StackKeyResult{}, err
	}
	if _, err := os.Lstat(k.stackDir(id)); err != nil {
		return ops.StackKeyResult{}, k.missing(id)
	}
	if err := k.ensureDir(id); err != nil {
		return ops.StackKeyResult{}, err
	}
	cur, err := k.read(id, KeyFileName)
	if err != nil {
		return ops.StackKeyResult{}, err
	}
	if cur == nil {
		return ops.StackKeyResult{}, k.missing(id)
	}
	next, err := k.read(id, NextKeyFileName)
	if err != nil {
		return ops.StackKeyResult{}, err
	}
	nextPath := filepath.Join(k.stackDir(id), NextKeyFileName)
	if next == nil {
		if next, err = k.generate(id, nextPath); err != nil {
			return ops.StackKeyResult{}, err
		}
		return k.result(next, id, true), nil
	}
	if k.Probe == nil || k.Probe(ctx, id, nextPath) != nil {
		return k.result(next, id, true), nil
	}
	if err := os.Rename(nextPath, KeyPath(k.Dir, id)); err != nil {
		return ops.StackKeyResult{}, err
	}
	return k.result(next, id, false), nil
}

// Delete removes the key and the directory of the stack. The approval line stays until `revoke`, but matches no key any more.
// Deleting what is not there is not an error.
func (k KeyStore) Delete(id string) error {
	if err := k.validID(id); err != nil {
		return err
	}
	d := k.stackDir(id)
	fi, err := os.Lstat(d)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	if !fi.IsDir() { // a symlink or file in this place is never followed
		return fmt.Errorf("%s is not a directory", d)
	}
	return os.RemoveAll(d)
}
