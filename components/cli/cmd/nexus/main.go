// Command nexus is the OpenNexus command line client. It talks only to the
// public REST API (contracts/openapi.yaml).
package main

import (
	"context"
	"os"
	"os/signal"

	"github.com/opennexus/opennexus-os/components/cli/internal/cli"
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt)
	defer stop()
	app := cli.NewApp(ctx)
	os.Exit(app.Run(os.Args[1:]))
}
