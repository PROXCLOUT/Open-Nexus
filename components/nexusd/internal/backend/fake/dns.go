package fake

import (
	"context"
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"sort"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Simulated PowerDNS (dns.*): zones and RRsets in memory, serial +1 per change,
// stable fake DS records for DNSSEC zones. Validation is shared with the real
// backend (ops.DNS*Args.Validate); the same error codes answer.

type dnsZone struct {
	kind   string
	serial int64
	dnssec bool
	rrsets map[string]ops.DNSRRset // "name/type" -> RRset (canonical content)
}

type dnsState struct {
	zones     map[string]*dnsZone
	tsigKey   string
	tsigSet   bool
	allowAxfr []string
	notifyTo  []string
}

func dnsDS(zone string) []ops.DNSDSRecord {
	sum := sha256.Sum256([]byte("ds:" + zone))
	return []ops.DNSDSRecord{{KeyTag: int(binary.BigEndian.Uint16(sum[:2])), Algorithm: 13, DigestType: 2, Digest: hex.EncodeToString(sum[:])}}
}

func dnsSecState(zone string, on bool) ops.DNSSECState {
	if !on {
		return ops.DNSSECState{Status: "off", DSRecords: []ops.DNSDSRecord{}}
	}
	return ops.DNSSECState{Status: "active", DSRecords: dnsDS(zone)}
}

// DNSZoneSet creates the zone or updates it (idempotent: an unchanged call keeps the serial).
func (b *Backend) DNSZoneSet(_ context.Context, a ops.DNSZoneSetArgs) (ops.DNSZoneSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if a.Kind == "secondary" && (!b.dns.tsigSet || b.dns.tsigKey != a.TSIGKey) {
		return ops.DNSZoneSetResult{}, ops.Errorf(ops.CodeArgsInvalid, "tsigKey '%s' is unknown: run dns.secondary.set first", a.TSIGKey)
	}
	if b.dns.zones == nil {
		b.dns.zones = map[string]*dnsZone{}
	}
	z := b.dns.zones[a.Zone]
	if z == nil {
		z = &dnsZone{kind: a.Kind, serial: 1, rrsets: map[string]ops.DNSRRset{}}
		b.dns.zones[a.Zone] = z
		if a.Kind == "primary" {
			ns := ops.DNSRRset{Name: a.Zone, Type: "NS", TTL: a.DefaultTTL}
			for _, n := range a.Nameservers {
				ns.Records = append(ns.Records, n+".")
			}
			sort.Strings(ns.Records)
			z.rrsets[a.Zone+"/NS"] = ns
		}
	} else if z.kind != a.Kind {
		z.kind = a.Kind
		z.serial++
	}
	if a.Kind == "primary" {
		if want := a.DNSSEC; z.dnssec != want {
			z.dnssec = want
			z.serial++
		}
		ns := ops.DNSRRset{Name: a.Zone, Type: "NS", TTL: a.DefaultTTL}
		for _, n := range a.Nameservers {
			ns.Records = append(ns.Records, n+".")
		}
		sort.Strings(ns.Records)
		if cur := z.rrsets[a.Zone+"/NS"]; !sameRRset(cur, ns) {
			z.rrsets[a.Zone+"/NS"] = ns
			z.serial++
		}
	}
	return ops.DNSZoneSetResult{Zone: a.Zone, Serial: z.serial, DNSSEC: dnsSecState(a.Zone, z.dnssec)}, nil
}

func sameRRset(a, b ops.DNSRRset) bool {
	if a.TTL != b.TTL || len(a.Records) != len(b.Records) {
		return false
	}
	for i := range a.Records {
		if a.Records[i] != b.Records[i] {
			return false
		}
	}
	return true
}

// DNSZoneDelete removes the zone with all its records.
func (b *Backend) DNSZoneDelete(_ context.Context, a ops.DNSZoneRef) (ops.Empty, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.dns.zones[a.Zone] == nil {
		return ops.Empty{}, ops.Errorf(ops.CodeDNSZoneNotFound, "zone '%s' not found", a.Zone)
	}
	delete(b.dns.zones, a.Zone)
	return ops.Empty{}, nil
}

// DNSZoneStatus lists one zone or all of them, sorted.
func (b *Backend) DNSZoneStatus(_ context.Context, a ops.DNSZoneStatusArgs) (ops.DNSZoneStatusResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	res := ops.DNSZoneStatusResult{Zones: []ops.DNSZoneState{}}
	if a.Zone != "" && b.dns.zones[a.Zone] == nil {
		return res, ops.Errorf(ops.CodeDNSZoneNotFound, "zone '%s' not found", a.Zone)
	}
	for name, z := range b.dns.zones {
		if a.Zone != "" && a.Zone != name {
			continue
		}
		st := ops.DNSZoneState{Zone: name, Kind: z.kind, Serial: z.serial, DNSSEC: dnsSecState(name, z.dnssec).Status}
		res.Zones = append(res.Zones, st)
	}
	sort.Slice(res.Zones, func(i, j int) bool { return res.Zones[i].Zone < res.Zones[j].Zone })
	return res, nil
}

func (b *Backend) dnsPrimary(zone string, i int) (*dnsZone, error) {
	z := b.dns.zones[zone]
	if z == nil {
		return nil, ops.Errorf(ops.CodeDNSZoneNotFound, "zone '%s' not found", zone)
	}
	if z.kind != "primary" {
		e := ops.Errorf(ops.CodeDNSRecordInvalid, "records of a secondary zone come from the primary")
		e.Params = map[string]any{"rrset": i}
		return nil, e
	}
	return z, nil
}

// DNSRecordSet replaces whole RRsets.
func (b *Backend) DNSRecordSet(_ context.Context, a ops.DNSRecordSetArgs) (ops.DNSRecordResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	z, err := b.dnsPrimary(a.Zone, 0)
	if err != nil {
		return ops.DNSRecordResult{}, err
	}
	changed := false
	for _, r := range a.RRsets {
		n := ops.DNSRRset{Name: r.Name, Type: r.Type, TTL: r.TTL}
		for _, c := range r.Records {
			canon, _ := ops.DNSRecordContent(r.Type, c)
			n.Records = append(n.Records, canon)
		}
		sort.Strings(n.Records)
		if cur, ok := z.rrsets[r.Name+"/"+r.Type]; !ok || !sameRRset(cur, n) {
			z.rrsets[r.Name+"/"+r.Type] = n
			changed = true
		}
	}
	if changed {
		z.serial++
	}
	return ops.DNSRecordResult{Zone: a.Zone, Serial: z.serial}, nil
}

// DNSRecordDelete removes RRsets; absent ones are fine.
func (b *Backend) DNSRecordDelete(_ context.Context, a ops.DNSRecordDeleteArgs) (ops.DNSRecordResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	z, err := b.dnsPrimary(a.Zone, 0)
	if err != nil {
		return ops.DNSRecordResult{}, err
	}
	changed := false
	for _, r := range a.RRsets {
		if _, ok := z.rrsets[r.Name+"/"+r.Type]; ok {
			delete(z.rrsets, r.Name+"/"+r.Type)
			changed = true
		}
	}
	if changed {
		z.serial++
	}
	return ops.DNSRecordResult{Zone: a.Zone, Serial: z.serial}, nil
}

// DNSSecondarySet stores the node-wide transfer settings (the secret is not kept).
func (b *Backend) DNSSecondarySet(_ context.Context, a ops.DNSSecondarySetArgs) (ops.DNSSecondarySetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.dns.tsigKey, b.dns.tsigSet = a.TSIGKeyName, true
	b.dns.allowAxfr = append([]string(nil), a.AllowAxfrFrom...)
	b.dns.notifyTo = append([]string(nil), a.NotifyTo...)
	return ops.DNSSecondarySetResult{TSIGKeyName: a.TSIGKeyName, AppliedAt: b.now().UTC().Format(time.RFC3339)}, nil
}
