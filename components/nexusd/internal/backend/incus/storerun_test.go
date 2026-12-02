package incus

import (
	"context"
	"fmt"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// cellSim imitates what the runner does in the cell, on top of the mock: it keeps the "files" of the run directory
// in the mock's file map (as the project user would write them) and answers tail / test like the real tools.
type cellSim struct {
	m        *mockIncus
	launches int
	pid      string
	alive    bool
	dir      string
}

func newCellSim(m *mockIncus) *cellSim {
	s := &cellSim{m: m, pid: "4242"}
	m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/setsid":
			s.launches++
			s.dir = argv[6]
			s.alive = true
			m.files[cellA+"\x00"+s.dir+"/pid"] = []byte(s.pid + "\n")
		case "/usr/bin/tail": // tail -c N -- path
			b, ok := m.files[cellA+"\x00"+argv[4]]
			if !ok {
				return 1, ""
			}
			n, _ := strconv.Atoi(argv[2])
			if len(b) > n {
				b = b[len(b)-n:]
			}
			return 0, string(b)
		case "/usr/bin/test":
			if argv[1] == "-d" && argv[2] == "/proc/"+s.pid && s.alive {
				return 0, ""
			}
			return 1, ""
		case "/usr/bin/pkill":
			if argv[1] == "-TERM" || argv[1] == "-KILL" {
				s.alive = false
			}
		}
		return 0, ""
	}
	return s
}

func (s *cellSim) write(name, content string) {
	s.m.mu.Lock()
	defer s.m.mu.Unlock()
	s.m.files[cellA+"\x00"+s.dir+"/"+name] = []byte(content)
}

// finish ends the simulated script the way the runner does.
func (s *cellSim) finish(code int, stdout string) {
	s.write("stdout", stdout)
	s.write("exit", fmt.Sprintf("%d %d\n", code, time.Now().UnixMilli()))
	s.alive = false
}

func startArgs(runID, script string) ops.StoreScriptStartArgs {
	return ops.StoreScriptStartArgs{StoreScriptRunArgs: storeArgs("install", script), RunID: runID}
}

func statusArgs(runID string) ops.StoreScriptStatusArgs {
	return ops.StoreScriptStatusArgs{Cell: cellA, RunID: runID, Env: map[string]string{"TOKEN": "hunter2-secret"}, SecretKeys: []string{"TOKEN"}}
}

func TestStoreScriptStartLifecycle(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	sim := newCellSim(m)
	ctx := context.Background()
	a := startArgs("job-run-0001", "composer install\n")

	res, err := b.StoreScriptStart(ctx, a)
	if err != nil || res.State != "running" || res.Attached || sim.launches != 1 {
		t.Fatalf("start: %+v %v launches=%d", res, err, sim.launches)
	}
	// fixed argv: detached, interpreter and path from validated parts, project user, the env of the caller
	var launch []string
	var opts map[string]any
	for i, e := range m.execs {
		if e[1] == "/usr/bin/setsid" {
			launch, opts = e[1:], m.execOpts[i]
		}
	}
	dir := ops.StoreRunDir("job-run-0001")
	path := "/opt/opennexus/store/local.demo/1.0.0/install.sh"
	if len(launch) != 10 || launch[1] != "-f" || launch[2] != "/bin/sh" || launch[3] != "-c" || launch[4] != storeRunner || launch[5] != "sh" ||
		launch[6] != dir || launch[7] != "90" || launch[8] != "/bin/sh" || launch[9] != path {
		t.Fatalf("argv: %v", launch)
	}
	if int(opts["user"].(float64)) != projectUID || projectUID == 0 || opts["environment"].(map[string]any)["TOKEN"] != "hunter2-secret" {
		t.Fatalf("must run as the project user with the env: %v", opts)
	}
	if string(m.files[cellA+"\x00"+path]) != "composer install\n" || m.fileHdr[cellA+"\x00"+path].Get("X-Incus-uid") != "0" {
		t.Fatal("script must be written root-owned")
	}
	if !strings.Contains(storeRunner, `/usr/bin/timeout -k 10 "$t"`) {
		t.Fatal("the runner keeps the enforced timeout")
	}

	// running: the tail so far is progress; secrets are redacted already
	sim.write("stdout", "installing with hunter2-secret\n")
	st, err := b.StoreScriptStatus(ctx, statusArgs("job-run-0001"))
	if err != nil || st.State != "running" || strings.Contains(st.Stdout, "hunter2-secret") || !strings.Contains(st.Stdout, "***") || st.Error != "" {
		t.Fatalf("running: %+v %v", st, err)
	}

	sim.finish(3, "boom hunter2-secret\n")
	st, err = b.StoreScriptStatus(ctx, statusArgs("job-run-0001"))
	if err != nil || st.State != "finished" || st.ExitCode != 3 || st.TimedOut || st.Error != "" || strings.Contains(st.Stdout, "hunter2-secret") {
		t.Fatalf("finished: %+v %v", st, err)
	}
	sim.finish(124, "")
	if st, _ = b.StoreScriptStatus(ctx, statusArgs("job-run-0001")); !st.TimedOut || st.ExitCode != 124 {
		t.Fatalf("timeout: %+v", st)
	}
}

func TestStoreScriptStartAttachesAndSurvivesRestart(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	sim := newCellSim(m)
	ctx := context.Background()
	a := startArgs("job-run-0002", "npm run build\n")
	if _, err := b.StoreScriptStart(ctx, a); err != nil {
		t.Fatal(err)
	}
	// the control plane retries the step: the same run id attaches, the script does not start again
	res, err := b.StoreScriptStart(ctx, a)
	if err != nil || !res.Attached || res.State != "running" || sim.launches != 1 {
		t.Fatalf("retry: %+v %v launches=%d", res, err, sim.launches)
	}
	// a restart of nexusd loses all memory: the state is in the cell
	b2 := New(m.sock, m.caddySock)
	b2.NodeDir = b.NodeDir
	res, err = b2.StoreScriptStart(ctx, a)
	if err != nil || !res.Attached || sim.launches != 1 {
		t.Fatalf("after restart: %+v %v launches=%d", res, err, sim.launches)
	}
	sim.finish(0, "done\n")
	st, err := b2.StoreScriptStatus(ctx, statusArgs("job-run-0002"))
	if err != nil || st.State != "finished" || st.ExitCode != 0 || st.Stdout != "done\n" {
		t.Fatalf("status after restart: %+v %v", st, err)
	}
	if res, _ = b2.StoreScriptStart(ctx, a); !res.Attached || res.State != "finished" || sim.launches != 1 {
		t.Fatalf("attach to a finished run: %+v", res)
	}
	// the same run id with another script is refused, never run
	other := startArgs("job-run-0002", "rm -rf node_modules\n")
	if _, err := b.StoreScriptStart(ctx, other); err == nil || err.(*ops.Error).Code != ops.CodeStoreRunConflict || sim.launches != 1 {
		t.Fatalf("conflict: %v", err)
	}
	// unknown run
	if _, err := b.StoreScriptStatus(ctx, statusArgs("job-run-9999")); err == nil || err.(*ops.Error).Code != ops.CodeStoreRunNotFound {
		t.Fatalf("unknown run: %v", err)
	}
}

func TestStoreScriptRunLost(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	sim := newCellSim(m)
	ctx := context.Background()
	if _, err := b.StoreScriptStart(ctx, startArgs("job-run-0003", "sleep 1000\n")); err != nil {
		t.Fatal(err)
	}
	sim.alive = false // process gone without an exit file (cell restarted, OOM kill)
	st, err := b.StoreScriptStatus(ctx, statusArgs("job-run-0003"))
	if err != nil || st.State != "finished" || st.Error != ops.StoreRunLostError || st.ExitCode != -1 {
		t.Fatalf("lost: %+v %v", st, err)
	}
	// a run that never wrote its pid is "still starting" for a while, then lost
	if _, err := b.StoreScriptStart(ctx, startArgs("job-run-0004", "sleep 1000\n")); err != nil {
		t.Fatal(err)
	}
	delete(m.files, cellA+"\x00"+sim.dir+"/pid")
	if st, _ = b.StoreScriptStatus(ctx, statusArgs("job-run-0004")); st.State != "running" {
		t.Fatalf("starting: %+v", st)
	}
	sim.write("started", fmt.Sprintf("%d %s\n", time.Now().Add(-time.Minute).UnixMilli(), startArgs("x", "sleep 1000\n").ScriptSha256))
	if st, _ = b.StoreScriptStatus(ctx, statusArgs("job-run-0004")); st.State != "finished" || st.Error != ops.StoreRunLostError {
		t.Fatalf("stale: %+v", st)
	}
	// a stopped cell has no process either
	if _, err := b.CellStop(ctx, ops.CellRef{Name: cellA}); err != nil {
		t.Fatal(err)
	}
	if st, err = b.StoreScriptStatus(ctx, statusArgs("job-run-0003")); err != nil || st.Error != ops.StoreRunLostError {
		t.Fatalf("stopped cell: %+v %v", st, err)
	}
}

func TestStoreScriptCancel(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	sim := newCellSim(m)
	ctx := context.Background()
	if _, err := b.StoreScriptStart(ctx, startArgs("job-run-0005", "sleep 1000\n")); err != nil {
		t.Fatal(err)
	}
	r, err := b.StoreScriptCancel(ctx, ops.StoreScriptRunRef{Cell: cellA, RunID: "job-run-0005"})
	if err != nil || !r.Cancelled || sim.alive || !m.saw("/usr/bin/pkill -TERM -s 4242") {
		t.Fatalf("cancel: %+v %v", r, err)
	}
	st, _ := b.StoreScriptStatus(ctx, statusArgs("job-run-0005"))
	if st.State != "finished" || st.Error != ops.StoreRunCancelledError {
		t.Fatalf("status: %+v", st)
	}
	if r, _ = b.StoreScriptCancel(ctx, ops.StoreScriptRunRef{Cell: cellA, RunID: "job-run-0005"}); r.Cancelled {
		t.Fatal("a finished run is not cancelled again")
	}
}

// A failing launch must not leave a run behind: the retry has to start the script.
func TestStoreScriptStartLaunchFailureForgetsRun(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	sim := newCellSim(m)
	inner := m.exec
	fail := true
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/setsid" && fail {
			return 126, ""
		}
		return inner(argv)
	}
	ctx := context.Background()
	a := startArgs("job-run-0006", "true\n")
	if _, err := b.StoreScriptStart(ctx, a); err == nil {
		t.Fatal("must fail")
	}
	delete(m.files, cellA+"\x00"+ops.StoreRunDir("job-run-0006")+"/started") // the mock does not run rm
	fail = false
	if res, err := b.StoreScriptStart(ctx, a); err != nil || res.Attached || sim.launches != 1 {
		t.Fatalf("retry: %+v %v", res, err)
	}
}
