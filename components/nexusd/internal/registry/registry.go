// Package registry is nexusd's own, small client of the OCI distribution API (ADR-0028 section 3, contract "Registry-Client").
// It only reads metadata (manifests, the image config) for image.resolve and for the checks BEFORE a pull; the pull itself is
// done by Incus. Rules: https only; no redirect and no token realm outside the hosts of the registry; bounded size, time and
// number of requests; no proxy; digests of everything it reads are verified; public images only (no credentials exist).
//
// Provisional: the host tables below (token and blob hosts of the four default registries) are taken from the public
// behaviour of the registries, not measured; Phase 0 confirms them. A host missing there makes the pull fail closed.
package registry

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"regexp"
	"runtime"
	"sort"
	"strings"
	"syscall"
	"time"
	"unicode/utf8"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Hosts describes where one registry may send the client: the API endpoint, the hosts that may issue tokens (realm) and the
// hosts a blob redirect may point to (CDN). Everything else is refused.
type Hosts struct {
	Endpoint  string
	AuthHosts []string
	BlobHosts []string
}

var known = map[string]Hosts{
	"docker.io": {Endpoint: "registry-1.docker.io", AuthHosts: []string{"auth.docker.io"},
		BlobHosts: []string{"production.cloudflare.docker.com", "docker-images-prod.6aa30f8b08e16409b46e0173d6de2f56.r2.cloudflarestorage.com"}},
	"ghcr.io":             {Endpoint: "ghcr.io", AuthHosts: []string{"ghcr.io"}, BlobHosts: []string{"pkg-containers.githubusercontent.com"}},
	"registry.gitlab.com": {Endpoint: "registry.gitlab.com", AuthHosts: []string{"gitlab.com"}, BlobHosts: []string{"storage.googleapis.com"}},
	"quay.io":             {Endpoint: "quay.io", AuthHosts: []string{"quay.io"}, BlobHosts: []string{"cdn.quay.io", "cdn01.quay.io", "cdn02.quay.io", "cdn03.quay.io"}},
}

// Limits bound what the client reads and spends.
type Limits struct {
	Manifest, Config, Token int64 // response sizes in bytes
	Requests                int   // HTTP requests of one Resolve (redirects and token calls included)
	Redirects               int
	Timeout                 time.Duration // one Resolve
	CompressedBytes         int64         // sum of the compressed layers
	Layers                  int
}

// DefaultLimits are the production values.
var DefaultLimits = Limits{Manifest: 4 << 20, Config: 1 << 20, Token: 16 << 10, Requests: 12, Redirects: 3, Timeout: 45 * time.Second,
	CompressedBytes: ops.MaxImageCompressedBytes, Layers: ops.MaxImageLayers}

// Image is what Resolve learns about one image, all of it from verified, bounded responses.
type Image struct {
	Ref          ops.ImageRef // Digest = digest of the top-level manifest (what is pinned and pulled)
	OS, Arch     string
	Entrypoint   []string
	Cmd          []string
	User         string
	ExposedPorts []string
	Volumes      []string
	Compressed   int64
	Layers       int
}

// Client resolves images of the allowlisted registries.
type Client struct {
	Allow  []string
	Limits Limits

	arch       string
	tr         *http.Transport
	endpoints  map[string]string // test hook: registry name -> base URL
	extraHosts map[string]bool   // test hook: hosts treated as part of the registry
}

// New returns a client for the given registry names (the allowlist). It never uses a proxy.
func New(allow []string) *Client {
	c := &Client{Allow: allow, Limits: DefaultLimits, arch: runtime.GOARCH}
	d := &net.Dialer{Timeout: 10 * time.Second, Control: refuseInternal}
	c.tr = &http.Transport{Proxy: nil, DialContext: d.DialContext, TLSClientConfig: tlspolicy.Client(false),
		ResponseHeaderTimeout: 20 * time.Second, TLSHandshakeTimeout: 10 * time.Second, MaxIdleConnsPerHost: 2, DisableKeepAlives: true}
	return c
}

// refuseInternal runs at dial time on the address that was really resolved: a registry (or a CDN name it redirects to) that
// resolves to an internal address (SSRF into the cell network, the management network or the host) is never connected to.
func refuseInternal(_, address string, _ syscall.RawConn) error {
	host, _, err := net.SplitHostPort(address)
	if err != nil {
		return err
	}
	ip, err := netip.ParseAddr(host)
	if err != nil || internalAddress(ip) {
		return fmt.Errorf("connection to an internal address refused")
	}
	return nil
}

// internalPrefixes are the ranges a registry (or a CDN name it redirects to) must never resolve to, beyond what netip classifies:
// "this network", shared address space (CGNAT), IETF protocol assignments, benchmarking, reserved class E and broadcast, the
// documentation ranges, 6to4 relay, NAT64 and the discard prefix (BC-11). The cell network is private (10/8) and so covered.
var internalPrefixes = func() []netip.Prefix {
	var out []netip.Prefix
	for _, p := range []string{"0.0.0.0/8", "100.64.0.0/10", "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24", "198.18.0.0/15", "198.51.100.0/24",
		"203.0.113.0/24", "240.0.0.0/4", "64:ff9b::/96", "64:ff9b:1::/48", "100::/64", "2001::/32", "2001:db8::/32", "2002::/16", "fc00::/7"} {
		out = append(out, netip.MustParsePrefix(p))
	}
	return out
}()

// internalAddress: an IPv4-mapped IPv6 address is judged as the IPv4 address it carries.
func internalAddress(ip netip.Addr) bool {
	ip = ip.Unmap()
	if ip.IsLoopback() || ip.IsPrivate() || ip.IsLinkLocalUnicast() || ip.IsLinkLocalMulticast() || ip.IsMulticast() || ip.IsUnspecified() || ip.IsInterfaceLocalMulticast() {
		return true
	}
	for _, p := range internalPrefixes {
		if p.Contains(ip) {
			return true
		}
	}
	return false
}

func pullErr(format string, a ...any) *ops.Error {
	return ops.Errorf(ops.CodeImagePullFailed, format, a...)
}

type descriptor struct {
	MediaType string `json:"mediaType"`
	Digest    string `json:"digest"`
	Size      int64  `json:"size"`
	Platform  *struct {
		OS           string `json:"os"`
		Architecture string `json:"architecture"`
	} `json:"platform"`
}

type manifest struct {
	MediaType string       `json:"mediaType"`
	Manifests []descriptor `json:"manifests"`
	Config    descriptor   `json:"config"`
	Layers    []descriptor `json:"layers"`
}

type imageConfig struct {
	Architecture string `json:"architecture"`
	OS           string `json:"os"`
	Config       struct {
		User         string                    `json:"User"`
		WorkingDir   string                    `json:"WorkingDir"`
		StopSignal   string                    `json:"StopSignal"`
		Entrypoint   []string                  `json:"Entrypoint"`
		Cmd          []string                  `json:"Cmd"`
		Env          []string                  `json:"Env"`
		ExposedPorts map[string]map[string]any `json:"ExposedPorts"`
		Volumes      map[string]map[string]any `json:"Volumes"`
		Labels       map[string]string         `json:"Labels"`
	} `json:"config"`
}

var (
	digestRe   = regexp.MustCompile(`^sha256:[0-9a-f]{64}$`)
	bearerRe   = regexp.MustCompile(`(?i)^Bearer\s+(.*)$`)
	paramRe    = regexp.MustCompile(`([a-zA-Z_]+)="([^"]*)"`)
	serviceRe  = regexp.MustCompile(`^[A-Za-z0-9._:/-]{1,128}$`)
	layerTypes = map[string]bool{
		"application/vnd.oci.image.layer.v1.tar": true, "application/vnd.oci.image.layer.v1.tar+gzip": true, "application/vnd.oci.image.layer.v1.tar+zstd": true,
		"application/vnd.docker.image.rootfs.diff.tar.gzip": true,
	}
	acceptManifests = strings.Join([]string{"application/vnd.oci.image.index.v1+json", "application/vnd.docker.distribution.manifest.list.v2+json",
		"application/vnd.oci.image.manifest.v1+json", "application/vnd.docker.distribution.manifest.v2+json"}, ", ")
)

// session is the state of ONE Resolve: request budget, token, the hosts this registry may use.
type session struct {
	c     *Client
	base  *url.URL // API base (https)
	hosts Hosts
	repo  string
	n     int
	token string
}

func (c *Client) newSession(reg string) (*session, error) {
	if !ops.RegistryAllowed(reg, c.Allow) {
		return nil, ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", reg)
	}
	h, ok := known[reg]
	if !ok {
		h = Hosts{Endpoint: reg, AuthHosts: []string{reg}}
	}
	base := "https://" + h.Endpoint
	if b, ok := c.endpoints[reg]; ok {
		base = b
	}
	u, err := url.Parse(base)
	if err != nil || u.Scheme != "https" {
		return nil, pullErr("registry endpoint is not https")
	}
	return &session{c: c, base: u, hosts: h}, nil
}

func (s *session) hostOK(host string, list []string) bool {
	for _, h := range list {
		if h == host {
			return true
		}
	}
	return s.c.extraHosts[host]
}

// httpClient builds the client of the session: no redirect away from the hosts of the registry, at most Redirects hops, https only.
func (s *session) httpClient() *http.Client {
	return &http.Client{Transport: s.c.tr, CheckRedirect: func(req *http.Request, via []*http.Request) error {
		if len(via) > s.c.Limits.Redirects {
			return pullErr("too many redirects")
		}
		host := req.URL.Hostname()
		if req.URL.Scheme != "https" || (req.URL.Port() != "" && req.URL.Port() != "443" && !s.c.extraHosts[host]) || req.URL.User != nil ||
			!(host == s.base.Hostname() || s.hostOK(host, s.hosts.BlobHosts) || s.hostOK(host, []string{s.hosts.Endpoint})) {
			return ops.Errorf(ops.CodeImageRegistryForbidden, "redirect to %q is not allowed", host)
		}
		return nil
	}}
}

// get fetches one URL under the request budget; the body is limited to max bytes (more: error). The bearer token is only sent to
// the API host of the registry, never to a CDN a redirect points to.
func (s *session) get(ctx context.Context, rawURL, accept string, max int64, retry bool) ([]byte, http.Header, error) {
	if s.n++; s.n > s.c.Limits.Requests {
		return nil, nil, pullErr("too many requests to the registry")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, rawURL, nil)
	if err != nil {
		return nil, nil, pullErr("invalid registry URL")
	}
	if accept != "" {
		req.Header.Set("Accept", accept)
	}
	if s.token != "" && req.URL.Host == s.base.Host {
		req.Header.Set("Authorization", "Bearer "+s.token)
	}
	resp, err := s.httpClient().Do(req)
	if err != nil {
		if oe, ok := unwrapOps(err); ok {
			return nil, nil, oe
		}
		return nil, nil, pullErr("registry request failed")
	}
	defer resp.Body.Close()
	if resp.StatusCode == http.StatusUnauthorized && retry && s.token == "" {
		if err := s.authenticate(ctx, resp.Header.Get("Www-Authenticate")); err != nil {
			return nil, nil, err
		}
		return s.get(ctx, rawURL, accept, max, false)
	}
	if resp.StatusCode != http.StatusOK {
		return nil, nil, pullErr("registry answered %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, max+1))
	if err != nil {
		return nil, nil, pullErr("registry response unreadable")
	}
	if int64(len(data)) > max {
		return nil, nil, pullErr("registry response exceeds %d bytes", max)
	}
	return data, resp.Header, nil
}

func unwrapOps(err error) (*ops.Error, bool) {
	for err != nil {
		if oe, ok := err.(*ops.Error); ok {
			return oe, true
		}
		u, ok := err.(interface{ Unwrap() error })
		if !ok {
			return nil, false
		}
		err = u.Unwrap()
	}
	return nil, false
}

// authenticate answers a "Bearer" challenge anonymously. The realm host must belong to the registry; scope is our own.
func (s *session) authenticate(ctx context.Context, challenge string) error {
	m := bearerRe.FindStringSubmatch(challenge)
	if m == nil {
		return pullErr("registry requires an authentication this client does not support")
	}
	params := map[string]string{}
	for _, p := range paramRe.FindAllStringSubmatch(m[1], -1) {
		params[strings.ToLower(p[1])] = p[2]
	}
	realm, err := url.Parse(params["realm"])
	if err != nil || realm.Scheme != "https" || realm.User != nil || (realm.Port() != "" && realm.Port() != "443" && !s.c.extraHosts[realm.Hostname()]) ||
		!s.hostOK(realm.Hostname(), append(append([]string{}, s.hosts.AuthHosts...), s.hosts.Endpoint)) {
		return ops.Errorf(ops.CodeImageRegistryForbidden, "token realm is not a host of the registry")
	}
	q := url.Values{}
	if svc := params["service"]; svc != "" {
		if !serviceRe.MatchString(svc) {
			return pullErr("invalid token service")
		}
		q.Set("service", svc)
	}
	q.Set("scope", "repository:"+s.repo+":pull")
	realm.RawQuery = q.Encode()
	data, _, err := s.get(ctx, realm.String(), "application/json", s.c.Limits.Token, false)
	if err != nil {
		return err
	}
	var tok struct {
		Token       string `json:"token"`
		AccessToken string `json:"access_token"`
	}
	if json.Unmarshal(data, &tok) != nil {
		return pullErr("registry token unreadable")
	}
	if s.token = tok.Token; s.token == "" {
		s.token = tok.AccessToken
	}
	if s.token == "" || strings.ContainsAny(s.token, "\r\n \t") {
		s.token = ""
		return pullErr("registry issued no usable token")
	}
	return nil
}

func sum(data []byte) string {
	h := sha256.Sum256(data)
	return "sha256:" + hex.EncodeToString(h[:])
}

// fetchManifest reads a manifest by tag or digest and verifies it. The digest of the bytes read is returned.
func (s *session) fetchManifest(ctx context.Context, repo, reference string) (manifest, string, error) {
	data, hdr, err := s.get(ctx, s.base.String()+"/v2/"+repo+"/manifests/"+url.PathEscape(reference), acceptManifests, s.c.Limits.Manifest, true)
	if err != nil {
		return manifest{}, "", err
	}
	got := sum(data)
	if digestRe.MatchString(reference) && got != reference {
		return manifest{}, "", ops.Errorf(ops.CodeImageDigestMismatch, "manifest does not match the requested digest")
	}
	if h := hdr.Get("Docker-Content-Digest"); h != "" && h != got {
		return manifest{}, "", ops.Errorf(ops.CodeImageDigestMismatch, "registry digest header does not match the manifest")
	}
	var m manifest
	if err := json.Unmarshal(data, &m); err != nil {
		return manifest{}, "", pullErr("manifest unreadable")
	}
	return m, got, nil
}

// Resolve reads the metadata of ref (by digest if set, else by tag) and checks platform and size limits before anything is pulled.
func (c *Client) Resolve(ctx context.Context, ref ops.ImageRef) (Image, error) {
	if ref.Digest == "" && ref.Tag == "" {
		return Image{}, ops.Errorf(ops.CodeArgsInvalid, "tag or digest required")
	}
	s, err := c.newSession(ref.Registry)
	if err != nil {
		return Image{}, err
	}
	s.repo = ref.Repo
	ctx, cancel := context.WithTimeout(ctx, c.Limits.Timeout)
	defer cancel()
	reference := ref.Digest
	if reference == "" {
		reference = ref.Tag
	}
	m, top, err := s.fetchManifest(ctx, ref.Repo, reference)
	if err != nil {
		return Image{}, err
	}
	if len(m.Manifests) > 0 { // index: pick linux/<our arch>
		var pick *descriptor
		for i := range m.Manifests {
			d := &m.Manifests[i]
			if d.Platform != nil && d.Platform.OS == "linux" && d.Platform.Architecture == c.arch {
				pick = d
				break
			}
		}
		if pick == nil {
			return Image{}, ops.Errorf(ops.CodeImageUnsupportedPlatform, "no linux/%s image in the index", c.arch)
		}
		if !digestRe.MatchString(pick.Digest) {
			return Image{}, pullErr("invalid digest in the index")
		}
		if m, _, err = s.fetchManifest(ctx, ref.Repo, pick.Digest); err != nil {
			return Image{}, err
		}
		if len(m.Manifests) > 0 {
			return Image{}, pullErr("nested index")
		}
	}
	if !digestRe.MatchString(m.Config.Digest) || m.Config.Size < 0 || m.Config.Size > c.Limits.Config || len(m.Layers) == 0 {
		return Image{}, pullErr("manifest is not an image manifest")
	}
	if len(m.Layers) > c.Limits.Layers {
		return Image{}, ops.Errorf(ops.CodeImageTooLarge, "image has %d layers (limit %d)", len(m.Layers), c.Limits.Layers)
	}
	total := m.Config.Size
	for _, l := range m.Layers {
		if !layerTypes[l.MediaType] || !digestRe.MatchString(l.Digest) || l.Size < 0 {
			return Image{}, pullErr("unsupported or invalid layer")
		}
		if total += l.Size; total > c.Limits.CompressedBytes || total < 0 {
			return Image{}, ops.Errorf(ops.CodeImageTooLarge, "image is larger than %d bytes compressed", c.Limits.CompressedBytes)
		}
	}
	blob, _, err := s.get(ctx, s.base.String()+"/v2/"+ref.Repo+"/blobs/"+m.Config.Digest, "application/json", c.Limits.Config, true)
	if err != nil {
		return Image{}, err
	}
	if sum(blob) != m.Config.Digest {
		return Image{}, ops.Errorf(ops.CodeImageDigestMismatch, "image config does not match its digest")
	}
	var cfg imageConfig
	if err := json.Unmarshal(blob, &cfg); err != nil {
		return Image{}, pullErr("image config unreadable")
	}
	if cfg.OS != "linux" || cfg.Architecture != c.arch {
		return Image{}, ops.Errorf(ops.CodeImageUnsupportedPlatform, "image is %s/%s, this node runs linux/%s", cfg.OS, cfg.Architecture, c.arch)
	}
	img := Image{Ref: ref, OS: cfg.OS, Arch: cfg.Architecture, User: cfg.Config.User, Entrypoint: cfg.Config.Entrypoint, Cmd: cfg.Config.Cmd,
		Compressed: total, Layers: len(m.Layers)}
	img.Ref.Digest = top
	for k := range cfg.Config.ExposedPorts {
		img.ExposedPorts = append(img.ExposedPorts, k)
	}
	for k := range cfg.Config.Volumes {
		img.Volumes = append(img.Volumes, k)
	}
	sort.Strings(img.ExposedPorts)
	sort.Strings(img.Volumes)
	// config with control characters is refused (it is shown in the panel and ends up in logs); VOLUME/EXPOSE are display only
	check := append(append(append(append([]string{img.User}, img.Entrypoint...), img.Cmd...), img.ExposedPorts...), img.Volumes...)
	check = append(check, cfg.Config.Env...)
	check = append(check, cfg.Config.WorkingDir, cfg.Config.StopSignal) // WorkingDir ends up as oci.cwd and in the exec request (BC-11)
	for k, v := range cfg.Config.Labels {
		check = append(check, k, v)
	}
	if len(check) > 4096 {
		return Image{}, ops.Errorf(ops.CodeArgsInvalid, "image configuration is too large")
	}
	for _, v := range check {
		if len(v) > 4096 || !utf8.ValidString(v) || strings.ContainsFunc(v, func(r rune) bool { return r < 0x20 || r == 0x7f }) {
			return Image{}, ops.Errorf(ops.CodeArgsInvalid, "image configuration contains control characters")
		}
	}
	return img, nil
}
