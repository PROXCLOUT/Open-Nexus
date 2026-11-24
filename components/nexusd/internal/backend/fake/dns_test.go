package fake

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func dnsCode(err error) string {
	if oe, ok := err.(*ops.Error); ok {
		return oe.Code
	}
	return ""
}

func TestFakeDNSLifecycle(t *testing.T) {
	b, err := New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	za := ops.DNSZoneSetArgs{Zone: "example.com", Kind: "primary", Nameservers: []string{"ns1.example.net"}, SOAContact: "hostmaster.example.com", DefaultTTL: 3600, DNSSEC: true}
	r1, err := b.DNSZoneSet(ctx, za)
	if err != nil || r1.DNSSEC.Status != "active" || len(r1.DNSSEC.DSRecords) != 1 || r1.DNSSEC.DSRecords[0].DigestType != 2 {
		t.Fatalf("%+v %v", r1, err)
	}
	r2, _ := b.DNSZoneSet(ctx, za)
	if r2.Serial != r1.Serial {
		t.Error("unchanged zone.set moved the serial")
	}
	set := ops.DNSRecordSetArgs{Zone: "example.com", RRsets: []ops.DNSRRset{{Name: "www.example.com", Type: "A", TTL: 300, Records: []string{"192.0.2.1"}}}}
	s1, err := b.DNSRecordSet(ctx, set)
	if err != nil || s1.Serial <= r1.Serial {
		t.Fatal(s1, err)
	}
	if s2, _ := b.DNSRecordSet(ctx, set); s2.Serial != s1.Serial {
		t.Error("identical record.set moved the serial")
	}
	d1, err := b.DNSRecordDelete(ctx, ops.DNSRecordDeleteArgs{Zone: "example.com", RRsets: []ops.DNSRRsetRef{{Name: "www.example.com", Type: "A"}}})
	if err != nil || d1.Serial <= s1.Serial {
		t.Fatal(d1, err)
	}
	st, err := b.DNSZoneStatus(ctx, ops.DNSZoneStatusArgs{})
	if err != nil || len(st.Zones) != 1 || st.Zones[0].DNSSEC != "active" {
		t.Fatal(st, err)
	}
	if _, err := b.DNSZoneStatus(ctx, ops.DNSZoneStatusArgs{Zone: "nope.example"}); dnsCode(err) != ops.CodeDNSZoneNotFound {
		t.Error(err)
	}
	if _, err := b.DNSRecordSet(ctx, ops.DNSRecordSetArgs{Zone: "nope.example", RRsets: set.RRsets}); dnsCode(err) != ops.CodeDNSZoneNotFound {
		t.Error(err)
	}
	// secondary: needs the key first, takes no records
	sec := ops.DNSZoneSetArgs{Zone: "example.org", Kind: "secondary", Nameservers: []string{"ns1.example.net"}, SOAContact: "hostmaster.example.org", DefaultTTL: 300, Masters: []string{"10.9.0.1"}, TSIGKey: "axfr"}
	if _, err := b.DNSZoneSet(ctx, sec); dnsCode(err) != ops.CodeArgsInvalid {
		t.Errorf("secondary without key: %v", err)
	}
	if _, err := b.DNSSecondarySet(ctx, ops.DNSSecondarySetArgs{TSIGKeyName: "axfr", TSIGSecret: strings.Repeat("QUJD", 10), Algorithm: "hmac-sha256", AllowAxfrFrom: []string{"10.9.0.0/24"}}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DNSZoneSet(ctx, sec); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DNSRecordSet(ctx, ops.DNSRecordSetArgs{Zone: "example.org", RRsets: []ops.DNSRRset{{Name: "www.example.org", Type: "A", TTL: 300, Records: []string{"192.0.2.1"}}}}); dnsCode(err) != ops.CodeDNSRecordInvalid {
		t.Errorf("records on a secondary: %v", err)
	}
	if _, err := b.DNSZoneDelete(ctx, ops.DNSZoneRef{Zone: "example.com"}); err != nil {
		t.Fatal(err)
	}
	if _, err := b.DNSZoneDelete(ctx, ops.DNSZoneRef{Zone: "example.com"}); dnsCode(err) != ops.CodeDNSZoneNotFound {
		t.Error(err)
	}
}
