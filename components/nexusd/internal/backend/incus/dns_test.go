package incus

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// fakePDNS imitates the part of the PowerDNS Authoritative API v1 that nexusd uses
// (https://doc.powerdns.com/authoritative/http-api/): zones, PATCH of RRsets with
// changetype REPLACE|DELETE, metadata, cryptokeys, tsigkeys, notify. It checks the
// X-API-Key header and records every request.
type fakePDNS struct {
	mu     sync.Mutex
	key    string
	zones  map[string]*pdnsFakeZone
	tsig   map[string]string // name. -> key (base64)
	log    []string          // "METHOD path"
	bodies []string
	nextID int
}

type pdnsFakeZone struct {
	kind    string
	serial  int64
	masters []string
	dnssec  bool
	rrsets  map[string]pdnsRRset // "name/type"
	meta    map[string][]string
	keys    []pdnsCryptokey
}

const pdnsBase = "/api/v1/servers/localhost"

func newFakePDNS(t *testing.T, key string) (*fakePDNS, *httptest.Server) {
	f := &fakePDNS{key: key, zones: map[string]*pdnsFakeZone{}, tsig: map[string]string{}}
	srv := httptest.NewServer(http.HandlerFunc(f.serve))
	t.Cleanup(srv.Close)
	return f, srv
}

func (f *fakePDNS) count(prefix string) int {
	f.mu.Lock()
	defer f.mu.Unlock()
	n := 0
	for _, l := range f.log {
		if strings.HasPrefix(l, prefix) {
			n++
		}
	}
	return n
}

func jerr(w http.ResponseWriter, code int, msg string) {
	w.WriteHeader(code)
	json.NewEncoder(w).Encode(map[string]string{"error": msg})
}

func (z *pdnsFakeZone) view(id string, rrsets bool) pdnsZone {
	out := pdnsZone{ID: id, Name: id, Kind: z.kind, Serial: z.serial, EditedSerial: z.serial, DNSSEC: z.dnssec, Masters: z.masters}
	if rrsets {
		var keys []string
		for k := range z.rrsets {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		for _, k := range keys {
			out.RRsets = append(out.RRsets, z.rrsets[k])
		}
	}
	return out
}

func (f *fakePDNS) serve(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	defer f.mu.Unlock()
	var raw map[string]json.RawMessage
	body := ""
	if r.Body != nil {
		var b strings.Builder
		dec := json.NewDecoder(r.Body)
		if err := dec.Decode(&raw); err == nil {
			rb, _ := json.Marshal(raw)
			b.Write(rb)
		}
		body = b.String()
	}
	f.log = append(f.log, r.Method+" "+r.URL.Path)
	f.bodies = append(f.bodies, body)
	w.Header().Set("Content-Type", "application/json")
	if r.Header.Get("X-API-Key") != f.key {
		jerr(w, 401, "Unauthorized")
		return
	}
	path := strings.TrimPrefix(r.URL.Path, pdnsBase)
	switch {
	case path == "" && r.Method == "GET":
		json.NewEncoder(w).Encode(map[string]string{"id": "localhost"})
	case path == "/zones" && r.Method == "GET":
		var ids []string
		for id := range f.zones {
			ids = append(ids, id)
		}
		sort.Strings(ids)
		out := []pdnsZone{}
		for _, id := range ids {
			out = append(out, f.zones[id].view(id, false))
		}
		json.NewEncoder(w).Encode(out)
	case path == "/zones" && r.Method == "POST":
		var name, kind string
		json.Unmarshal(raw["name"], &name)
		json.Unmarshal(raw["kind"], &kind)
		if _, ok := f.zones[name]; ok {
			jerr(w, 409, "Conflict: Zone '"+name+"' already exists")
			return
		}
		z := &pdnsFakeZone{kind: kind, serial: 2026112401, rrsets: map[string]pdnsRRset{}, meta: map[string][]string{}}
		json.Unmarshal(raw["masters"], &z.masters)
		var rr []pdnsRRset
		json.Unmarshal(raw["rrsets"], &rr)
		for _, r := range rr {
			r.ChangeType = ""
			z.rrsets[r.Name+"/"+r.Type] = r
		}
		f.zones[name] = z
		w.WriteHeader(201)
		json.NewEncoder(w).Encode(z.view(name, true))
	case strings.HasPrefix(path, "/tsigkeys"):
		f.tsigKeys(w, r, path, raw)
	case strings.HasPrefix(path, "/zones/"):
		f.zoneRoute(w, r, strings.TrimPrefix(path, "/zones/"), raw)
	default:
		jerr(w, 404, "Not Found")
	}
}

func (f *fakePDNS) tsigKeys(w http.ResponseWriter, r *http.Request, path string, raw map[string]json.RawMessage) {
	id := strings.TrimPrefix(strings.TrimPrefix(path, "/tsigkeys"), "/")
	switch {
	case r.Method == "POST" && id == "":
		var name, key string
		json.Unmarshal(raw["name"], &name)
		json.Unmarshal(raw["key"], &key)
		f.tsig[name+"."] = key
		w.WriteHeader(201)
		json.NewEncoder(w).Encode(map[string]string{"id": name + ".", "name": name})
	case r.Method == "GET" && id != "":
		if _, ok := f.tsig[id]; !ok {
			jerr(w, 404, "Not Found")
			return
		}
		json.NewEncoder(w).Encode(map[string]string{"id": id, "name": id})
	case r.Method == "PUT" && id != "":
		if _, ok := f.tsig[id]; !ok {
			jerr(w, 404, "Not Found")
			return
		}
		var key string
		json.Unmarshal(raw["key"], &key)
		f.tsig[id] = key
		json.NewEncoder(w).Encode(map[string]string{"id": id})
	default:
		jerr(w, 404, "Not Found")
	}
}

func (f *fakePDNS) zoneRoute(w http.ResponseWriter, r *http.Request, rest string, raw map[string]json.RawMessage) {
	id, sub, _ := strings.Cut(rest, "/")
	z := f.zones[id]
	if z == nil {
		jerr(w, 404, "Could not find domain '"+id+"'")
		return
	}
	switch {
	case sub == "" && r.Method == "GET":
		json.NewEncoder(w).Encode(z.view(id, r.URL.Query().Get("rrsets") != "false"))
	case sub == "" && r.Method == "DELETE":
		delete(f.zones, id)
		w.WriteHeader(204)
	case sub == "" && r.Method == "PUT":
		if v, ok := raw["kind"]; ok {
			json.Unmarshal(v, &z.kind)
		}
		if v, ok := raw["masters"]; ok {
			json.Unmarshal(v, &z.masters)
		}
		if v, ok := raw["dnssec"]; ok {
			json.Unmarshal(v, &z.dnssec)
			if z.dnssec && len(z.keys) == 0 && f.nextID >= 0 {
				f.nextID++
				z.keys = []pdnsCryptokey{{ID: f.nextID, KeyType: "csk", Active: true, DS: []string{
					"12345 13 1 aaaa", "12345 13 2 " + strings.Repeat("ab", 32), "12345 13 4 " + strings.Repeat("cd", 48)}}}
			}
		}
		w.WriteHeader(204)
	case sub == "" && r.Method == "PATCH":
		var rr []pdnsRRset
		json.Unmarshal(raw["rrsets"], &rr)
		for _, s := range rr {
			if s.Type == "CNAME" && s.ChangeType == "REPLACE" {
				for k, o := range z.rrsets {
					if o.Name == s.Name && o.Type != "CNAME" {
						jerr(w, 422, "RRset "+s.Name+" IN CNAME: Conflicts with pre-existing RRset "+k)
						return
					}
				}
			}
		}
		for _, s := range rr {
			k := s.Name + "/" + s.Type
			if s.ChangeType == "DELETE" {
				delete(z.rrsets, k)
			} else {
				s.ChangeType = ""
				z.rrsets[k] = s
			}
		}
		z.serial++
		w.WriteHeader(204)
	case strings.HasPrefix(sub, "metadata/"):
		kind := strings.TrimPrefix(sub, "metadata/")
		switch r.Method {
		case "PUT":
			var m []string
			json.Unmarshal(raw["metadata"], &m)
			z.meta[kind] = m
			json.NewEncoder(w).Encode(map[string]any{"kind": kind, "metadata": m})
		case "DELETE":
			delete(z.meta, kind)
			w.WriteHeader(204)
		}
	case sub == "cryptokeys" && r.Method == "GET":
		out := z.keys
		if out == nil {
			out = []pdnsCryptokey{}
		}
		json.NewEncoder(w).Encode(out)
	case sub == "cryptokeys" && r.Method == "POST":
		f.nextID++
		z.keys = append(z.keys, pdnsCryptokey{ID: f.nextID, KeyType: "csk", Active: true, DS: []string{"777 13 2 " + strings.Repeat("ef", 32)}})
		w.WriteHeader(201)
		json.NewEncoder(w).Encode(z.keys[len(z.keys)-1])
	case strings.HasPrefix(sub, "cryptokeys/"):
		kid, _ := strconv.Atoi(strings.TrimPrefix(sub, "cryptokeys/"))
		for i, k := range z.keys {
			if k.ID != kid {
				continue
			}
			if r.Method == "DELETE" {
				z.keys = append(z.keys[:i], z.keys[i+1:]...)
			} else if r.Method == "PUT" {
				z.keys[i].Active = false
			}
			w.WriteHeader(204)
			return
		}
		jerr(w, 404, "Not Found")
	case sub == "notify" && r.Method == "PUT":
		json.NewEncoder(w).Encode(map[string]string{"result": "Notification queued"})
	default:
		jerr(w, 404, "Not Found")
	}
}

// ---- tests ----

// ensureDNS provisions p-dns against the mock Incus and points nexusd at the PowerDNS mock.
func ensureDNS(t *testing.T) (*mockIncus, *Backend, *fakePDNS, context.Context) {
	t.Helper()
	m, b, ctx := sshMockBackend(t)
	key, err := b.dnsAPIKey()
	if err != nil {
		t.Fatal(err)
	}
	f, srv := newFakePDNS(t, key)
	b.dns.baseURL = srv.URL
	if _, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "dns", Version: "1", Image: dg}); err != nil {
		t.Fatal(err)
	}
	return m, b, f, ctx
}

func zoneArgs(zone string) ops.DNSZoneSetArgs {
	return ops.DNSZoneSetArgs{Zone: zone, Kind: "primary", Nameservers: []string{"ns1.example.net", "ns2.example.net"}, SOAContact: "hostmaster." + zone, DefaultTTL: 3600}
}

func TestPlatformDNSProvisioning(t *testing.T) {
	m, b, f, ctx := ensureDNS(t)
	in, err := b.instance(ctx, dnsCellName)
	if err != nil || in.Config[keyIP] != b.platformIP("dns") || in.Config[keyRole] != "dns" {
		t.Fatalf("dns cell: %+v err=%v", in.Config, err)
	}
	log := strings.Join(flatten(m.execs), " ")
	for _, want := range []string{"pdns-server", "pdns-backend-lmdb", "enable pdns", "restart pdns"} {
		if !strings.Contains(log, want) {
			t.Errorf("exec log lacks %q: %s", want, log)
		}
	}
	key, _ := b.dnsAPIKey()
	conf := string(m.files[dnsCellName+"\x00"+dnsConfPath])
	for _, want := range []string{
		"launch=lmdb", "api-key=" + key, "local-address=" + b.platformIP("dns"), "local-port=53",
		"webserver-address=" + b.platformIP("dns"), "webserver-allow-from=10.77.0.1/32", "api=yes",
	} {
		if !strings.Contains(conf, want) {
			t.Errorf("pdns.conf lacks %q:\n%s", want, conf)
		}
	}
	if strings.Contains(conf, "0.0.0.0") {
		t.Error("nothing may listen on 0.0.0.0")
	}
	if h := m.fileHdr[dnsCellName+"\x00"+dnsConfPath]; h.Get("X-Incus-mode") != "0600" {
		t.Errorf("pdns.conf mode %q", h.Get("X-Incus-mode"))
	}
	if st, err := os.Stat(filepath.Join(b.dnsDir(), "api-key")); err != nil || st.Mode().Perm() != 0o600 {
		t.Errorf("api-key file: %v %v", st, err)
	}
	if f.count("GET "+pdnsBase) == 0 {
		t.Error("the API was not probed")
	}
	// platform.cell.status probes the API
	res, err := b.PlatformCellStatus(ctx, ops.PlatformCellStatusArgs{Role: "dns"})
	if err != nil || len(res.Cells) != 1 || res.Cells[0].Health != "healthy" {
		t.Errorf("status: %+v %v", res, err)
	}
	// a second ensure with a ready cell and the same config changes nothing and does not restart
	m.exec = func(argv []string) (int, string) { return 0, "" }
	m.files[dnsCellName+"\x00"+dnsConfPath] = []byte(conf)
	before := len(m.execs)
	r, err := b.PlatformCellEnsure(ctx, ops.PlatformCellEnsureArgs{Role: "dns", Version: "1", Image: dg})
	if err != nil || r.Changed || r.Restarted {
		t.Errorf("second ensure: %+v %v", r, err)
	}
	for _, e := range m.execs[before:] {
		if strings.Contains(strings.Join(e, " "), "restart") {
			t.Errorf("unexpected restart: %v", e)
		}
	}
	// the key never reaches a result
	raw, _ := json.Marshal(r)
	if strings.Contains(string(raw), key) {
		t.Error("API key in result")
	}
}

func TestDNSOpsNeedTheCell(t *testing.T) {
	_, b, ctx := sshMockBackend(t)
	if _, err := b.DNSZoneSet(ctx, zoneArgs("example.com")); err == nil || !strings.Contains(err.Error(), "platform.cell.ensure") {
		t.Errorf("want a hint to run platform.cell.ensure, got %v", err)
	}
}

func TestDNSZoneLifecycle(t *testing.T) {
	_, b, f, ctx := ensureDNS(t)
	a := zoneArgs("example.com")
	r1, err := b.DNSZoneSet(ctx, a)
	if err != nil {
		t.Fatal(err)
	}
	z := f.zones["example.com."]
	if z == nil || z.kind != "Native" {
		t.Fatalf("zone: %+v", z)
	}
	soa := z.rrsets["example.com./SOA"].Records[0].Content
	if !strings.HasPrefix(soa, "ns1.example.net. hostmaster.example.com. 2026") {
		t.Errorf("soa %q", soa)
	}
	ns := z.rrsets["example.com./NS"]
	if ns.TTL != 3600 || len(ns.Records) != 2 || ns.Records[0].Content != "ns1.example.net." {
		t.Errorf("ns %+v", ns)
	}
	if r1.DNSSEC.Status != "off" || len(r1.DNSSEC.DSRecords) != 0 {
		t.Errorf("dnssec %+v", r1.DNSSEC)
	}
	// idempotent: the same call writes nothing
	patches := f.count("PATCH ")
	r2, err := b.DNSZoneSet(ctx, a)
	if err != nil || r2.Serial != r1.Serial || f.count("PATCH ") != patches {
		t.Errorf("second call: %+v %v patches %d->%d", r2, err, patches, f.count("PATCH "))
	}
	// nameserver change replaces only the NS set
	a.Nameservers = []string{"ns1.example.net", "ns3.example.net"}
	r3, err := b.DNSZoneSet(ctx, a)
	if err != nil || r3.Serial <= r2.Serial || z.rrsets["example.com./NS"].Records[1].Content != "ns3.example.net." {
		t.Errorf("ns change: %+v %v", r3, err)
	}
	// DNSSEC on: DS records of digest type 2 and 4 (no SHA-1)
	a.DNSSEC = true
	r4, err := b.DNSZoneSet(ctx, a)
	if err != nil || r4.DNSSEC.Status != "active" || len(r4.DNSSEC.DSRecords) != 2 {
		t.Fatalf("dnssec on: %+v %v", r4, err)
	}
	if d := r4.DNSSEC.DSRecords[0]; d.KeyTag != 12345 || d.Algorithm != 13 || d.DigestType != 2 || d.Digest != strings.Repeat("ab", 32) {
		t.Errorf("ds %+v", d)
	}
	// and again: still one key
	if _, err := b.DNSZoneSet(ctx, a); err != nil || len(z.keys) != 1 {
		t.Errorf("keys %d %v", len(z.keys), err)
	}
	// DNSSEC off removes the keys
	a.DNSSEC = false
	r5, err := b.DNSZoneSet(ctx, a)
	if err != nil || r5.DNSSEC.Status != "off" || len(z.keys) != 0 || z.dnssec {
		t.Errorf("dnssec off: %+v %v keys=%d", r5, err, len(z.keys))
	}
	// status
	st, err := b.DNSZoneStatus(ctx, ops.DNSZoneStatusArgs{})
	if err != nil || len(st.Zones) != 1 || st.Zones[0].Zone != "example.com" || st.Zones[0].Kind != "primary" || st.Zones[0].DNSSEC != "off" {
		t.Errorf("status %+v %v", st, err)
	}
	if _, err := b.DNSZoneStatus(ctx, ops.DNSZoneStatusArgs{Zone: "nope.example"}); !isCode(err, ops.CodeDNSZoneNotFound) {
		t.Errorf("status of unknown zone: %v", err)
	}
	// delete
	if _, err := b.DNSZoneDelete(ctx, ops.DNSZoneRef{Zone: "example.com"}); err != nil || f.zones["example.com."] != nil {
		t.Errorf("delete: %v", err)
	}
	if _, err := b.DNSZoneDelete(ctx, ops.DNSZoneRef{Zone: "example.com"}); !isCode(err, ops.CodeDNSZoneNotFound) {
		t.Errorf("delete twice: %v", err)
	}
}

func isCode(err error, code string) bool {
	oe, ok := err.(*ops.Error)
	return ok && oe.Code == code
}

func TestDNSRecordSetAndDelete(t *testing.T) {
	_, b, f, ctx := ensureDNS(t)
	if _, err := b.DNSRecordSet(ctx, ops.DNSRecordSetArgs{Zone: "nope.example", RRsets: []ops.DNSRRset{{Name: "nope.example", Type: "A", TTL: 300, Records: []string{"192.0.2.1"}}}}); !isCode(err, ops.CodeDNSZoneNotFound) {
		t.Errorf("unknown zone: %v", err)
	}
	if _, err := b.DNSZoneSet(ctx, zoneArgs("example.com")); err != nil {
		t.Fatal(err)
	}
	set := ops.DNSRecordSetArgs{Zone: "example.com", RRsets: []ops.DNSRRset{
		{Name: "www.example.com", Type: "A", TTL: 300, Records: []string{"192.0.2.2", "192.0.2.1"}},
		{Name: "example.com", Type: "TXT", TTL: 300, Records: []string{`"v=spf1 mx -all"`}},
		{Name: "example.com", Type: "MX", TTL: 3600, Records: []string{"10 mail.example.com"}},
		{Name: "AAAA.example.com", Type: "AAAA", TTL: 300, Records: []string{"2001:DB8::1"}},
	}}
	set.RRsets[3].Name = "v6.example.com"
	r1, err := b.DNSRecordSet(ctx, set)
	if err != nil {
		t.Fatal(err)
	}
	z := f.zones["example.com."]
	if got := z.rrsets["www.example.com./A"]; got.TTL != 300 || len(got.Records) != 2 || got.ChangeType != "" {
		t.Errorf("A set %+v", got)
	}
	if z.rrsets["example.com./MX"].Records[0].Content != "10 mail.example.com." {
		t.Errorf("MX target must carry the dot: %+v", z.rrsets["example.com./MX"])
	}
	if z.rrsets["v6.example.com./AAAA"].Records[0].Content != "2001:db8::1" {
		t.Errorf("AAAA %+v", z.rrsets["v6.example.com./AAAA"])
	}
	// the PATCH used REPLACE with the whole set
	var sawReplace bool
	for i, l := range f.log {
		if l == "PATCH "+pdnsBase+"/zones/example.com." && strings.Contains(f.bodies[i], `"changetype":"REPLACE"`) && strings.Contains(f.bodies[i], "www.example.com.") {
			sawReplace = true
		}
	}
	if !sawReplace {
		t.Error("no PATCH with changetype REPLACE")
	}
	// RRset semantics: a shorter set replaces the old one, an identical call does not move the serial
	set2 := ops.DNSRecordSetArgs{Zone: "example.com", RRsets: []ops.DNSRRset{{Name: "www.example.com", Type: "A", TTL: 300, Records: []string{"192.0.2.9"}}}}
	r2, err := b.DNSRecordSet(ctx, set2)
	if err != nil || r2.Serial <= r1.Serial || len(z.rrsets["www.example.com./A"].Records) != 1 {
		t.Fatalf("replace: %+v %v", r2, err)
	}
	r3, err := b.DNSRecordSet(ctx, set2)
	if err != nil || r3.Serial != r2.Serial {
		t.Errorf("idempotent set moved the serial: %+v %v", r3, err)
	}
	// delete: DELETE changetype, absent sets are ignored without a write
	del := ops.DNSRecordDeleteArgs{Zone: "example.com", RRsets: []ops.DNSRRsetRef{{Name: "www.example.com", Type: "A"}, {Name: "gone.example.com", Type: "A"}}}
	r4, err := b.DNSRecordDelete(ctx, del)
	if err != nil || r4.Serial <= r3.Serial || z.rrsets["www.example.com./A"].Name != "" {
		t.Fatalf("delete: %+v %v", r4, err)
	}
	patches := f.count("PATCH ")
	r5, err := b.DNSRecordDelete(ctx, del)
	if err != nil || r5.Serial != r4.Serial || f.count("PATCH ") != patches {
		t.Errorf("second delete: %+v %v", r5, err)
	}
	// PowerDNS refuses a CNAME next to other data: dns.record_invalid with the index of the set
	_, err = b.DNSRecordSet(ctx, ops.DNSRecordSetArgs{Zone: "example.com", RRsets: []ops.DNSRRset{
		{Name: "ok.example.com", Type: "A", TTL: 300, Records: []string{"192.0.2.3"}},
		{Name: "v6.example.com", Type: "CNAME", TTL: 300, Records: []string{"x.example.net"}},
	}})
	oe, ok := err.(*ops.Error)
	if !ok || oe.Code != ops.CodeDNSRecordInvalid || oe.Params["rrset"] != 1 {
		t.Errorf("conflict: %v", err)
	}
	if strings.Contains(strings.ToLower(oe.Message), "x-api-key") {
		t.Error("error leaks a header")
	}
}

func TestDNSSecondaryZonesAndTransfers(t *testing.T) {
	_, b, f, ctx := ensureDNS(t)
	sec := zoneArgs("example.org")
	sec.Kind, sec.Masters, sec.TSIGKey = "secondary", []string{"10.9.0.1"}, "axfr-main"
	if _, err := b.DNSZoneSet(ctx, sec); err == nil || !strings.Contains(err.Error(), "dns.secondary.set") {
		t.Fatalf("a secondary without a key must fail with a hint: %v", err)
	}
	if _, err := b.DNSZoneSet(ctx, zoneArgs("example.com")); err != nil {
		t.Fatal(err)
	}
	secret := strings.Repeat("QUJD", 10)
	r, err := b.DNSSecondarySet(ctx, ops.DNSSecondarySetArgs{TSIGKeyName: "axfr-main", TSIGSecret: secret, Algorithm: "hmac-sha256", AllowAxfrFrom: []string{"10.9.0.0/24"}, NotifyTo: []string{"10.9.0.2"}})
	if err != nil || r.TSIGKeyName != "axfr-main" || r.AppliedAt == "" {
		t.Fatal(r, err)
	}
	if f.tsig["axfr-main."] != secret {
		t.Error("key not stored in PowerDNS")
	}
	raw, _ := json.Marshal(r)
	if strings.Contains(string(raw), secret) {
		t.Error("secret in result")
	}
	// the secret is not kept by nexusd
	filepath.Walk(b.NodeDir, func(p string, info os.FileInfo, err error) error {
		if err == nil && !info.IsDir() {
			if data, _ := os.ReadFile(p); strings.Contains(string(data), secret) {
				t.Errorf("secret on disk: %s", p)
			}
		}
		return nil
	})
	// existing primary zone: master kind, AXFR only with TSIG and from the allowed addresses, notify to the secondary
	z := f.zones["example.com."]
	if z.kind != "Master" || strings.Join(z.meta["TSIG-ALLOW-AXFR"], ",") != "axfr-main" ||
		strings.Join(z.meta["ALLOW-AXFR-FROM"], ",") != "10.9.0.0/24" || strings.Join(z.meta["ALSO-NOTIFY"], ",") != "10.9.0.2" {
		t.Errorf("primary zone after secondary.set: kind=%s meta=%v", z.kind, z.meta)
	}
	// rotation replaces the key in place
	secret2 := strings.Repeat("REVG", 10)
	if _, err := b.DNSSecondarySet(ctx, ops.DNSSecondarySetArgs{TSIGKeyName: "axfr-main", TSIGSecret: secret2, Algorithm: "hmac-sha256", AllowAxfrFrom: []string{"10.9.0.0/24"}, NotifyTo: nil}); err != nil || f.tsig["axfr-main."] != secret2 || len(f.tsig) != 1 {
		t.Errorf("rotate: %v %v", err, f.tsig)
	}
	if got := z.meta["ALSO-NOTIFY"]; len(got) != 0 {
		t.Errorf("notify not cleared: %v", got)
	}
	// new primary zone with its own notify target
	p := zoneArgs("example.net")
	p.Notify = []string{"10.9.0.7"}
	if _, err := b.DNSZoneSet(ctx, p); err != nil {
		t.Fatal(err)
	}
	if got := f.zones["example.net."].meta["ALSO-NOTIFY"]; strings.Join(got, ",") != "10.9.0.7" {
		t.Errorf("zone notify %v", got)
	}
	// secondary zone: pulled from the masters with the key; no records accepted
	if _, err := b.DNSZoneSet(ctx, sec); err != nil {
		t.Fatal(err)
	}
	s := f.zones["example.org."]
	if s.kind != "Slave" || strings.Join(s.masters, ",") != "10.9.0.1" || strings.Join(s.meta["AXFR-MASTER-TSIG"], ",") != "axfr-main" {
		t.Errorf("secondary zone: %+v", s)
	}
	_, err = b.DNSRecordSet(ctx, ops.DNSRecordSetArgs{Zone: "example.org", RRsets: []ops.DNSRRset{{Name: "www.example.org", Type: "A", TTL: 300, Records: []string{"192.0.2.1"}}}})
	if !isCode(err, ops.CodeDNSRecordInvalid) {
		t.Errorf("records on a secondary: %v", err)
	}
	st, err := b.DNSZoneStatus(ctx, ops.DNSZoneStatusArgs{Zone: "example.org"})
	if err != nil || st.Zones[0].Kind != "secondary" {
		t.Errorf("status %+v %v", st, err)
	}
	// first observation sets no transfer time; a changed serial does
	s.serial++
	st, _ = b.DNSZoneStatus(ctx, ops.DNSZoneStatusArgs{Zone: "example.org"})
	if st.Zones[0].LastTransferAt == nil {
		t.Error("lastTransferAt not set after the serial changed")
	}
}

func TestDNSNeverLeaksTheKey(t *testing.T) {
	_, b, f, ctx := ensureDNS(t)
	f.key = "somebody-else" // PowerDNS now refuses nexusd
	_, err := b.DNSZoneSet(ctx, zoneArgs("example.com"))
	if err == nil {
		t.Fatal("want an error")
	}
	key, _ := b.dnsAPIKey()
	if strings.Contains(err.Error(), key) || strings.Contains(err.Error(), f.key) {
		t.Errorf("error leaks a key: %v", err)
	}
}

func TestPdnsClientDoesNotFollowRedirectsOrLeakBodies(t *testing.T) {
	var hits int
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits++
		http.Redirect(w, r, "http://127.0.0.1:1/x", http.StatusFound)
	}))
	defer srv.Close()
	c := newPdnsClient(srv.URL, "k")
	err := c.do(context.Background(), http.MethodPut, "/x", map[string]string{"key": "SECRETSECRET"}, nil)
	if err == nil || strings.Contains(err.Error(), "SECRETSECRET") || hits != 1 {
		t.Errorf("err=%v hits=%d", err, hits)
	}
	dead := newPdnsClient("http://127.0.0.1:1", "k")
	if err := dead.do(context.Background(), http.MethodGet, "", nil, nil); err == nil || strings.Contains(err.Error(), "127.0.0.1") {
		t.Errorf("unreachable: %v", err)
	}
}
