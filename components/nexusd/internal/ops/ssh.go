package ops

import (
	"crypto/sha256"
	"encoding/base64"
	"regexp"
	"strings"
	"time"
)

// SSH-Gateway (contracts/nexusd-ops.md, "SSH-Gateway"). Default behaviour:
// SFTP only (shell:false → internal-sftp + chroot); no plaintext FTP.

const (
	MaxSSHKeys           = 10
	MinSSHPasswordHashLn = 20
	MaxSSHPasswordHashLn = 512
)

var (
	sshUsernameRe = regexp.MustCompile(`^[a-z][a-z0-9_-]{2,31}$`)
	sshSlugRe     = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,62}[a-z0-9])?$`)
	sshLoginRe    = regexp.MustCompile(`^[a-z][a-z0-9_-]{2,31}@([a-z0-9]([a-z0-9-]{0,62}[a-z0-9])?)$`)
	sshPasswordRe = regexp.MustCompile(`^\$(6|y)\$[^\s]{8,500}$`)

	sshKeyTypes = map[string]string{
		"ssh-ed25519":           "ed25519",
		"ecdsa-sha2-nistp256":   "ecdsa",
		"ecdsa-sha2-nistp384":   "ecdsa",
		"ecdsa-sha2-nistp521":   "ecdsa",
		"ssh-rsa":               "rsa",
	}
)

// SSHFtps is the optional FTPS legacy block on the gateway (never cleartext FTP).
type SSHFtps struct {
	Enabled bool `json:"enabled"`
	Port    int  `json:"port,omitempty"`
}

// Validate checks the FTPS port when enabled.
func (f SSHFtps) Validate() error {
	if !f.Enabled {
		return nil
	}
	if f.Port != 0 && (f.Port < 1 || f.Port > 65535) {
		return invalid("ftps.port must be 1-65535")
	}
	return nil
}

// SSHUserSetArgs are the arguments of ssh.user.set.
type SSHUserSetArgs struct {
	Cell         string   `json:"cell"`
	Service      *string  `json:"service"`
	Login        string   `json:"login"`
	Username     string   `json:"username"`
	PublicKeys   []string `json:"publicKeys"`
	PasswordHash *string  `json:"passwordHash"`
	Shell        bool     `json:"shell"`
	Enabled      bool     `json:"enabled"`
}

// Validate checks cell, service, login, username, keys and password hash.
func (a SSHUserSetArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if a.Service != nil {
		if err := ValidService(*a.Service); err != nil {
			return err
		}
	}
	if !sshLoginRe.MatchString(a.Login) {
		return invalid("login must be <username>@<slug>")
	}
	if !sshUsernameRe.MatchString(a.Username) {
		return invalid("invalid username")
	}
	if !strings.HasPrefix(a.Login, a.Username+"@") {
		return invalid("username must match login")
	}
	if len(a.PublicKeys) > MaxSSHKeys {
		return Errorf(CodeSshKeyInvalid, "at most %d public keys", MaxSSHKeys)
	}
	for _, line := range a.PublicKeys {
		if _, err := SSHKeyFingerprint(line); err != nil {
			return err
		}
	}
	if a.PasswordHash != nil {
		if len(*a.PasswordHash) < MinSSHPasswordHashLn || len(*a.PasswordHash) > MaxSSHPasswordHashLn || !sshPasswordRe.MatchString(*a.PasswordHash) {
			return invalid("passwordHash must be yescrypt or sha512-crypt ($6$ or $y$)")
		}
	}
	if a.Enabled && len(a.PublicKeys) == 0 && a.PasswordHash == nil {
		return invalid("enabled login needs publicKeys and/or passwordHash")
	}
	return nil
}

// SSHUserSetResult is the result of ssh.user.set.
type SSHUserSetResult struct {
	Login         string   `json:"login"`
	Fingerprints  []string `json:"fingerprints"`
	State         string   `json:"state"` // active | disabled
}

// SSHUserDeleteArgs are the arguments of ssh.user.delete.
type SSHUserDeleteArgs struct {
	Cell  string `json:"cell"`
	Login string `json:"login"`
}

// Validate checks cell and login.
func (a SSHUserDeleteArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if !sshLoginRe.MatchString(a.Login) {
		return invalid("login must be <username>@<slug>")
	}
	return nil
}

// SSHGatewaySetArgs are the arguments of ssh.gateway.set.
type SSHGatewaySetArgs struct {
	Enabled         bool      `json:"enabled"`
	Port            int       `json:"port"`
	AllowedKeyTypes []string  `json:"allowedKeyTypes"`
	RsaMinBits      int       `json:"rsaMinBits"`
	Ftps            SSHFtps   `json:"ftps"`
}

// Validate checks port, key types and FTPS.
func (a SSHGatewaySetArgs) Validate() error {
	if a.Port < 1 || a.Port > 65535 {
		return invalid("port must be 1-65535")
	}
	if len(a.AllowedKeyTypes) == 0 {
		return invalid("allowedKeyTypes must not be empty")
	}
	allowed := map[string]bool{}
	for _, k := range a.AllowedKeyTypes {
		switch k {
		case "ed25519", "ecdsa", "rsa":
			allowed[k] = true
		default:
			return invalid("allowedKeyTypes: unknown %q", k)
		}
	}
	_ = allowed
	if a.RsaMinBits != 3072 && a.RsaMinBits != 4096 {
		return invalid("rsaMinBits must be 3072 or 4096")
	}
	return a.Ftps.Validate()
}

// SSHGatewaySetResult is the result of ssh.gateway.set.
type SSHGatewaySetResult struct {
	Port                 int      `json:"port"`
	HostKeyFingerprints  []string `json:"hostKeyFingerprints"`
	AppliedAt            string   `json:"appliedAt"`
}

// SSHKeyFingerprint parses one OpenSSH public key line and returns its SHA256 fingerprint.
func SSHKeyFingerprint(line string) (string, error) {
	line = strings.TrimSpace(line)
	if line == "" || strings.ContainsAny(line, "\r\n\x00") || len(line) > 4096 {
		return "", Errorf(CodeSshKeyInvalid, "invalid key format")
	}
	parts := strings.Fields(line)
	if len(parts) < 2 {
		return "", Errorf(CodeSshKeyInvalid, "invalid key format")
	}
	typ := parts[0]
	if strings.Contains(typ, "=") || strings.Contains(typ, ",") ||
		strings.HasPrefix(typ, "no-") || regexp.MustCompile(`^[a-z]+=`).MatchString(typ) {
		return "", Errorf(CodeSshKeyInvalid, "key options not allowed")
	}
	if _, ok := sshKeyTypes[typ]; !ok {
		return "", Errorf(CodeSshKeyInvalid, "unknown key type")
	}
	blob, err := base64.StdEncoding.DecodeString(parts[1])
	if err != nil || len(blob) == 0 {
		return "", Errorf(CodeSshKeyInvalid, "invalid key format")
	}
	fields, err := sshWireStrings(blob)
	if err != nil || len(fields) == 0 || fields[0] != typ {
		return "", Errorf(CodeSshKeyInvalid, "invalid key format")
	}
	if sshKeyTypes[typ] == "rsa" {
		if len(fields) < 3 {
			return "", Errorf(CodeSshKeyInvalid, "invalid rsa key")
		}
		bits := len(strings.TrimLeft(fields[2], "\x00")) * 8
		if bits < 3072 {
			return "", Errorf(CodeSshKeyInvalid, "rsa key shorter than 3072 bits")
		}
	}
	sum := sha256.Sum256(blob)
	return "SHA256:" + strings.TrimRight(base64.StdEncoding.EncodeToString(sum[:]), "="), nil
}

func sshWireStrings(blob []byte) ([]string, error) {
	var out []string
	off := 0
	for off < len(blob) {
		if off+4 > len(blob) {
			return nil, errParse
		}
		n := int(blob[off])<<24 | int(blob[off+1])<<16 | int(blob[off+2])<<8 | int(blob[off+3])
		off += 4
		if n < 0 || off+n > len(blob) {
			return nil, errParse
		}
		out = append(out, string(blob[off:off+n]))
		off += n
	}
	return out, nil
}

var errParse = Errorf(CodeSshKeyInvalid, "invalid key format")

// ValidatedSSHKey checks a line against gateway allowed types and RSA minimum size.
func ValidatedSSHKey(line string, allowed []string, rsaMin int) error {
	fp, err := SSHKeyFingerprint(line)
	if err != nil {
		return err
	}
	_ = fp
	typ := strings.Fields(line)[0]
	kind := sshKeyTypes[typ]
	ok := false
	for _, a := range allowed {
		if a == kind {
			ok = true
			break
		}
	}
	if !ok {
		return Errorf(CodeSshKeyInvalid, "key type %s not allowed on gateway", kind)
	}
	if kind == "rsa" {
		blob, _ := base64.StdEncoding.DecodeString(strings.Fields(line)[1])
		fields, _ := sshWireStrings(blob)
		if len(fields) >= 3 {
			bits := len(strings.TrimLeft(fields[2], "\x00")) * 8
			if bits < rsaMin {
				return Errorf(CodeSshKeyInvalid, "rsa key shorter than %d bits", rsaMin)
			}
		}
	}
	return nil
}

// GatewayAppliedAt returns a RFC3339 timestamp for gateway results.
func GatewayAppliedAt(now time.Time) string {
	return now.UTC().Format(time.RFC3339)
}

func init() {
	loginRes := func(a any) (string, string) { return "sshuser", a.(SSHUserSetArgs).Login }
	def[SSHUserSetArgs]("ssh.user.set", Spec{Resource: loginRes})
	def[SSHUserDeleteArgs]("ssh.user.delete", Spec{
		Resource: func(a any) (string, string) { return "sshuser", a.(SSHUserDeleteArgs).Login },
		Destructive: func(any) bool { return true },
	})
	def[SSHGatewaySetArgs]("ssh.gateway.set", Spec{Resource: resNode})
}