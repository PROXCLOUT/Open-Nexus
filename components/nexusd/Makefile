BIN := bin/nexusd
export CGO_ENABLED := 0
# Version stamping (nexusd version / nexus-relay version): git describe, else "dev". The Go build cache (GOCACHE) makes rebuilds incremental.
VERSION ?= $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)
LDFLAGS := -X main.version=$(VERSION)

# Fuzz time per target (N4: one fuzz target per op argument decoder).
FUZZTIME ?= 2s
FUZZ_TARGETS = $(shell grep -ho 'func FuzzArgs_[A-Za-z0-9_]*' internal/ops/fuzz_ops_test.go | sed 's/func //')

.PHONY: check-go build test fuzz fuzz-gen run-dev run-dev-node2 run-dev-relay

# go.mod says `go 1.27` (ML-DSA, ADR-0029): an older toolchain must not build nexusd. GOTOOLCHAIN=local forbids a silent download.
check-go:
	@v=$$(GOTOOLCHAIN=local go env GOVERSION 2>/dev/null | sed 's/^go//'); \
	maj=$${v%%.*}; rest=$${v#*.}; min=$${rest%%.*}; \
	if [ -z "$$v" ] || [ "$$maj" -lt 1 ] || { [ "$$maj" -eq 1 ] && [ "$${min:-0}" -lt 27 ]; }; then echo "nexusd needs Go 1.27 or newer (found: $${v:-none})"; exit 1; fi

build: check-go
	go build -trimpath -ldflags "$(LDFLAGS)" -o $(BIN) ./cmd/nexusd
	go build -trimpath -ldflags "$(LDFLAGS)" -o bin/nexus-relay ./cmd/nexus-relay

# vet and all tests, including the seed corpora of the fuzz targets, the
# "no shell" source scan and the hash-chain tests. Fuzzing itself: make fuzz.
test: check-go
	go vet ./...
	go test ./...
	@if command -v node >/dev/null; then node --test internal/approvepage/ >/dev/null && echo "ok approvepage (node)"; else echo "skip approvepage JS test: node missing"; fi

# Fuzz every op argument decoder for FUZZTIME (default 2s) each.
fuzz:
	@for t in $(FUZZ_TARGETS); do \
		echo "fuzz $$t"; \
		go test ./internal/ops -run='^$$' -fuzz="^$$t$$" -fuzztime=$(FUZZTIME) >/dev/null || { go test ./internal/ops -run="$$t" ; exit 1; }; \
	done

# Regenerates internal/ops/fuzz_ops_test.go and testdata/fuzz from the seed table.
fuzz-gen:
	NEXUSD_WRITE_SEEDS=1 go test ./internal/ops -run TestWriteSeedCorpus
	gofmt -w internal/ops/fuzz_ops_test.go

# Runs the fake backend on 127.0.0.1:7701; the client key for signing lands in ./.dev/.
run-dev: build
	@test -f .dev/nexusd-client.key || $(BIN) keygen --out .dev
	$(BIN) --backend fake --state-dir .dev/state --trusted-keys .dev/nexusd-client.pub --approvers .dev/approvers.json --relay-dir .dev/relay

# Second fake node on 127.0.0.1:7702 (own state in ./.dev/node2) to simulate a
# second server; trusts the same dev client key as run-dev.
run-dev-node2: build
	@test -f .dev/nexusd-client.key || $(BIN) keygen --out .dev
	$(BIN) --backend fake --listen 127.0.0.1:7702 --state-dir .dev/node2 --trusted-keys .dev/nexusd-client.pub --approvers .dev/approvers.json

# Stream relay for the web terminal and binary file up-/download on 127.0.0.1:7720 (the Vite dev server proxies /ws and /stream to it).
# The control plane needs RELAY_URL=http://127.0.0.1:7720 and the same dev client key (NEXUSD_KEY) as nexusd.
run-dev-relay: build
	@test -f .dev/nexusd-client.key || $(BIN) keygen --out .dev
	bin/nexus-relay --trusted-keys .dev/nexusd-client.pub --admitted-dir .dev/relay --tls-key .dev/relay-tls.key --dev-plain-loopback
