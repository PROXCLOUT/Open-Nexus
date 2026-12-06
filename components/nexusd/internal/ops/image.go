package ops

import (
	"path"
	"regexp"
	"strings"
	"unicode/utf8"
)

// Container services (runtime: image, ADR-0028, contracts/nexusd-ops.md "Container-Dienste"): argument shapes and
// the rules that need no backend. The backend repeats the checks that guard the host (every layer holds on its own).

// Error codes of container services.
const (
	CodeImageUnpinned            = "platform.image_unpinned"
	CodeImageRegistryForbidden   = "image.registry_forbidden"
	CodeImagePullFailed          = "image.pull_failed"
	CodeImageDigestMismatch      = "image.digest_mismatch"
	CodeImageUnsupportedPlatform = "image.unsupported_platform"
	CodeImageTooLarge            = "image.too_large"
	CodeImageOperatorOnly        = "image.operator_only"
	CodeImageNotApproved         = "image.not_approved"       // BC-04: the image is not on the node's own approved-images list
	CodeHostModulesOpen          = "host.modules_not_blocked" // BC-39: kernel.modules_blocked is red, image services are refused
	CodeOCIUnsupported           = "incus.oci_unsupported"
	CodeTerminalNoShell          = "terminal.no_shell"
	CodeVolumeInvalid            = "container.volume_invalid"
	CodeRuntimeUnsupportedTier   = "container.runtime_unsupported_tier"
)

func init() {
	for _, c := range []string{CodeImageUnpinned, CodeImageRegistryForbidden, CodeImageUnsupportedPlatform, CodeImageTooLarge, CodeVolumeInvalid} {
		securityStatus[c] = 400
	}
	for _, c := range []string{CodeImagePullFailed, CodeImageDigestMismatch, CodeOCIUnsupported, CodeHostModulesOpen, CodeTerminalNoShell, CodeRuntimeUnsupportedTier} {
		securityStatus[c] = 409
	}
	securityStatus[CodeImageOperatorOnly] = 403
	securityStatus[CodeImageNotApproved] = 403
}

// Rule ids reported in policy.violation (params.rules) for image services (contracts/security-rules.md).
const (
	RuleNoDevices       = "container.no_devices"
	RuleNoNesting       = "container.no_nesting"
	RuleConfigForbidden = "container.config_forbidden"
)

// Limits of images and of the declaration of a container service.
const (
	MaxImageCompressedBytes = int64(8) << 30  // sum of the compressed layers from the manifest, checked before the pull
	MaxImageUnpackedBytes   = int64(24) << 30 // unpacked size of the pulled image, checked after the pull
	MaxImageLayers          = 128
	MaxImagePorts           = 32
	MaxImageVolumes         = 16
	MaxImageEnv             = 128
	maxImageEnvValue        = 4096
	maxImageEnvTotal        = 64 << 10
)

// DefaultRegistryAllowlist is the standard list of registries (ADR-0028 section 3). It is NOT a trust control:
// docker.io hosts arbitrary images, trust comes from curation and the digest.
var DefaultRegistryAllowlist = []string{"docker.io", "ghcr.io", "registry.gitlab.com", "quay.io"}

// RegistryAllowed reports whether host is on the list (exact match, no wildcards, no ports).
func RegistryAllowed(host string, list []string) bool {
	for _, h := range list {
		if h == host {
			return true
		}
	}
	return false
}

var (
	imageRepo   = regexp.MustCompile(`^[a-z0-9]+(?:[._-][a-z0-9]+)*(?:/[a-z0-9]+(?:[._-][a-z0-9]+)*)*$`)
	imageHost   = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
	portName    = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,30}$`)
	volumeName  = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,30}$`)
	volumePath  = regexp.MustCompile(`^/[A-Za-z0-9._@%+=,-]+(?:/[A-Za-z0-9._@%+=,-]+)*$`)
	imageEnvKey = regexp.MustCompile(`^[A-Z_][A-Z0-9_]{0,63}$`)
)

// ImageRef is a parsed image name: registry host, repository path (docker.io: with the library/ prefix), tag, digest.
type ImageRef struct {
	Registry, Repo, Tag, Digest string
}

// String is the display form "<registry>/<repo>[:tag]@<digest>".
func (r ImageRef) String() string {
	s := r.Registry + "/" + r.Repo
	if r.Tag != "" {
		s += ":" + r.Tag
	}
	if r.Digest != "" {
		s += "@" + r.Digest
	}
	return s
}

// ParseImage splits a name like "registry.gitlab.com/crafty-controller/crafty-4" (or "nginx" = docker.io/library/nginx).
// A port in the registry part is not accepted (the allowlist names hosts only). The registry is NOT checked against a list here.
func ParseImage(name, tag, digest string) (ImageRef, error) {
	if len(name) == 0 || len(name) > 200 || strings.ContainsAny(name, "@:\\ ") {
		return ImageRef{}, invalid("invalid image name")
	}
	reg, repo := "docker.io", name
	if first, rest, ok := strings.Cut(name, "/"); ok && (strings.Contains(first, ".") || first == "localhost") {
		reg, repo = first, rest
	}
	if reg != "docker.io" && !imageHost.MatchString(reg) {
		return ImageRef{}, Errorf(CodeImageRegistryForbidden, "registry %q is not on the allowlist", reg)
	}
	if reg == "docker.io" && !strings.Contains(repo, "/") {
		repo = "library/" + repo
	}
	if len(repo) > 128 || !imageRepo.MatchString(repo) {
		return ImageRef{}, invalid("invalid image repository")
	}
	if tag != "" && !imageTag.MatchString(tag) {
		return ImageRef{}, invalid("invalid image tag")
	}
	if digest != "" && !imgDigest.MatchString(digest) {
		return ImageRef{}, invalid("invalid image digest")
	}
	return ImageRef{Registry: reg, Repo: repo, Tag: tag, Digest: digest}, nil
}

// ImageResolveArgs are the arguments of image.resolve: a name and exactly one of tag or digest.
type ImageResolveArgs struct {
	Name   string `json:"name"`
	Tag    string `json:"tag,omitempty"`
	Digest string `json:"digest,omitempty"`
}

// Validate checks the name and that exactly one of tag and digest is set; a registry outside the allowlist is image.registry_forbidden.
func (a ImageResolveArgs) Validate() error {
	if (a.Tag == "") == (a.Digest == "") {
		return invalid("exactly one of tag and digest is required")
	}
	ref, err := ParseImage(a.Name, a.Tag, a.Digest)
	if err != nil {
		return err
	}
	if !RegistryAllowed(ref.Registry, DefaultRegistryAllowlist) {
		return Errorf(CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
	}
	return nil
}

// ImageResolveResult is the result of image.resolve (metadata only; nothing is pulled or started).
type ImageResolveResult struct {
	Name         string   `json:"name"`
	Digest       string   `json:"digest"`
	Registry     string   `json:"registry"`
	OS           string   `json:"os"`
	Arch         string   `json:"arch"`
	Entrypoint   []string `json:"entrypoint"`
	Cmd          []string `json:"cmd"`
	User         string   `json:"user"`
	ExposedPorts []string `json:"exposedPorts"`
	Volumes      []string `json:"volumes"`
	SizeBytes    int64    `json:"sizeBytes"`
	LayerCount   int      `json:"layerCount"`
	Trust        string   `json:"trust"` // official | verified | community
}

// ImageTrust classifies a reference: only docker.io library images are "official"; "verified" needs a curated list nexusd does not have.
func ImageTrust(r ImageRef) string {
	if r.Registry == "docker.io" && strings.HasPrefix(r.Repo, "library/") {
		return "official"
	}
	return "community"
}

// ImagePort is one declared port of a container service: typed, a single port or an explicit range.
type ImagePort struct {
	Name              string `json:"name"`
	Proto             string `json:"proto"`
	ContainerPort     int    `json:"containerPort,omitempty"`
	ContainerPortFrom int    `json:"containerPortFrom,omitempty"`
	ContainerPortTo   int    `json:"containerPortTo,omitempty"`
	Public            bool   `json:"public"`
	PublicPort        int    `json:"publicPort,omitempty"`
	PublicPortFrom    int    `json:"publicPortFrom,omitempty"`
	PublicPortTo      int    `json:"publicPortTo,omitempty"`
}

// Width is the number of ports of the entry.
func (p ImagePort) Width() int {
	if p.ContainerPort != 0 {
		return 1
	}
	return p.ContainerPortTo - p.ContainerPortFrom + 1
}

// Covers reports whether the container port is part of the entry.
func (p ImagePort) Covers(port int) bool {
	if p.ContainerPort != 0 {
		return p.ContainerPort == port
	}
	return port >= p.ContainerPortFrom && port <= p.ContainerPortTo
}

func (p ImagePort) validate() error {
	if !portName.MatchString(p.Name) {
		return invalid("invalid port name")
	}
	if p.Proto != "tcp" && p.Proto != "udp" {
		return invalid("port proto must be tcp or udp")
	}
	single, rng := p.ContainerPort != 0, p.ContainerPortFrom != 0 || p.ContainerPortTo != 0
	if single == rng {
		return invalid("a port is either containerPort or containerPortFrom+containerPortTo")
	}
	inRange := func(n int) bool { return n >= 1 && n <= 65535 }
	if single && !inRange(p.ContainerPort) || rng && (!inRange(p.ContainerPortFrom) || !inRange(p.ContainerPortTo) || p.ContainerPortFrom > p.ContainerPortTo) {
		return invalid("container port out of range")
	}
	pubSingle, pubRng := p.PublicPort != 0, p.PublicPortFrom != 0 || p.PublicPortTo != 0
	if !p.Public {
		if pubSingle || pubRng {
			return invalid("a non-public port has no public port")
		}
		return nil
	}
	if pubSingle == pubRng || pubSingle != single { // the mapping is 1:1: single to single, range to range of the same width
		return invalid("a public port needs publicPort (single) or publicPortFrom+publicPortTo (range) like the container side")
	}
	if pubSingle && !inRange(p.PublicPort) || pubRng && (!inRange(p.PublicPortFrom) || !inRange(p.PublicPortTo) || p.PublicPortFrom > p.PublicPortTo ||
		p.PublicPortTo-p.PublicPortFrom != p.ContainerPortTo-p.ContainerPortFrom) {
		return invalid("public port out of range or not as wide as the container range")
	}
	for i := 0; i < p.Width(); i++ {
		pub := p.PublicPort + i
		if pubRng {
			pub = p.PublicPortFrom + i
		}
		cont := p.ContainerPort + i
		if rng {
			cont = p.ContainerPortFrom + i
		}
		if ReservedPublicPort(pub) {
			return Errorf(CodePortsForbidden, "public port %d is reserved", pub)
		}
		if TargetPortForbidden(p.Proto, cont) {
			return Errorf(CodePortTargetForbidden, "container port %d may not be published", cont)
		}
	}
	return nil
}

// ImageVolume is a named volume of a container service (an Incus custom volume; the size is mandatory).
type ImageVolume struct {
	Name   string `json:"name"`
	Path   string `json:"path"`
	SizeGB int    `json:"sizeGB"`
}

func volumeErr(format string, a ...any) error { return Errorf(CodeVolumeInvalid, format, a...) }

// ValidateVolumes applies the path rules of ADR-0028 2.1: absolute and normalised, no "..", no duplicate or overlapping mount points,
// nothing below /proc, /sys, /dev, /run; the size is mandatory. Failures are container.volume_invalid.
func ValidateVolumes(vs []ImageVolume) error {
	if len(vs) > MaxImageVolumes {
		return volumeErr("at most %d volumes", MaxImageVolumes)
	}
	names := map[string]bool{}
	for i, v := range vs {
		if !volumeName.MatchString(v.Name) || names[v.Name] {
			return volumeErr("invalid or duplicate volume name")
		}
		names[v.Name] = true
		if v.SizeGB < 1 || v.SizeGB > 4096 {
			return volumeErr("volume %s needs sizeGB 1-4096", v.Name)
		}
		if len(v.Path) > 255 || !volumePath.MatchString(v.Path) || path.Clean(v.Path) != v.Path || strings.Contains(v.Path, "..") {
			return volumeErr("volume path must be absolute and normalised")
		}
		for _, bad := range []string{"/proc", "/sys", "/dev", "/run"} {
			if v.Path == bad || strings.HasPrefix(v.Path, bad+"/") {
				return volumeErr("volume path below %s is not allowed", bad)
			}
		}
		for _, w := range vs[:i] {
			if v.Path == w.Path || strings.HasPrefix(v.Path, w.Path+"/") || strings.HasPrefix(w.Path, v.Path+"/") {
				return volumeErr("volume paths %s and %s collide", w.Path, v.Path)
			}
		}
	}
	return nil
}

// ImageUpstream says how the edge talks to the service (scheme only; the address is always resolved by nexusd).
type ImageUpstream struct {
	Scheme string `json:"scheme"`
}

// ValidateImageEnv checks the environment of a container service (ADR-0028: name regex, no NUL/CR/LF, bounded; it maps only onto
// environment.<NAME> of the instance). Nested (compose) env is not accepted.
func ValidateImageEnv(e Env) error {
	if e.Nested != nil {
		return invalid("nested env is only allowed for compose apps")
	}
	if len(e.Flat) > MaxImageEnv {
		return invalid("env has too many entries (max %d)", MaxImageEnv)
	}
	total := 0
	for k, v := range e.Flat {
		if !imageEnvKey.MatchString(k) || len(v) > maxImageEnvValue || strings.ContainsAny(v, "\x00\r\n") || !utf8.ValidString(v) {
			return invalid("invalid env entry")
		}
		total += len(k) + len(v)
	}
	if total > maxImageEnvTotal {
		return invalid("env is too large")
	}
	return nil
}

// validate checks everything runtime "image" adds to DeployArgs (called by DeployArgs.Validate).
func (a DeployArgs) validateImage() error {
	i := a.Image
	if i.Digest == "" {
		return Errorf(CodeImageUnpinned, "runtime image needs image.digest (sha256:...)")
	}
	ref, err := ParseImage(i.Name, i.Tag, i.Digest)
	if err != nil {
		return err
	}
	if !RegistryAllowed(ref.Registry, DefaultRegistryAllowlist) {
		return Errorf(CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
	}
	if len(a.PolicyExceptions) != 0 {
		return opInvalid("policyExceptions never apply to container services")
	}
	if a.Limits == nil {
		return invalid("limits are required for runtime image")
	}
	if err := a.Limits.Validate(); err != nil {
		return err
	}
	if err := ValidateImageEnv(a.Env); err != nil {
		return err
	}
	if len(a.Ports) > MaxImagePorts {
		return invalid("at most %d port entries", MaxImagePorts)
	}
	names, public := map[string]bool{}, 0
	for _, p := range a.Ports {
		if err := p.validate(); err != nil {
			return err
		}
		if names[p.Name] {
			return invalid("duplicate port name")
		}
		names[p.Name] = true
		if p.Public {
			public += p.Width()
		}
		if p.Public && a.Port != nil && p.Proto == "tcp" && p.Covers(*a.Port) {
			return Errorf(CodePortsForbidden, "port %d is routed by the edge and may not be published as well", *a.Port)
		}
	}
	if public > MaxServicePorts {
		return Errorf(CodePortsForbidden, "at most %d public ports", MaxServicePorts)
	}
	if err := ValidateVolumes(a.Volumes); err != nil {
		return err
	}
	if len(a.Egress) > 0 {
		if err := ValidateEgressAllow(a.Egress); err != nil {
			return err
		}
	}
	if a.Upstream != nil && a.Upstream.Scheme != "http" && a.Upstream.Scheme != "https" {
		return invalid("upstream.scheme must be http or https")
	}
	if a.Upstream != nil && a.Port == nil {
		return opInvalid("upstream needs port")
	}
	if a.TLSInsecureInternal && (a.Upstream == nil || a.Upstream.Scheme != "https") {
		return opInvalid("tlsInsecureInternal needs upstream.scheme https")
	}
	return nil
}

// notForImage lists the fields only runtime image may carry.
func (a DeployArgs) imageFieldsSet() bool {
	return len(a.Ports) > 0 || len(a.Volumes) > 0 || a.Limits != nil || len(a.Egress) > 0 || a.Upstream != nil || a.TLSInsecureInternal || a.RunAsNonRoot
}

// ImageApprovalsResult is the result of image.approvals.list (BC-04): what the node's own list of approved images says.
// The list is READ-ONLY for the control plane: it is written on the host by the operator (`nexusd images approve`), there is no op for it.
type ImageApprovalsResult struct {
	Path    string          `json:"path"`
	State   string          `json:"state"` // ok | missing | insecure
	Entries []ImageApproval `json:"entries"`
}

// ImageApproval is one approved image: "registry/repo@sha256:...".
type ImageApproval struct {
	Image   string `json:"image"`
	Comment string `json:"comment,omitempty"`
}
