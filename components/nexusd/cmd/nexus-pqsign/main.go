// nexus-pqsign is the build-side ML-DSA-65 tool (HP-08) for machines whose OpenSSL is older than 3.5 (CI runners): key generation,
// public key, sign and verify with exactly the rules of internal/pqsig (pure ML-DSA-65, empty context, seed-only PKCS #8). Its output
// is byte-compatible with `openssl pkeyutl -sign -rawin` and is verified by install.sh with OpenSSL on the host. It never reads a key
// from an argument or the environment, only from a file.
//
//	nexus-pqsign keygen <private.pem>            writes a new key (0600, refuses to overwrite) and prints the public key as SPKI PEM
//	nexus-pqsign pub <private.pem>               prints the public key as SPKI PEM
//	nexus-pqsign pub-b64 <private.pem>           prints the SPKI as one base64 line (install.sh RELEASE_PQ_PUBKEY)
//	nexus-pqsign sign <private.pem> <file> <sig> writes the signature of the file
//	nexus-pqsign verify <public.pem> <file> <sig> exit 0 if valid, 1 otherwise
package main

import (
	"encoding/base64"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"os"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

const maxInput = 64 << 20 // SHA256SUMS, entries and feeds are small; refuse anything absurd

func main() {
	if err := run(os.Args[1:], os.Stdout); err != nil {
		fmt.Fprintln(os.Stderr, "nexus-pqsign:", err)
		os.Exit(1)
	}
}

func readLimited(path string) ([]byte, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	b, err := io.ReadAll(io.LimitReader(f, maxInput+1))
	if err != nil {
		return nil, err
	}
	if len(b) > maxInput {
		return nil, errors.New(path + ": too large")
	}
	return b, nil
}

func run(args []string, out io.Writer) error {
	if len(args) == 0 {
		return errors.New("usage: nexus-pqsign keygen|pub|pub-b64|sign|verify ...")
	}
	need := map[string]int{"keygen": 1, "pub": 1, "pub-b64": 1, "sign": 3, "verify": 3}
	n, ok := need[args[0]]
	if !ok || len(args) != n+1 {
		return errors.New("usage: nexus-pqsign keygen|pub|pub-b64|sign|verify ...")
	}
	switch args[0] {
	case "keygen":
		sk, err := pqsig.GenerateKey()
		if err != nil {
			return err
		}
		p, err := pqsig.MarshalPrivateKeyPEM(sk)
		if err != nil {
			return err
		}
		f, err := os.OpenFile(args[1], os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
		if err != nil {
			return err
		}
		if _, err := f.Write(p); err != nil {
			f.Close()
			return err
		}
		if err := f.Close(); err != nil {
			return err
		}
		pub, err := pqsig.MarshalPublicKeyPEM(sk.PublicKey())
		if err != nil {
			return err
		}
		_, err = out.Write(pub)
		return err
	case "pub", "pub-b64":
		raw, err := readLimited(args[1])
		if err != nil {
			return err
		}
		sk, err := pqsig.ParsePrivateKeyPEM(raw)
		if err != nil {
			return err
		}
		pub, err := pqsig.MarshalPublicKeyPEM(sk.PublicKey())
		if err != nil {
			return err
		}
		if args[0] == "pub-b64" {
			blk, _ := pem.Decode(pub)
			_, err = fmt.Fprintln(out, base64.StdEncoding.EncodeToString(blk.Bytes))
			return err
		}
		_, err = out.Write(pub)
		return err
	case "sign":
		raw, err := readLimited(args[1])
		if err != nil {
			return err
		}
		sk, err := pqsig.ParsePrivateKeyPEM(raw)
		if err != nil {
			return err
		}
		msg, err := readLimited(args[2])
		if err != nil {
			return err
		}
		sig, err := pqsig.Sign(sk, msg)
		if err != nil {
			return err
		}
		return os.WriteFile(args[3], sig, 0o644)
	default: // verify
		raw, err := readLimited(args[1])
		if err != nil {
			return err
		}
		k, err := pubkey.ParseOne(raw, pubkey.MLDSA65)
		if err != nil {
			return err
		}
		msg, err := readLimited(args[2])
		if err != nil {
			return err
		}
		sig, err := readLimited(args[3])
		if err != nil {
			return err
		}
		if !pqsig.Verify(k, msg, sig) {
			return errors.New("ML-DSA-65 signature invalid")
		}
		return nil
	}
}
