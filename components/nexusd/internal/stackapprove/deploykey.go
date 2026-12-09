package stackapprove

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/binary"
	"encoding/pem"
	"errors"
	"io"
	"path/filepath"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/rootfile"
)

// The deploy key of a stack (ADR-0030 2.1): one Ed25519 key per stack, created on the node by stack.key.create, private half in
// <keysDir>/<stackId>/deploy_key (root, 0600, directory 0700), never leaving the node. It is stored in the OpenSSH private key
// format (unencrypted), which is what ssh -i reads in the build instance. The console reads the fingerprint from THIS file, not
// from the panel: the panel only ever shows the public half.

// DefaultKeysDir is below the state directory of nexusd (its only writable path under ProtectSystem=strict).
const DefaultKeysDir = "/var/lib/opennexus/nexusd/stacks"

// KeyFileName is the private key file in the stack's directory.
const KeyFileName = "deploy_key"

// KeyPath is the private key file of a stack.
func KeyPath(keysDir, stackID string) string { return filepath.Join(keysDir, stackID, KeyFileName) }

const opensshMagic = "openssh-key-v1\x00"

func sshString(b []byte) []byte {
	out := make([]byte, 4+len(b))
	binary.BigEndian.PutUint32(out, uint32(len(b)))
	copy(out[4:], b)
	return out
}

func readString(r *bytes.Reader) ([]byte, error) {
	var n uint32
	if err := binary.Read(r, binary.BigEndian, &n); err != nil {
		return nil, err
	}
	if int64(n) > int64(r.Len()) {
		return nil, errors.New("truncated key")
	}
	b := make([]byte, n)
	_, err := io.ReadFull(r, b)
	return b, err
}

func publicBlob(pub ed25519.PublicKey) []byte {
	return append(sshString([]byte("ssh-ed25519")), sshString(pub)...)
}

// Fingerprint is the OpenSSH SHA256 fingerprint of an Ed25519 public key ("SHA256:" + unpadded base64).
func Fingerprint(pub ed25519.PublicKey) string {
	sum := sha256.Sum256(publicBlob(pub))
	return "SHA256:" + base64.RawStdEncoding.EncodeToString(sum[:])
}

// AuthorizedKey is the public key line for GitHub's "Deploy keys" page.
func AuthorizedKey(pub ed25519.PublicKey, comment string) string {
	return "ssh-ed25519 " + base64.StdEncoding.EncodeToString(publicBlob(pub)) + " " + comment
}

// MarshalPrivateKey encodes an Ed25519 key in the unencrypted OpenSSH private key format (PEM "OPENSSH PRIVATE KEY").
func MarshalPrivateKey(priv ed25519.PrivateKey, comment string) ([]byte, error) {
	pub := priv.Public().(ed25519.PublicKey)
	var check [4]byte
	if _, err := rand.Read(check[:]); err != nil {
		return nil, err
	}
	var sec bytes.Buffer
	sec.Write(check[:])
	sec.Write(check[:])
	sec.Write(sshString([]byte("ssh-ed25519")))
	sec.Write(sshString(pub))
	sec.Write(sshString(priv))
	sec.Write(sshString([]byte(comment)))
	for i := byte(1); sec.Len()%8 != 0; i++ {
		sec.WriteByte(i)
	}
	var b bytes.Buffer
	b.WriteString(opensshMagic)
	b.Write(sshString([]byte("none")))
	b.Write(sshString([]byte("none")))
	b.Write(sshString(nil))
	_ = binary.Write(&b, binary.BigEndian, uint32(1))
	b.Write(sshString(publicBlob(pub)))
	b.Write(sshString(sec.Bytes()))
	return pem.EncodeToMemory(&pem.Block{Type: "OPENSSH PRIVATE KEY", Bytes: b.Bytes()}), nil
}

// ParsePrivateKey reads an unencrypted OpenSSH Ed25519 private key and checks that it is consistent: the public key in the
// header, the one in the private section and the one derived from the seed must be the same key. Anything else is an error.
func ParsePrivateKey(data []byte) (ed25519.PublicKey, error) {
	blk, rest := pem.Decode(data)
	if blk == nil || blk.Type != "OPENSSH PRIVATE KEY" || len(bytes.TrimSpace(rest)) != 0 {
		return nil, errors.New("not an OpenSSH private key")
	}
	r := bytes.NewReader(blk.Bytes)
	magic := make([]byte, len(opensshMagic))
	if _, err := io.ReadFull(r, magic); err != nil || string(magic) != opensshMagic {
		return nil, errors.New("not an OpenSSH private key")
	}
	cipher, err1 := readString(r)
	kdf, err2 := readString(r)
	_, err3 := readString(r)
	if err := errors.Join(err1, err2, err3); err != nil {
		return nil, err
	}
	if string(cipher) != "none" || string(kdf) != "none" {
		return nil, errors.New("the deploy key must not be encrypted")
	}
	var n uint32
	if err := binary.Read(r, binary.BigEndian, &n); err != nil || n != 1 {
		return nil, errors.New("exactly one key expected")
	}
	blob, err := readString(r)
	if err != nil {
		return nil, err
	}
	br := bytes.NewReader(blob)
	typ, err1 := readString(br)
	pub, err2 := readString(br)
	if errors.Join(err1, err2) != nil || string(typ) != "ssh-ed25519" || len(pub) != ed25519.PublicKeySize || br.Len() != 0 {
		return nil, errors.New("the deploy key must be ssh-ed25519")
	}
	secret, err := readString(r)
	if err != nil || r.Len() != 0 {
		return nil, errors.New("malformed private section")
	}
	sr := bytes.NewReader(secret)
	var c1, c2 uint32
	if binary.Read(sr, binary.BigEndian, &c1) != nil || binary.Read(sr, binary.BigEndian, &c2) != nil || c1 != c2 {
		return nil, errors.New("malformed private section")
	}
	typ2, err1 := readString(sr)
	pub2, err2 := readString(sr)
	priv, err3 := readString(sr)
	if errors.Join(err1, err2, err3) != nil || string(typ2) != "ssh-ed25519" || !bytes.Equal(pub2, pub) || len(priv) != ed25519.PrivateKeySize {
		return nil, errors.New("private section does not match the public key")
	}
	derived := ed25519.NewKeyFromSeed(priv[:ed25519.SeedSize]).Public().(ed25519.PublicKey)
	if !bytes.Equal(derived, pub) || !bytes.Equal(priv[ed25519.SeedSize:], pub) {
		return nil, errors.New("private key does not match the public key")
	}
	return ed25519.PublicKey(pub), nil
}

// ReadKeyFingerprint reads the private deploy key of a stack with the checks of a secret (owner uid, file and directory closed
// to group and others, no symlink) and returns its public key and fingerprint. No key: stack.key_missing.
func ReadKeyFingerprint(keysDir, stackID string, uid int) (ed25519.PublicKey, string, error) {
	if err := ops.ValidStackID(stackID); err != nil {
		return nil, "", err
	}
	data, state, err := rootfile.Read(KeyPath(keysDir, stackID), rootfile.Options{UID: uid, Max: 16 << 10, Private: true})
	switch state {
	case rootfile.StateOK:
	case rootfile.StateMissing:
		e := ops.Errorf(ops.CodeStackKeyMissing, "no deploy key for %s on this node", stackID)
		e.Params = map[string]any{"stackId": stackID}
		return nil, "", e
	default:
		return nil, "", errors.New("the deploy key file cannot be trusted: " + err.Error())
	}
	pub, err := ParsePrivateKey(data)
	if err != nil {
		return nil, "", err
	}
	return pub, Fingerprint(pub), nil
}
