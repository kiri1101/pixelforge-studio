# Version manifest: Pixelforge Studio (Task 1)

- **This file is the canonical manifest** (owner decision OQ-B4, 27 Nov). It lives in the project repository and is a `ProtectedPath`: the agent proposes changes in its ledger, and the owner commits them. The planning folder's copy was replaced by a pointer.
- Resolved 2026-11-26 from official sources (see `docs/facts.md`).
- **Cooldown:** 14 days, unless the release is the earliest fix for an advisory affecting the version we'd otherwise use.
- **Digests:** the pins are **multi-arch index digests** from the Docker Hub API (1b, 26 Nov):
  - `php:8.5.13-fpm-trixie` `sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9` (rebuilt 26 Nov);
  - `postgres:18.7` `sha256:c699303802144847d238196173655dbbecf7a96aeca1565f2b02eb671a1f0b6b`;
  - `valkey/valkey:8.1.12` `sha256:5032c4dd7abe08d6fd9382054608183e2bf1f7e3895ef619b8784698454325f7`;
  - `node:26.13.1-trixie` `sha256:f8e5d4bb28fa55c74f1345166a082a10b7c68f22304350c1ce0d18358ae94996`;
  - `cloudflare/cloudflared:2026.11.0` `sha256:b94b96edf2c9c4360f8879c8580cfaa99077f19c849ec595ca2f711b27d4f344` (read 27 Nov with `docker buildx imagetools inspect`, for INC-7).
- **Rebuilds:** official images are rebuilt for base-OS security updates without changing the version tag, so a digest moves. The per-arch digests listed in the table below were read on 26 Nov and are superseded by these index digests.

| Component | Exact version | Released | Cooldown status | Digest or source |
|---|---|---|---|---|
| PHP runtime image | `php:8.5.13-fpm-trixie` | 19 Nov 2026 | **Exception:** the 8.5 security release (GHSA-qc49, GHSA-jm4m and others) | `sha256:24e0eb7bb938909b53c39fd9039d7eb53defa4620f3e57a80efa5556565497ad` |
| Node (build and dev) | `node:26.13.1` | 11 Nov 2026 | OK (15 days); also a security release | `sha256:bcaafe01655722314a2e8b2233b0de90bc33c8de0c9ce7a239a63a9d47fc4527` |
| PostgreSQL (local and CI) | `postgres:18.7` | 12 Nov 2026 | OK (14 days); security release | `sha256:32f5fdbf4d27ebe0d4552313126a593400f40b21bff207e43617b2305838bce3` |
| PostgreSQL (prod) | Neon 18 (minor managed by Neon) | — | — | Neon project setting |
| Valkey (local and CI) | `valkey/valkey:8.1.12` | 18 Nov 2026 | **Exception:** CVE-2026-130822 | `sha256:0f26f0226b7de4b05bb8f17d684a779721af2d6a7a67dd3d33722f684c7b8dbf` |
| Valkey (prod) | Render Key Value, Valkey 8 (minor managed by Render) | — | — | recorded by `doctor` |
| nginx | `1.30.8-1~trixie` (nginx.org stable repo) | 23 Nov 2026 | **Exception:** CVE-2026-132779 | nginx.org key `573BFD6B3D8FBC641079A6ABABF5BD827BD9BF62` |
| Composer | 2.11.3 | 24 Nov 2026 | **Exception:** GHSA-374h | github.com/composer/composer releases (tag e4a580d) |
| laravel/framework | 13.44.1 | 24 Nov 2026 | **Exception:** GHSA-c25c, GHSA-8h64 | packagist |
| laravel/fortify | 1.44.0 | 24 Nov 2026 | **Exception:** GHSA-72pr | packagist |
| inertiajs/inertia-laravel | 3.7.0 | 2 Nov 2026 | OK (24 days); 3.8.0 (23 Nov) is too new and fixes no advisory | packagist |
| @inertiajs/vue3 | 3.11.0 | 2 Nov 2026 | OK (24 days) | npm |
| **vite-plus** and **@voidzero-dev/vite-plus-core** (the starter kit's build tool, Vite+) | **1.5.1** (both) | 9 Nov 2026 | OK (17 days). **The kit's 1.4.0 is vulnerable:** GHSA-p4f5 lists "npm vite-plus" affected `<=1.5.0`, patched `1.5.1`. 1.6.0 and later (11 Nov onwards) are too new. | npm registry, advisory GHSA-p4f5 |
| vite (standalone) | not used | — | The kit uses Vite+ instead; the GHSA-p4f5 fix is covered by vite-plus 1.5.1 | — |
| pestphp/pest | **5.3.5** | 31 Oct 2026 | OK (26 days). 5.3.6 and 5.3.7 (14–16 Nov) are too new. It requires php ^8.4 and phpunit ^13. | repo.packagist.org p2 |
| pestphp/pest-plugin-laravel | **5.0.1** | 29 Jul 2026 | OK | repo.packagist.org p2 (`security-advisories: []`) |
| pestphp/pest-plugin-mutate | the version Composer resolves for Pest 5.3.5 (`^5.0.2`), checked ≥ 14 days old | — | to record at install | pulled in by Pest's `require` |
| vue | 3.5.46 | 20 Nov 2026 | **Exception:** GHSA-4vq7 | npm |
| brick/math | 1.0.0 | 12 Sep 2026 | OK | packagist |
| Laravel Vue starter kit | commit **`1959e1a26b1cabd02037c30210e14c5752d2b431`** ("Fix: Lowercase the email on profile update to match Fortify") | 10 Nov 2026 | OK (16 days). The head `c292d27` (25 Nov) is too new. | GitHub API, commits up to 12 Nov |
| Xdebug (dev and CI only) | 3.5.3 | 8 Jun 2026 | OK | xdebug.org |
| phpredis | **6.3.0** (stable) | 6 Nov 2025 | OK. 6.4.0RC1 is a beta, not used. | pecl.php.net allreleases |
| Grype (CI scanner) | **v0.121.3** | 9 Nov 2026 | OK (17 days); v0.122.x is too new | GitHub API releases |
| Claude Code (agent image) | **2.1.323** | 12 Nov 2026 | OK (14 days); npm `latest` 2.1.332 (24 Nov) is too new | registry.npmjs.org `time` |
| Composer (as installed) | 2.11.3 phar, sha256 `04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec` | 24 Nov 2026 | Exception: GHSA-374h | getcomposer.org `composer.phar.sha256sum` |
| alpine (sync helper only) | `alpine:3.25.1@sha256:deacde40308b959536d03736c06b3d40e090189155a25fe244ec5c606cf9dc2e` | 16 Dec 2026 | OK from 30 Dec | Docker Hub API |
| debian (sandbox proxy only) | `debian:trixie-20261218-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979` | 20 Dec 2026 | OK from 3 Jan | Docker Hub API |
| cloudflared (owner's tunnel) | 2026.11.0 (12 Nov), the newest ≥ 14 days old | 12 Nov 2026 | OK | github.com/cloudflare/cloudflared |
| Pest, Guzzle, Tailwind, reka-ui, other transitive packages | the lock-file versions, each ≥ 14 days old unless fixing an advisory | — | checked by `composer audit` and `npm audit` in CI | lock files |
| brianium/paratest (Pest's parallel runner) | **7.27.5**, pinned exactly in `require-dev` (owner decision OQ-B1, 27 Nov) | 29 Oct 2026 | OK. **Pinned below what Composer resolves:** 7.28.0 changes `SuiteLoader::$tests` to a list of lists, which crashes Pest 5.3.5's `--parallel` with a `TypeError`. Claude verified that 7.27.5 changes only this package and passes 115/115 with `--parallel`. Remove the pin once a Pest release supports 7.28 | packagist |
| GitHub Actions | each pinned by commit SHA (no third-party scanner Action) | — | recorded in Task 18 | — |

**Forced transitive exceptions** (owner decision OQ-A1, 27 Nov): these fix no advisory of their own. A parent package that is itself an advisory exception requires them, and pinning that parent older would reintroduce the vulnerability. Each one passes 14 days by the date shown; re-check then.
| Package | Version | Released | Forced by | Runs where | Cooldown passed |
|---|---|---|---|---|---|
| symfony/http-foundation | 8.1.12 | 24 Nov 2026 | symfony/http-kernel 8.1.12 (`^8.1.12`; advisory PKSA-k1tg-4k6j-w4xf blocks 8.1.11) | **production server.** Read its 8.1.11 → 8.1.12 diff before Batch F | 8 Dec |
| @babel/types, @babel/helper-string-parser | 7.29.15 | 20 Nov 2026 | @babel/parser / @vue/compiler-sfc `^7.29.15` (vue 3.5.46, GHSA-4vq7) | build only | 4 Dec |
| csstype | 3.2.4 | 17 Nov 2026 | @vue/runtime-dom `^3.2.4` | types only | 1 Dec |
| source-map-js | 1.2.4 | 19 Nov 2026 | @tailwindcss/node 4.3.5 (exact) | build only | 3 Dec |
| @tanstack/virtual-core | 3.19.13 | 22 Nov 2026 | @tanstack/vue-virtual 3.13.54 (exact, via reka-ui) | **browser bundle** if a virtualized reka-ui component is used | 6 Dec |
| vscode-jsonrpc, vscode-languageserver-types | 10.0.2, 3.18.6 | 26 Nov, 20 Nov 2026 | vscode-languageserver-protocol 3.18.7 (exact, via @volar / vue-tsc) | type-checking only | 10 Dec |

The other Batch A exceptions (symfony/http-kernel, mailer, routing and serializer 8.1.12; web-auth/webauthn-lib 5.3.13) each fix an advisory. They're listed with their advisories in the Batch A report (`/out/ledger/batch-A-task-2-report.md`), and the agent copies them into this table's format in Batch B.

**Notes**
- **Two pins use the cooldown's fallback rule** (the starter kit commit and Grype): we take the newest version older than 14 days, recorded when Task 2 runs.
- **The owner's Windows machine:** Composer 2.9.5 is vulnerable to GHSA-374h. The owner should run `composer self-update` (Task 0). The project never runs Composer on Windows.
