export MSYS_NO_PATHCONV := 1
COMPOSE := docker compose -f compose.dev.yml
TUNNEL_FILE := $(if $(CLOUDFLARE_TUNNEL_TOKEN),compose.tunnel.yml,compose.quicktunnel.yml)
TUNNEL := $(COMPOSE) -f $(TUNNEL_FILE)
QUICK_URL := grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com' | head -1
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
	@if [ -z "$${CLOUDFLARE_TUNNEL_TOKEN:-}" ]; then \
	  url=""; for i in $$(seq 1 60); do url=$$($(TUNNEL) logs tunnel 2>&1 | $(QUICK_URL)); [ -n "$$url" ] && break; sleep 1; done; \
	  echo "Quick tunnel: $${url:-not found after 60 s; see: $(TUNNEL) logs tunnel}"; \
	fi

record:
	@if [ -n "$$($(COMPOSE) ps -q app)" ]; then echo "the app service is running and would also answer to the alias app: run make down first"; exit 1; fi
	mkdir -p storage/recordings
	$(TUNNEL) up -d --no-deps tunnel
	@url="$${RECORD_TUNNEL_URL:-}"; \
	if [ -z "$${CLOUDFLARE_TUNNEL_TOKEN:-}" ]; then \
	  for i in $$(seq 1 60); do url=$$($(TUNNEL) logs tunnel 2>&1 | $(QUICK_URL)); [ -n "$$url" ] && break; sleep 1; done; \
	  if [ -z "$$url" ]; then echo "No quick tunnel URL after 60 s. Nothing was sent to Pixelforge."; $(TUNNEL) rm -sf tunnel; exit 1; fi; \
	  echo; echo "Quick tunnel: $$url"; \
	  echo "In the Pixelforge dashboard, set the Dev key's webhook URL to:"; \
	  echo "    $$url/webhooks/pixelforge/dev"; \
	  printf 'Press Enter once it is saved (Ctrl+C to stop; nothing has been sent to Pixelforge yet)... '; read -r _ < /dev/tty; \
	fi; \
	printf '%s' "$$url" > storage/recordings/tunnel-url; \
	$(TUNNEL) run --rm --build --use-aliases -e PIXELFORGE_FAKE=false -e PIXELFORGE_DEV_KEY -e PIXELFORGE_DEV_SECRET -e RECORD_TUNNEL_URL="$$url" -e RECORD_USAGE_QUERY -e RECORD_ONLY -v "$$(pwd)/storage/recordings:/var/www/html/storage/recordings" --entrypoint php app scripts/record.php; status=$$?; $(TUNNEL) rm -sf tunnel; exit $$status

scrub:
	mkdir -p tests/Fixtures/pixelforge
	@url="$${RECORD_TUNNEL_URL:-$$(cat storage/recordings/tunnel-url 2>/dev/null)}"; \
	$(COMPOSE) run --rm --build --no-deps -e PIXELFORGE_DEV_KEY -e PIXELFORGE_DEV_SECRET -e RECORD_TUNNEL_URL="$$url" -e RECORD_ONLY -v "$$(pwd)/storage/recordings:/var/www/html/storage/recordings" -v "$$(pwd)/tests/Fixtures:/var/www/html/tests/Fixtures" --entrypoint php app scripts/scrub.php storage/recordings/raw tests/Fixtures/pixelforge

check-pf-image:
	$(COMPOSE) run --rm --build -e PIXELFORGE_FAKE=false -e PIXELFORGE_DEV_KEY -v "$$(pwd)/docs:/var/www/html/docs" --entrypoint php app scripts/check-pf-image.php
