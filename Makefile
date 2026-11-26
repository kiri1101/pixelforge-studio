COMPOSE := docker compose -f compose.dev.yml
FILTER ?=
PEST_FILTER := $(if $(FILTER),--filter=$(FILTER),)
PEST_CLASS := $(if $(CLASS),--class="$(CLASS)",)

.PHONY: up down test test-infra mutate patches record measure-image

up:
	$(COMPOSE) up -d --build --wait app

down:
	$(COMPOSE) down

test:
	$(COMPOSE) exec -T app vendor/bin/pest $(PEST_FILTER)

test-infra:
	$(COMPOSE) run -d --name pixelforge-infra --entrypoint supervisord app -n -c /etc/supervisord.conf
	sleep 5
	docker exec pixelforge-infra vendor/bin/pest --group=infra $(PEST_FILTER); status=$$?; docker rm -f pixelforge-infra >/dev/null; exit $$status

mutate:
	$(COMPOSE) exec -T app vendor/bin/pest --mutate --covered-only --parallel $(PEST_CLASS)

patches:
	scripts/agent/export-patches.sh

record:
	$(COMPOSE) exec -T app php scripts/record.php

measure-image:
	$(COMPOSE) exec -T app php scripts/measure-image.php
