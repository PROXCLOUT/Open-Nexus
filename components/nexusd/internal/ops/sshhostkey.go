package ops

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/binary"
	"encoding/pem"
	"fmt"
	"strings"
)

const sshHostKeyComment = "opennexus-ssh-gateway"

// EnsureEd25519HostKey returns stable OpenSSH host key material (private PEM,
// one-line public key, SHA256 fingerprint). generate is called only when no key
// exists yet at the backend persistence layer.
func EnsureEd25519HostKey(existingPubLine string) (privPEM []byte, pubLine string, fingerprint string, err error) {
	existingPubLine = strings.TrimSpace(existingPubLine)
	if existingPubLine != "" {
		fp, err := SSHKeyFingerprint(existingPubLine)
		if err != nil {
			return nil, "", "", err
		}
		return nil, existingPubLine, fp, nil
	}
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return nil, "", "", fmt.Errorf("generate ed25519 host key: %w", err)
	}
	pubLine, err = marshalEd25519PublicKeyLine(pub)
	if err != nil {
		return nil, "", "", err
	}
	privPEM, err = marshalOpenSSHPrivateKeyED25519(priv, pub)
	if err != nil {
		return nil, "", "", err
	}
	fp, err := SSHKeyFingerprint(pubLine)
	if err != nil {
		return nil, "", "", err
	}
	return privPEM, pubLine, fp, nil
}

func marshalEd25519PublicKeyLine(pub ed25519.PublicKey) (string, error) {
	var buf bytes.Buffer
	writeSSHWireString(&buf, "ssh-ed25519")
	writeSSHWireString(&buf, string(pub))
	return "ssh-ed25519 " + base64.StdEncoding.EncodeToString(buf.Bytes()) + " " + sshHostKeyComment, nil
}

func marshalOpenSSHPrivateKeyED25519(priv ed25519.PrivateKey, pub ed25519.PublicKey) ([]byte, error) {
	var pubBuf bytes.Buffer
	writeSSHWireString(&pubBuf, "ssh-ed25519")
	writeSSHWireString(&pubBuf, string(pub))
	pubSection := pubBuf.Bytes()

	check := make([]byte, 4)
	if _, err := rand.Read(check); err != nil {
		return nil, err
	}
	var privPlain bytes.Buffer
	privPlain.Write(check)
	privPlain.Write(check)
	writeSSHWireString(&privPlain, "ssh-ed25519")
	writeSSHWireString(&privPlain, string(pub))
	writeSSHWireString(&privPlain, string(priv))
	writeSSHWireString(&privPlain, sshHostKeyComment)
	for pad := byte(1); privPlain.Len()%8 != 0; pad++ {
		privPlain.WriteByte(pad)
	}

	var outer bytes.Buffer
	outer.WriteString("openssh-key-v1\x00")
	writeSSHWireString(&outer, "none")
	writeSSHWireString(&outer, "none")
	writeSSHWireString(&outer, "")
	binary.Write(&outer, binary.BigEndian, uint32(1))
	writeSSHWireString(&outer, string(pubSection))
	writeSSHWireString(&outer, privPlain.String())

	block := &pem.Block{Type: "OPENSSH PRIVATE KEY", Bytes: outer.Bytes()}
	return pem.EncodeToMemory(block), nil
}

func writeSSHWireString(w *bytes.Buffer, s string) {
	b := []byte(s)
	var lenBuf [4]byte
	binary.BigEndian.PutUint32(lenBuf[:], uint32(len(b)))
	w.Write(lenBuf[:])
	w.Write(b)
}
