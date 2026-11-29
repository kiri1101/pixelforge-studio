# Laravel + Vue Starter Kit

## Introduction

Our Vue starter kit provides a robust, modern starting point for building Laravel applications with a Vue frontend using [Inertia](https://inertiajs.com).

Inertia allows you to build modern, single-page Vue applications using classic server-side routing and controllers. This lets you enjoy the frontend power of Vue combined with the incredible backend productivity of Laravel and lightning-fast Vite compilation.

This Vue starter kit utilizes Vue 3 and the Composition API, TypeScript, Tailwind, and the [shadcn-vue](https://www.shadcn-vue.com) component library.

## Official Documentation

Documentation for all Laravel starter kits can be found on the [Laravel website](https://laravel.com/docs/starter-kits).

## Make targets and Git Bash on Windows

`make check-pf-image` mounts `./docs` into the container with `-v "$(pwd)/docs:/var/www/html/docs"`. The Makefile sets `MSYS_NO_PATHCONV=1` itself (it is ignored outside MSYS), so every `make` target needs nothing extra.

Running the same `docker compose ... -v "$(pwd)/docs:/var/www/html/docs" ...` line directly in a Git Bash shell, outside `make`, needs `MSYS_NO_PATHCONV=1` in front of it. Without it, Git Bash rewrites the `/var/www/html/docs` part of the argument into a Windows path and the mount fails or lands in the wrong place.

```
MSYS_NO_PATHCONV=1 docker compose -f compose.dev.yml run --rm --build -e PIXELFORGE_FAKE=false -e PIXELFORGE_DEV_KEY -v "$(pwd)/docs:/var/www/html/docs" --entrypoint php app scripts/check-pf-image.php
```

## Recording the Pixelforge fixtures (owner only)

1. `make down`, so that no running `app` container also answers to the network alias `app`.
2. In Git Bash, set `PIXELFORGE_DEV_KEY`, and optionally `PIXELFORGE_DEV_SECRET` (only to check the recorded signatures) and `RECORD_USAGE_QUERY` (`start_date={today}&end_date={today}`; `{today}` becomes today's UTC date).
   - **Tunnel:** without `CLOUDFLARE_TUNNEL_TOKEN`, `make record` uses a Cloudflare **Quick Tunnel** (`compose.quicktunnel.yml`): a random `https://<words>.trycloudflare.com` address, with no Cloudflare account or domain needed.
   - With a token (a named tunnel on your own domain, `compose.tunnel.yml`), it uses that instead. Then also set `RECORD_TUNNEL_URL` to `https://<tunnel-host>`.
3. `make record`. It starts only the `tunnel` service.
   - **With a Quick Tunnel,** it prints the address and **waits for Enter** while you set the Dev key's webhook URL in the Pixelforge dashboard to `<address>/webhooks/pixelforge/dev`. Nothing is sent to Pixelforge before you press Enter.
   - It then runs `scripts/record.php` in a fresh `app` container that answers to the alias `app` and listens for webhooks on port 8081.
   - During `Waiting up to 120 s for webhook deliveries…`, press **Send test event** in the dashboard: it's the only way Pixelforge sends a `ping`.
   - The raw recordings go to `storage/recordings/raw/`, which is git-ignored, because they hold real IDs, signed URLs and Cloudflare's headers (including your public IP).
4. `make scrub` scrubs every raw recording in one pass (string tokens only, so `raw_body` keeps Pixelforge's exact text otherwise), re-signs the webhooks over `raw_body` with `whsec_test_fixture`, and writes `tests/Fixtures/pixelforge/*.json`.
   - Run it in the same terminal: it fails, naming only the JSON path, if the key, its last 8 characters, the secret or the tunnel host appear, or if any URL query, fragment or unrecognised identifier remains. The tunnel address is read from `storage/recordings/tunnel-url`, which `make record` writes.
   - The same step outside `make`: `php scripts/scrub.php storage/recordings/raw tests/Fixtures/pixelforge`.

## Contributing

Thank you for considering contributing to our starter kit! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

All contributions to the Starter Kits from now on should be made through [Maestro](https://github.com/laravel/maestro).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## License

The Laravel + Vue starter kit is open-sourced software licensed under the MIT license.
