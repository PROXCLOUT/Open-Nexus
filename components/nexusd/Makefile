BIN := bin/nexusd
export CGO_ENABLED := 0

.PHONY: build test run-dev

build:
	go build -trimpath -o $(BIN) ./cmd/nexusd

test:
	go vet ./...
	go test ./...

# Runs the fake backend on 127.0.0.1:7701; the client key for signing lands in ./.dev/.
run-dev: build
	@test -f .dev/nexusd-client.key || $(BIN) keygen --out .dev
	$(BIN) --backend fake --state-dir .dev/state --trusted-keys .dev/nexusd-client.pub
