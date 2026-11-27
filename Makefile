COMPOSE := docker compose -f compose.dev.yml
TUNNEL := $(COMPOSE) -f compose.tunnel.yml
FILTER ?=
PEST_FILTER := $(if $(FILTER),--filter=$(FILTER),)
PEST_CLASS := $(if $(CLASS),--class="$(CLASS)",)

.PHONY: up down test test-infra mutate patches record tunnel check-pf-image

up:
	$(COMPOSE) up -d --build --wait app

down:
	$(COMPOSE) down

test:
	$(COMPOSE) run --rm --build --entrypoint vendor/bin/pest app $(PEST_FILTER)

test-infra:
	$(COMPOSE) run -d --build --name pixelforge-infra --entrypoint supervisord app -n -c /etc/supervisord.conf
	sleep 5
	docker exec pixelforge-infra vendor/bin/pest --group=infra $(PEST_FILTER); status=$$?; docker rm -f pixelforge-infra >/dev/null; exit $$status

mutate:
	$(COMPOSE) run --rm --build --entrypoint vendor/bin/pest app --mutate --covered-only --parallel $(PEST_CLASS)

patches:
	scripts/agent/export-patches.sh

tunnel:
	$(TUNNEL) up -d tunnel

record:
	$(TUNNEL) exec -T app php scripts/record.php

check-pf-image:
	$(COMPOSE) exec -T app php scripts/check-pf-image.php
