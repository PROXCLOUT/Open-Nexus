BIN := bin/nexus
export CGO_ENABLED := 0

.PHONY: build test fmt

build:
	go build -trimpath -o $(BIN) ./cmd/nexus

test:
	go vet ./...
	go test ./...

fmt:
	gofmt -l -w .
