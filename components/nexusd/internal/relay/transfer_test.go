package relay_test

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/tlspolicy"
)

// importSink is the target worker of a move: mTLS like every worker, PUT /v1/imports/{ticket} records what arrives.
type importSink struct {
	addr     string
	got      []byte
	ticket   string
	status   int
	requests int
}

func newImportSink(t *testing.T, w *fakeWorker, relayPub []byte) *importSink {
	t.Helper()
	s := &importSink{status: 200}
	mux := http.NewServeMux()
	mux.HandleFunc("PUT /v1/imports/{ticket}", func(rw http.ResponseWriter, r *http.Request) {
		s.requests++
		s.ticket = r.PathValue("ticket")
		s.got, _ = io.ReadAll(r.Body)
		rw.WriteHeader(s.status)
		rw.Write([]byte(`{"ok":true,"result":{"sizeBytes":` + strconv.Itoa(len(s.got)) + `}}`))
	})
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: mux, TLSConfig: tlspolicy.ServerMutual(w.cert, tlspolicy.StaticPins(relayPub)), ReadHeaderTimeout: 5 * time.Second}
	go srv.ServeTLS(ln, "", "")
	t.Cleanup(func() { srv.Close() })
	s.addr = ln.Addr().String()
	return s
}

// transfer posts a signed POST /v1/transfers (unbound, like stream registrations).
func (n *nodeRig) transfer(body map[string]any) (int, string) {
	n.t.Helper()
	raw, _ := json.Marshal(body)
	ts, sig := n.sign(raw)
	req, _ := http.NewRequest("POST", n.rs.URL+"/v1/transfers", bytes.NewReader(raw))
	req.Header.Set("X-Nexus-Timestamp", ts)
	req.Header.Set("X-Nexus-Actor", actor)
	req.Header.Set("X-Nexus-Signature", sig)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		n.t.Fatal(err)
	}
	defer resp.Body.Close()
	out, _ := io.ReadAll(resp.Body)
	return resp.StatusCode, string(out)
}

// serveSocket serves the rig's nexusd (fake backend) on a unix socket: the local node of the main server.
func (n *nodeRig) serveSocket(t *testing.T) string {
	t.Helper()
	dir, err := os.MkdirTemp("", "rly")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	path := filepath.Join(dir, "nx.sock")
	ln, err := net.Listen("unix", path)
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: n.nx.Config.Handler, ReadHeaderTimeout: 5 * time.Second}
	go srv.Serve(ln)
	t.Cleanup(func() { srv.Close() })
	return path
}

// MN-30: the local node's export reaches an admitted worker through the relay, byte for byte; nothing else is accepted.
func TestTransferLocalToWorker(t *testing.T) {
	n := newNodeRig(t)
	sock := n.serveSocket(t)
	n.op("snapshot.create", `{"cell":"`+cell+`","label":"move","quiesce":false}`)
	var snaps struct{ Snapshots []struct{ ID string } }
	json.Unmarshal(n.op("snapshot.list", `{"cell":"`+cell+`"}`), &snaps)
	var exp struct {
		ExportID, TransferToken, SHA256 string
		SizeBytes                       int64
	}
	json.Unmarshal(n.op("cell.export", `{"name":"`+cell+`","snapshotId":"`+snaps.Snapshots[0].ID+`"}`), &exp)

	sink := newImportSink(t, n.w, n.relayKey)
	target := *n.w
	target.addr = sink.addr
	n.writeAdmitted(t, &target, nodeID)

	base := func() map[string]any {
		return map[string]any{"source": "unix:" + sock, "exportId": exp.ExportID, "transferToken": exp.TransferToken, "target": "node:" + nodeID,
			"ticket": "tkt_0123456789abcdefghij", "sha256": exp.SHA256, "sizeBytes": exp.SizeBytes}
	}
	// refused before any byte moves: unknown fields, a plain loopback end, a worker that is not admitted, both ends local, wrong size
	for name, mod := range map[string]func(map[string]any){
		"unknown field":    func(m map[string]any) { m["address"] = "10.0.0.1:7701" },
		"plain loopback":   func(m map[string]any) { m["target"] = "http://" + sink.addr },
		"not admitted":     func(m map[string]any) { m["target"] = "node:node_other" },
		"both local":       func(m map[string]any) { m["target"] = "unix:" + sock },
		"bad ticket":       func(m map[string]any) { m["ticket"] = "a/b" },
		"too large":        func(m map[string]any) { m["sizeBytes"] = int64(9 << 30) },
		"name as target":   func(m map[string]any) { m["target"] = "worker.example.com:7701" },
		"same end":         func(m map[string]any) { m["source"] = "node:" + nodeID },
		"size not matched": func(m map[string]any) { m["sizeBytes"] = exp.SizeBytes + 1 },
	} {
		b := base()
		mod(b)
		if st, body := n.transfer(b); st == 200 {
			t.Errorf("%s: accepted (%s)", name, body)
		}
	}
	if sink.requests != 0 {
		t.Fatalf("a refused transfer reached the target %d times", sink.requests)
	}
	// unsigned: refused
	raw, _ := json.Marshal(base())
	if resp, err := http.Post(n.rs.URL+"/v1/transfers", "application/json", bytes.NewReader(raw)); err != nil || resp.StatusCode != 401 {
		t.Fatalf("unsigned transfer: %v %v", resp, err)
	}

	// the export was not consumed by the refused attempts above except "size not matched" (it read the stream): export again
	json.Unmarshal(n.op("cell.export", `{"name":"`+cell+`","snapshotId":"`+snaps.Snapshots[0].ID+`"}`), &exp)
	st, body := n.transfer(base())
	if st != 200 {
		t.Fatalf("transfer: %d %s", st, body)
	}
	sum := sha256.Sum256(sink.got)
	if hex.EncodeToString(sum[:]) != exp.SHA256 || int64(len(sink.got)) != exp.SizeBytes || sink.ticket != "tkt_0123456789abcdefghij" {
		t.Fatalf("the target got %d bytes with another hash or ticket", len(sink.got))
	}
	// the transfer token is single-use at the source: the same call again fails at the source, the target sees nothing new
	before := sink.requests
	if st, _ := n.transfer(base()); st == 200 || sink.requests != before {
		t.Fatalf("a used export was transferred again: %d", st)
	}
}

// MN-30: a stream that does not match the announced hash is never reported as a success, even if the target says OK.
func TestTransferHashMismatchIsRefused(t *testing.T) {
	n := newNodeRig(t)
	sock := n.serveSocket(t)
	n.op("snapshot.create", `{"cell":"`+cell+`","label":"move","quiesce":false}`)
	var snaps struct{ Snapshots []struct{ ID string } }
	json.Unmarshal(n.op("snapshot.list", `{"cell":"`+cell+`"}`), &snaps)
	var exp struct {
		ExportID, TransferToken, SHA256 string
		SizeBytes                       int64
	}
	json.Unmarshal(n.op("cell.export", `{"name":"`+cell+`","snapshotId":"`+snaps.Snapshots[0].ID+`"}`), &exp)
	sink := newImportSink(t, n.w, n.relayKey) // a careless target that accepts anything
	target := *n.w
	target.addr = sink.addr
	n.writeAdmitted(t, &target, nodeID)
	wrong := sha256.Sum256([]byte("something else"))
	st, body := n.transfer(map[string]any{"source": "unix:" + sock, "exportId": exp.ExportID, "transferToken": exp.TransferToken, "target": "node:" + nodeID,
		"ticket": "tkt_0123456789abcdefghij", "sha256": hex.EncodeToString(wrong[:]), "sizeBytes": exp.SizeBytes})
	if st == 200 || !has(body, "transfer.integrity") {
		t.Fatalf("mismatching stream reported as %d %s", st, body)
	}
}
