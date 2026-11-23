BIN := bin/nexusd
export CGO_ENABLED := 0

.PHONY: build test run-dev run-dev-node2

build:
	go build -trimpath -o $(BIN) ./cmd/nexusd

test:
	go vet ./...
	go test ./...

# Runs the fake backend on 127.0.0.1:7701; the client key for signing lands in ./.dev/.
run-dev: build
	@test -f .dev/nexusd-client.key || $(BIN) keygen --out .dev
	$(BIN) --backend fake --state-dir .dev/state --trusted-keys .dev/nexusd-client.pub

# Second fake node on 127.0.0.1:7702 (own state in ./.dev/node2) to simulate a
# second server; trusts the same dev client key as run-dev.
run-dev-node2: build
	@test -f .dev/nexusd-client.key || $(BIN) keygen --out .dev
	$(BIN) --backend fake --listen 127.0.0.1:7702 --state-dir .dev/node2 --trusted-keys .dev/nexusd-client.pub
