export MSYS_NO_PATHCONV := 1
COMPOSE := docker compose -f compose.dev.yml
TUNNEL := $(COMPOSE) -f compose.tunnel.yml
FILTER ?=
PEST_FILTER := $(if $(FILTER),--filter=$(FILTER),)
PEST_CLASS := $(if $(CLASS),--class="$(CLASS)",)

.PHONY: up down test test-infra check-logs mutate patches record scrub tunnel check-pf-image

up:
	$(COMPOSE) up -d --build --wait app

down:
	$(COMPOSE) down

test:
	$(COMPOSE) run --rm --build --entrypoint vendor/bin/pest app --exclude-group=infra $(PEST_FILTER)

test-infra:
	$(COMPOSE) run -d --build --name pixelforge-infra --entrypoint supervisord app -n -c /etc/supervisord.conf
	sleep 5
	docker exec pixelforge-infra vendor/bin/pest --group=infra $(PEST_FILTER); status=$$?; docker rm -f pixelforge-infra >/dev/null; exit $$status

check-logs:
	$(COMPOSE) run -d --build --name pixelforge-logs --entrypoint supervisord app -n -c /etc/supervisord.conf
	sleep 5
	status=0; \
	docker exec pixelforge-logs curl -s -o /dev/null -H 'X-Request-Id: logcheck-1' http://127.0.0.1:8080/ || { echo "curl request failed"; status=1; }; \
	sleep 1; \
	lines=$$(docker logs pixelforge-logs 2>&1 | grep -F '"type":"http.request"' | grep -F '"request_id":"logcheck-1"'); \
	count=$$(printf '%s\n' "$$lines" | grep -c .); \
	if [ "$$count" -ne 1 ]; then echo "expected exactly 1 http.request line for logcheck-1, found $$count"; status=1; \
	else printf '%s\n' "$$lines" | docker exec -i pixelforge-logs php -r '$$d = json_decode(stream_get_contents(STDIN), true); exit(is_array($$d) && !array_is_list($$d) && $$d["type"] === "http.request" && $$d["request_id"] === "logcheck-1" ? 0 : 1);' || { echo "http.request line is not one JSON object"; status=1; }; fi; \
	docker rm -f pixelforge-logs >/dev/null; exit $$status

mutate:
	$(COMPOSE) run --rm --build --entrypoint vendor/bin/pest app --mutate --covered-only --parallel --exclude-group=infra $(PEST_CLASS)

patches:
	scripts/agent/export-patches.sh

tunnel:
	$(TUNNEL) up -d tunnel

record:
	@if [ -n "$$($(COMPOSE) ps -q app)" ]; then echo "the app service is running and would also answer to the alias app: run make down first"; exit 1; fi
	mkdir -p storage/recordings
	$(TUNNEL) up -d --no-deps tunnel
	$(TUNNEL) run --rm --build --use-aliases -e PIXELFORGE_FAKE=false -e PIXELFORGE_DEV_KEY -e PIXELFORGE_DEV_SECRET -e RECORD_TUNNEL_URL -e RECORD_USAGE_QUERY -v "$$(pwd)/storage/recordings:/var/www/html/storage/recordings" --entrypoint php app scripts/record.php; status=$$?; $(TUNNEL) rm -sf tunnel; exit $$status

scrub:
	mkdir -p tests/Fixtures/pixelforge
	$(COMPOSE) run --rm --build --no-deps -e PIXELFORGE_DEV_KEY -e PIXELFORGE_DEV_SECRET -e RECORD_TUNNEL_URL -v "$$(pwd)/storage/recordings:/var/www/html/storage/recordings" -v "$$(pwd)/tests/Fixtures:/var/www/html/tests/Fixtures" --entrypoint php app scripts/scrub.php storage/recordings/raw tests/Fixtures/pixelforge

check-pf-image:
	$(COMPOSE) run --rm --build -e PIXELFORGE_FAKE=false -e PIXELFORGE_DEV_KEY -v "$$(pwd)/docs:/var/www/html/docs" --entrypoint php app scripts/check-pf-image.php
