# OS image. Only `check` is cheap and root-free; `build` needs root, mkosi and network (see README.md).
.PHONY: check test build stage publish

# static validation: INI parsing, pins, secrets scan, bash -n; no root, no network, no mkosi
check test:
	go vet ./...
	go test ./...

stage:
	./build.sh stage

build:
	./build.sh build

# CHANNEL=stable|candidate|edge
publish:
	./build.sh publish $(CHANNEL)
