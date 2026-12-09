package main

import (
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/node"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pubkey"
)

// nodeCmd is `nexusd node rekey|panel-address` (ADR-0029, MN-31): the two console-only steps of a worker. Neither has a remote way: a key change
// and a new address of the main server are decided by root on this host. scripts/opennexus.sh wraps them (`opennexus node …`) and restarts
// nexusd / reloads the firewall afterwards.
func nodeCmd(args []string) error { return runNodeCmd(args, os.Stdout, time.Now()) }

func runNodeCmd(args []string, out io.Writer, now time.Time) error {
	if len(args) == 0 {
		return errors.New("usage: nexusd node rekey|panel-address [--state-dir DIR] [--set IP[,IP]]")
	}
	fs := flag.NewFlagSet("node "+args[0], flag.ContinueOnError)
	stateDir := fs.String("state-dir", env("NEXUSD_STATE_DIR", "/var/lib/nexusd"), "state directory")
	set := fs.String("set", "", "panel-address: new address(es) of the main server, comma separated")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	switch args[0] {
	case "rekey":
		r, err := node.Rekey(*stateDir, now)
		if err != nil {
			return err
		}
		fp, _ := hexFP(r.Fingerprint)
		prev, _ := hexFP(r.PreviousFingerprint)
		fmt.Fprintf(out, "node:                 %s\nprevious fingerprint: %s\nnew fingerprint:      %s\n", r.NodeID, prev, fp)
		fmt.Fprintln(out, "The server is now unknown to the main server. Restart nexusd, then admit it again in the panel (second signature) and compare the new fingerprint.")
		return nil
	case "panel-address":
		if *set == "" {
			j, err := node.LoadJoined(*stateDir)
			if err != nil {
				return err
			}
			if j == nil {
				return errors.New("this server has not joined a main server")
			}
			fmt.Fprintln(out, strings.Join(j.PanelAddresses, "\n"))
			return nil
		}
		j, err := node.SetPanelAddresses(*stateDir, strings.Split(*set, ","))
		if err != nil {
			return err
		}
		fmt.Fprintln(out, strings.Join(j.PanelAddresses, "\n"))
		return nil
	}
	return fmt.Errorf("unknown node command %q", args[0])
}

func hexFP(h string) (string, error) {
	var fp [32]byte
	if len(h) != 64 {
		return h, errors.New("not a fingerprint")
	}
	for i := 0; i < 32; i++ {
		var b byte
		if _, err := fmt.Sscanf(h[2*i:2*i+2], "%02x", &b); err != nil {
			return h, err
		}
		fp[i] = b
	}
	return pubkey.Display(fp), nil
}
