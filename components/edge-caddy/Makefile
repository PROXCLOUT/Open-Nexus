# The edge Caddy (Caddy + Coraza/CRS 4 + Cloudflare DNS). Building is heavy: only on a build machine or in CI.
.PHONY: check build sign verify refresh-pins

# static checks, no compile (cheap; also run by the nexusd tests)
check:
	./build.sh check

build:
	./build.sh build out

sign:
	./build.sh sign out

verify:
	./build.sh verify out

# After changing versions in go.mod: tidy, then paste the three hashes into pins.json (build.sh check names the mismatch).
refresh-pins:
	GOFLAGS=-mod=mod GOTOOLCHAIN=local go mod tidy
	sha256sum go.mod go.sum main.go
