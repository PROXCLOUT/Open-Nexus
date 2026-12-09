# OpenNexus OS - Einstieg fuer Entwickler:   make help
#
# Gedacht fuer eine Dev-VM mit 8-16 GB RAM: alles laeuft sequentiell und mit wenig Parallelitaet. Nie zwei schwere Laeufe
# gleichzeitig starten (PHPUnit teilt sich eine SQLite-Datei; Go-Build + Vite + PHPUnit zusammen bringen eine 8-GB-VM zum Absturz).
SHELL := /bin/bash
.NOTPARALLEL:
.DEFAULT_GOAL := help

ROOT      := $(CURDIR)
NEXUSD    := components/nexusd
CLI       := components/cli
UI        := components/ui
CP        := components/control-plane
PHPUNIT   := php -d memory_limit=512M vendor/bin/phpunit --no-coverage
# Go: Build-Cache (GOCACHE) nutzt der Compiler von selbst; -p begrenzt parallele Pakete, GOMAXPROCS die Rechenkerne
GO_P      ?= 2
VITEST_W  ?= 2
VERSION   ?= $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)

.PHONY: help dev build build-nexusd build-cli build-ui test-fast test-all test-go test-ui test-php test-scripts lint lint-go lint-ui lint-php lint-sh nexusd-install nexusd-sha clean-logs worker-reload

help: ## diese Hilfe
	@awk -F':.*## ' '/^[a-zA-Z_-]+:.*## / {printf "  make %-16s %s\n", $$1, $$2}' $(MAKEFILE_LIST)

dev: ## Dev-Stack starten (nexusd-Fake, Control Plane, Worker, Zeitgeber, UI): scripts/dev.sh
	bash scripts/dev.sh

build: build-nexusd build-cli build-ui ## nexusd + nexus-relay, CLI, UI bauen

build-nexusd: ## nexusd und nexus-relay (-trimpath, Version eingestempelt)
	$(MAKE) -C $(NEXUSD) build VERSION=$(VERSION)

build-cli: ## CLI `nexus`
	$(MAKE) -C $(CLI) build

build-ui: ## UI (vue-tsc + vite build; ohne Source-Maps)
	cd $(UI) && npm run build

test-fast: ## gezielt: nur geaenderte Dateien (go test, vitest related, phpunit --filter), speicherschonend
	bash scripts/test-fast.sh

test-all: test-scripts test-go test-ui test-php ## alles nacheinander (PHPUnit allein ca. 40 Minuten; nur auf einer ruhigen VM)

test-go: ## nexusd (vet + Tests) und CLI, wenige Pakete parallel (GO_P=2)
	cd $(NEXUSD) && go vet ./... && GOMAXPROCS=$(GO_P) go test -p $(GO_P) ./...
	@if command -v node >/dev/null; then node --test $(NEXUSD)/internal/approvepage/ >/dev/null && echo "ok approvepage (node)"; fi
	cd $(CLI) && go vet ./... && GOMAXPROCS=$(GO_P) go test -p $(GO_P) ./...

test-ui: ## Vitest (alle) mit VITEST_W=2 Workern + Typpruefung
	cd $(UI) && npx vitest run --maxWorkers=$(VITEST_W) && npx vue-tsc --noEmit

test-php: ## PHPUnit komplett (eine Instanz, 512 MB; dauert ca. 40 Minuten)
	cd $(CP) && $(PHPUNIT)

test-scripts: ## Shell-Skripte: bash -n und Tests von `opennexus`
	@for f in scripts/*.sh scripts/dev-autostart/*.sh components/os-image/*.sh components/edge-caddy/build.sh; do bash -n $$f || exit 1; done; echo "ok bash -n"
	bash scripts/tests/opennexus-cli-test.sh
	bash scripts/tests/host-setup-dryrun-test.sh
	bash scripts/tests/install-record-test.sh
	bash scripts/tests/install-direct-dryrun-test.sh
	bash scripts/tests/install-join-dryrun-test.sh
	bash scripts/tests/release-hardening-test.sh
	bash scripts/tests/update-feeds-test.sh
	bash scripts/tests/pqsig-openssl-interop.sh

lint: lint-sh lint-go lint-ui lint-php ## alle Pruefungen ohne Tests

lint-sh:
	@for f in scripts/*.sh scripts/dev-autostart/*.sh scripts/tests/*.sh; do bash -n $$f || exit 1; done; echo "ok bash -n"
	@if command -v shellcheck >/dev/null; then shellcheck -S warning scripts/*.sh scripts/tests/*.sh; else echo "shellcheck fehlt: uebersprungen"; fi

lint-go:
	cd $(NEXUSD) && go vet ./... && test -z "$$(gofmt -l .)" || { echo "gofmt: Dateien nicht formatiert (gofmt -l -w)"; exit 1; }
	cd $(CLI) && go vet ./... && test -z "$$(gofmt -l .)"

lint-ui:
	cd $(UI) && npx vue-tsc --noEmit

lint-php:
	cd $(CP) && for f in $$(git ls-files -m -o --exclude-standard -- 'src/*.php' 'tests/*.php' 2>/dev/null | sed 's#^components/control-plane/##'); do php -l $$f >/dev/null || exit 1; done; php bin/console lint:container -q; php bin/console lint:yaml config -q; echo "ok php"

nexusd-sha: build-nexusd
	@sha256sum $(NEXUSD)/bin/nexusd

# Neues nexusd auf dem Host einspielen (nur der Betreiber hat sudo). NEXUSD_INSTALL=1 fuehrt den Befehl hier aus, sonst wird er nur gezeigt.
nexusd-install: ## nexusd bauen (als normaler Benutzer, OHNE sudo aufrufen) und einspielen; sudo wird nur fuer das Kopieren gefragt
	@if [ "$$(id -u)" = 0 ]; then echo "Bitte ohne sudo aufrufen: make nexusd-install NEXUSD_INSTALL=1 (root hat meist kein Go; sudo wird nur zum Einspielen gefragt)"; exit 1; fi
	@$(MAKE) --no-print-directory build-nexusd
	@sha="$$(sha256sum $(NEXUSD)/bin/nexusd | cut -d' ' -f1)"; \
	if command -v opennexus >/dev/null 2>&1; then cmd="sudo opennexus update nexusd --from $(ROOT)/$(NEXUSD)/bin/nexusd --sha256 $$sha"; \
	else cmd="sudo install -m 0755 $(ROOT)/$(NEXUSD)/bin/nexusd /usr/local/libexec/opennexus/nexusd && sudo systemctl restart nexusd && systemctl is-active nexusd"; fi; \
	echo "nexusd $(VERSION) gebaut (sha256 $$sha). Einspielen:"; echo "  $$cmd"; \
	if [ "$(NEXUSD_INSTALL)" = 1 ]; then echo "+ $$cmd"; sh -c "$$cmd"; fi

clean-logs: ## Dev-Logs auf die letzten Zeilen kuerzen (.dev/logs, control-plane/var/log)
	@for f in .dev/logs/*.log $(CP)/var/log/*.log; do [ -f "$$f" ] && tail -c 1048576 "$$f" >"$$f.cap" && cat "$$f.cap" >"$$f" && rm -f "$$f.cap"; done; echo "gekuerzt"

# Nach einer Aenderung der Control Plane den Messenger-Worker neu laden: NUR den php-Prozess beenden. Die Bash-Schleife aus scripts/dev.sh
# (bzw. opennexus-dev.service) startet ihn nach 1 s neu. Nie `pkill -f messenger`: das Muster steht auch in der Kommandozeile der Schleife.
worker-reload: ## Dev-Worker neu laden (beendet nur den php-Prozess; die Schleife startet ihn neu)
	@n=0; for p in $$(pgrep -x php 2>/dev/null); do if tr '\0' ' ' </proc/$$p/cmdline 2>/dev/null | grep -q 'messenger:consume'; then kill $$p && n=$$((n+1)); fi; done; echo "$$n php-Worker beendet; die Schleife startet ihn neu"
