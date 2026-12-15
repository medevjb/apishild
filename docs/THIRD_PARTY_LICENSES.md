# Third-party licenses

APIShield's own code is licensed under Apache-2.0 ([LICENSE](../LICENSE), [NOTICE](../NOTICE), [ADR-0013](adr/0013-license.md)). This file inventories the third-party software it depends on or runs, as required by ADR-0013, and flags licenses that need an owner decision.

Generated on 2026-12-08 from the lockfiles in this commit:
- Composer: the `license` field of every package in `apps/backend/composer.lock`.
- npm: the `license` field of every package in `apps/dashboard/package-lock.json` and `tests/e2e/package-lock.json`.
- Go: `go.mod` of each module, licenses as shown on pkg.go.dev (spot-checked on 2026-12-08: go-redis, vtprotobuf, pgservicefile).
- Container images: the tags in `compose.yaml`, `compose.ci.yaml`, `gateway/envoy/ci/compose.smoke.yaml`, the Dockerfiles under `infrastructure/docker/` and `examples/upstream/`, and `docs/VERSIONS.md`.

The license fields are what each package declares; they were not checked against every package's LICENSE file. Re-generate after dependency updates.

## 1. Items for owner review

| Item | License | Where it is used | Assessment |
|---|---|---|---|
| `grafana/grafana:13.2.7` | AGPL-3.0 | Optional `observability` profile only, off by default | Run unmodified as a separate container from the official image; not linked with or distributed as part of APIShield's code. The repository ships only Grafana provisioning files. Keep it optional and unmodified |
| `grafana/k6:2.4.0` | AGPL-3.0 | Pinned in `docs/VERSIONS.md` for benchmarks; not referenced by Compose or CI in this commit | Same reasoning as Grafana if used as a separate, unmodified tool container |
| `redis:8.12.1-alpine` | Redis 8: tri-license, RSALv2 or SSPLv1 or AGPLv3 (choice of the user) | Core service (`redis`) and CI | Used unmodified as a separate server over the network protocol, locally. No Redis code is distributed with APIShield. Owner to confirm that this local, non-hosted use is acceptable under the chosen option |
| `@img/sharp-libvips-*` 1.3.5, parts of `@img/sharp-*` 0.35.6 | LGPL-3.0-or-later (libvips binaries) | Optional dependency of `next` (via `sharp`) in the dashboard; npm installs only the binary for the build platform | Dynamically loaded shared library, unmodified. May be included in the dashboard image's standalone output; LGPL obligations (notice, allowing replacement) apply if the image is ever distributed. Owner to verify with `docker run --rm --entrypoint ls apishield/dashboard:local node_modules/@img` |
| `nette/schema`, `nette/utils` | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only | Backend (transitive, via `league/config` / `league/commonmark`) | Disjunctive license; APIShield uses them under BSD-3-Clause. No action |
| `caniuse-lite` | CC-BY-4.0 | Dashboard build (browser data used by the Next.js toolchain) | Data, attribution license; compatible. No action beyond this notice |
| `geist` | SIL Open Font License 1.1 | Dashboard font | Fonts may be bundled and used freely; the font may not be sold by itself. No action |
| Dev-only MPL-2.0: `lightningcss` (+ platform binaries), `axe-core` | MPL-2.0 | Dashboard build and tests only (Tailwind CSS compilation, accessibility testing); not in the runtime image except as compiled output | File-level copyleft applies only to modified MPL files; none are modified. No action |
| Debian / Alpine base layers (`postgres`, `redis`, `node`, `golang`, `dunglas/frankenphp`, `composer` images) | Mixed, including GPL/LGPL system packages | All base images | Standard distribution packages in official images, used unmodified. Relevant only if images are redistributed (no image is published) |
| `apps/backend/composer.json` declares `"license": "MIT"` | — | Backend package metadata (left from the Laravel skeleton) | Contradicts the repository's Apache-2.0 license (ADR-0013). Owner/backend to change it to `Apache-2.0` (not changed here: code files are outside this task) |

No package in any lockfile has a missing or unknown license field.

## 2. Copied source code

| Source | License | Where | Notice |
|---|---|---|---|
| Studio Admin (next-shadcn-admin-dashboard), © 2024 Mohammed Arham Khan | MIT | App shell structure in `apps/dashboard/src/components/shell/` and helpers ([ADR-0014](adr/0014-dashboard-shell-from-studio-admin.md)) | Full text in [`apps/dashboard/THIRD_PARTY_NOTICES.md`](../apps/dashboard/THIRD_PARTY_NOTICES.md); adapted files carry a header comment |

## 3. Container images

| Image | Used by | License of the main software |
|---|---|---|
| `envoyproxy/envoy:distroless-v1.40.2` | `envoy` runtime image | Apache-2.0 (Envoy); distroless base Apache-2.0 plus Debian packages |
| `golang:1.27.4-trixie` | Build stage of the Envoy launcher, probe, policy, telemetry and upstream images; CI Go jobs; smoke stack | BSD-3-Clause (Go); Debian packages |
| `scratch` | Runtime of policy, telemetry, upstream and probe images | — (empty) |
| `dunglas/frankenphp:1.14.1-php8.4-trixie` | Backend, horizon, scheduler, migrate, gateway-init | FrankenPHP MIT; Caddy Apache-2.0; PHP License 3.01; Debian packages |
| `composer:2.11.1` | Backend build stage (copies the `composer` binary) | MIT |
| `node:26.14.0-trixie-slim` | Dashboard build and runtime | Node.js MIT (bundled dependencies under their own permissive licenses); Debian packages |
| `postgres:18.7-trixie` | `postgres`, `telemetry-db-init`, CI | PostgreSQL License; Debian packages |
| `redis:8.12.1-alpine` | `redis`, CI | RSALv2 / SSPLv1 / AGPLv3 (see §1); Alpine packages |
| `prom/prometheus:v3.16.0-distroless` | `prometheus` (optional profile), smoke stack | Apache-2.0 |
| `grafana/grafana:13.2.7` | `grafana` (optional profile), smoke stack | AGPL-3.0 (see §1) |
| `grafana/k6:2.4.0` | Pinned for benchmarks (VERSIONS.md) | AGPL-3.0 (see §1) |
| Playwright Chromium (downloaded by `npx playwright install`) | E2E tests (CI, local) | Chromium: BSD-3-Clause and bundled third-party licenses |

## 4. Go modules

| Module | Version | Used by | License |
|---|---|---|---|
| `github.com/envoyproxy/go-control-plane/envoy` | v1.40.0 | policy, telemetry | Apache-2.0 |
| `google.golang.org/grpc` | v1.85.0 | policy, telemetry | Apache-2.0 |
| `google.golang.org/protobuf` | v1.36.12 | policy, telemetry | BSD-3-Clause |
| `google.golang.org/genproto/googleapis/rpc` | v0.0.0-20261202194610-22e8acf14972 | policy, telemetry | Apache-2.0 |
| `github.com/redis/go-redis/v9` | v9.24.1 | policy | BSD-2-Clause |
| `github.com/jackc/pgx/v5` | v5.13.0 | telemetry | MIT |
| `github.com/jackc/pgpassfile` | v1.0.0 | telemetry (indirect) | MIT |
| `github.com/jackc/pgservicefile` | v0.0.0-20240606120523-5a60cdf6a761 | telemetry (indirect) | MIT |
| `github.com/jackc/puddle/v2` | v2.2.3 | telemetry (indirect) | MIT |
| `github.com/cespare/xxhash/v2` | v2.3.0 | policy, telemetry (indirect) | MIT |
| `github.com/cncf/xds/go` | v0.0.0-20260202195803-dba9d589def2 | policy, telemetry (indirect) | Apache-2.0 |
| `github.com/envoyproxy/protoc-gen-validate` | v1.3.3 | policy, telemetry (indirect) | Apache-2.0 |
| `github.com/planetscale/vtprotobuf` | v0.6.1-0.20240319094008-0393e58bdf10 | policy, telemetry (indirect) | BSD-3-Clause |
| `go.uber.org/atomic` | v1.12.0 | policy (indirect) | MIT |
| `golang.org/x/net` | v0.60.0 | policy, telemetry (indirect) | BSD-3-Clause |
| `golang.org/x/sys` | v0.50.0 | policy, telemetry (indirect) | BSD-3-Clause |
| `golang.org/x/text` | v0.42.0 | policy, telemetry (indirect) | BSD-3-Clause |
| `golang.org/x/sync` | v0.23.0 | telemetry (indirect) | BSD-3-Clause |
| `golang.org/x/vuln/cmd/govulncheck` | v1.10.0 | CI only (`go run`) | BSD-3-Clause |

`examples/upstream`, `infrastructure/docker/probe` and `infrastructure/docker/envoy/launcher` use only the Go standard library (BSD-3-Clause).

## 5. Backend (Composer)

### 5.1 Production packages (`packages`, installed in the runtime image with `--no-dev`)

| Package | Version | License |
|---|---|---|
| `brick/math` | 1.0.0 | MIT |
| `carbonphp/carbon-doctrine-types` | 3.2.1 | MIT |
| `dflydev/dot-access-data` | v3.0.3 | MIT |
| `doctrine/inflector` | 2.1.1 | MIT |
| `doctrine/lexer` | 3.0.3 | MIT |
| `dragonmantank/cron-expression` | v3.6.1 | MIT |
| `egulias/email-validator` | 4.0.5 | MIT |
| `fruitcake/php-cors` | v1.4.0 | MIT |
| `graham-campbell/result-type` | v1.2.0 | MIT |
| `guzzlehttp/guzzle` | 8.6.2 | MIT |
| `guzzlehttp/promises` | 3.2.0 | MIT |
| `guzzlehttp/psr7` | 3.6.0 | MIT |
| `guzzlehttp/uri-template` | v2.0.1 | MIT |
| `laravel/framework` | v13.45.0 | MIT |
| `laravel/horizon` | v5.52.0 | MIT |
| `laravel/prompts` | v0.3.28 | MIT |
| `laravel/sanctum` | v4.5.0 | MIT |
| `laravel/sentinel` | v1.1.0 | MIT |
| `laravel/serializable-closure` | v2.2.0 | MIT |
| `laravel/tinker` | v3.2.0 | MIT |
| `league/commonmark` | 2.10.11 | BSD-3-Clause |
| `league/config` | v1.2.0 | BSD-3-Clause |
| `league/flysystem` | 3.36.0 | MIT |
| `league/flysystem-local` | 3.35.3 | MIT |
| `league/mime-type-detection` | 1.17.0 | MIT |
| `league/uri` | 7.10.1 | MIT |
| `league/uri-interfaces` | 7.10.1 | MIT |
| `monolog/monolog` | 3.13.0 | MIT |
| `nesbot/carbon` | 3.15.2 | MIT |
| `nette/schema` | v1.4.0 | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only |
| `nette/utils` | v4.1.6 | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only |
| `nikic/php-parser` | v5.10.0 | BSD-3-Clause |
| `nunomaduro/termwind` | v2.4.1 | MIT |
| `phpoption/phpoption` | 1.10.0 | Apache-2.0 |
| `psr/clock` | 1.0.0 | MIT |
| `psr/container` | 2.0.2 | MIT |
| `psr/event-dispatcher` | 1.0.0 | MIT |
| `psr/http-client` | 1.0.3 | MIT |
| `psr/http-factory` | 1.1.0 | MIT |
| `psr/http-message` | 2.0 | MIT |
| `psr/log` | 3.0.2 | MIT |
| `psr/simple-cache` | 3.0.0 | MIT |
| `psy/psysh` | v0.12.24 | MIT |
| `ramsey/collection` | 2.1.1 | MIT |
| `ramsey/uuid` | 4.10.0 | MIT |
| `symfony/clock` | v8.2.0 | MIT |
| `symfony/console` | v8.2.0 | MIT |
| `symfony/css-selector` | v8.2.0 | MIT |
| `symfony/deprecation-contracts` | v3.8.1 | MIT |
| `symfony/error-handler` | v8.2.0 | MIT |
| `symfony/event-dispatcher` | v8.2.0 | MIT |
| `symfony/event-dispatcher-contracts` | v3.8.1 | MIT |
| `symfony/finder` | v8.2.0 | MIT |
| `symfony/http-foundation` | v8.2.0 | MIT |
| `symfony/http-kernel` | v8.2.0 | MIT |
| `symfony/mailer` | v8.2.0 | MIT |
| `symfony/mime` | v8.2.0 | MIT |
| `symfony/polyfill-ctype` | v1.37.0 | MIT |
| `symfony/polyfill-deepclone` | v1.43.2 | MIT |
| `symfony/polyfill-intl-grapheme` | v1.43.3 | MIT |
| `symfony/polyfill-intl-idn` | v1.43.0 | MIT |
| `symfony/polyfill-intl-normalizer` | v1.43.0 | MIT |
| `symfony/polyfill-mbstring` | v1.43.3 | MIT |
| `symfony/polyfill-php80` | v1.43.0 | MIT |
| `symfony/polyfill-php82` | v1.43.0 | MIT |
| `symfony/polyfill-php83` | v1.43.0 | MIT |
| `symfony/polyfill-php84` | v1.43.0 | MIT |
| `symfony/polyfill-php85` | v1.44.0 | MIT |
| `symfony/polyfill-php86` | v1.43.0 | MIT |
| `symfony/polyfill-time` | v1.42.0 | MIT |
| `symfony/process` | v8.2.0 | MIT |
| `symfony/routing` | v8.2.0 | MIT |
| `symfony/service-contracts` | v3.8.1 | MIT |
| `symfony/string` | v8.2.0 | MIT |
| `symfony/translation` | v8.2.0 | MIT |
| `symfony/translation-contracts` | v3.8.1 | MIT |
| `symfony/uid` | v8.2.0 | MIT |
| `symfony/var-dumper` | v8.2.0 | MIT |
| `symfony/yaml` | v8.2.0 | MIT |
| `tijsverkoyen/css-to-inline-styles` | v2.4.0 | BSD-3-Clause |
| `vlucas/phpdotenv` | v5.8.1 | BSD-3-Clause |
| `voku/portable-ascii` | 2.1.1 | MIT |

### 5.2 Development packages (`packages-dev`, CI image target `ci` and host tooling only)

56 packages: MIT 28, BSD-3-Clause 25, Apache-2.0 3. Main ones: Pest and its plugins, PHPUnit and `sebastian/*` (BSD-3-Clause), Larastan/PHPStan, Pint, Mockery (BSD-3-Clause), Faker, Collision, `opis/json-schema` (Apache-2.0). No copyleft licenses.

## 6. Dashboard (npm)

### 6.1 Production dependencies

All non-dev entries of `apps/dashboard/package-lock.json` (151 packages, plus the platform-specific optional binaries in §6.2). Entries marked optional are installed only where npm resolves them.

| Package | Version | License |
|---|---|---|
| `@emnapi/runtime` | 1.11.3 | MIT (optional) |
| `@floating-ui/core` | 1.8.0 | MIT |
| `@floating-ui/dom` | 1.8.0 | MIT |
| `@floating-ui/react-dom` | 2.1.9 | MIT |
| `@floating-ui/utils` | 0.2.12 | MIT |
| `@hookform/resolvers` | 7.0.12 | MIT |
| `@img/colour` | 1.1.0 | MIT (optional) |
| `@next/env` | 16.5.0 | MIT |
| `@next/safe-image-optimization` | 0.0.5 | MIT |
| `@radix-ui/env-check` | 0.0.2 | MIT |
| `@radix-ui/number` | 1.1.4 | MIT |
| `@radix-ui/primitive` | 1.2.1 | MIT |
| `@radix-ui/react-accessible-icon` | 1.2.1 | MIT |
| `@radix-ui/react-accordion` | 1.3.2 | MIT |
| `@radix-ui/react-alert-dialog` | 1.2.2 | MIT |
| `@radix-ui/react-arrow` | 1.1.18 | MIT |
| `@radix-ui/react-aspect-ratio` | 1.2.1 | MIT |
| `@radix-ui/react-avatar` | 1.3.2 | MIT |
| `@radix-ui/react-checkbox` | 1.4.2 | MIT |
| `@radix-ui/react-collapsible` | 1.2.2 | MIT |
| `@radix-ui/react-collection` | 1.2.1 | MIT |
| `@radix-ui/react-compose-refs` | 1.1.6 | MIT |
| `@radix-ui/react-context` | 1.3.1 | MIT |
| `@radix-ui/react-context-menu` | 2.4.2 | MIT |
| `@radix-ui/react-dialog` | 1.3.2 | MIT |
| `@radix-ui/react-direction` | 1.2.1 | MIT |
| `@radix-ui/react-dismissable-layer` | 1.2.2 | MIT |
| `@radix-ui/react-dropdown-menu` | 2.2.2 | MIT |
| `@radix-ui/react-focus-guards` | 1.2.1 | MIT |
| `@radix-ui/react-focus-scope` | 1.3.2 | MIT |
| `@radix-ui/react-form` | 0.3.1 | MIT |
| `@radix-ui/react-hover-card` | 1.2.2 | MIT |
| `@radix-ui/react-id` | 1.1.5 | MIT |
| `@radix-ui/react-label` | 2.1.18 | MIT |
| `@radix-ui/react-menu` | 2.2.2 | MIT |
| `@radix-ui/react-menubar` | 1.2.2 | MIT |
| `@radix-ui/react-navigation-menu` | 1.4.2 | MIT |
| `@radix-ui/react-one-time-password-field` | 0.2.2 | MIT |
| `@radix-ui/react-password-toggle-field` | 0.2.2 | MIT |
| `@radix-ui/react-popover` | 1.3.2 | MIT |
| `@radix-ui/react-popper` | 1.4.1 | MIT |
| `@radix-ui/react-portal` | 1.2.1 | MIT |
| `@radix-ui/react-presence` | 1.1.12 | MIT |
| `@radix-ui/react-primitive` | 2.2.1 | MIT |
| `@radix-ui/react-progress` | 1.2.2 | MIT |
| `@radix-ui/react-radio-group` | 1.5.2 | MIT |
| `@radix-ui/react-roving-focus` | 1.2.2 | MIT |
| `@radix-ui/react-scroll-area` | 1.4.1 | MIT |
| `@radix-ui/react-select` | 2.4.2 | MIT |
| `@radix-ui/react-separator` | 1.2.1 | MIT |
| `@radix-ui/react-slider` | 1.6.2 | MIT |
| `@radix-ui/react-slot` | 1.5.1 | MIT |
| `@radix-ui/react-switch` | 1.4.2 | MIT |
| `@radix-ui/react-tabs` | 1.2.2 | MIT |
| `@radix-ui/react-toast` | 1.3.2 | MIT |
| `@radix-ui/react-toggle` | 1.2.2 | MIT |
| `@radix-ui/react-toggle-group` | 1.2.2 | MIT |
| `@radix-ui/react-toolbar` | 1.2.2 | MIT |
| `@radix-ui/react-tooltip` | 1.4.2 | MIT |
| `@radix-ui/react-use-callback-ref` | 1.1.6 | MIT |
| `@radix-ui/react-use-controllable-state` | 1.3.1 | MIT |
| `@radix-ui/react-use-effect-event` | 0.0.6 | MIT |
| `@radix-ui/react-use-escape-keydown` | 1.1.7 | MIT |
| `@radix-ui/react-use-is-hydrated` | 0.1.4 | MIT |
| `@radix-ui/react-use-layout-effect` | 1.1.5 | MIT |
| `@radix-ui/react-use-previous` | 1.1.5 | MIT |
| `@radix-ui/react-use-rect` | 1.1.5 | MIT |
| `@radix-ui/react-use-size` | 1.1.6 | MIT |
| `@radix-ui/react-visually-hidden` | 1.2.14 | MIT |
| `@radix-ui/rect` | 1.1.4 | MIT |
| `@reduxjs/toolkit` | 2.16.0 | MIT |
| `@standard-schema/spec` | 1.1.0 | MIT |
| `@standard-schema/utils` | 0.3.0 | MIT |
| `@swc/helpers` | 0.5.24 | Apache-2.0 |
| `@tanstack/query-core` | 5.108.4 | MIT |
| `@tanstack/react-query` | 5.108.4 | MIT |
| `@tanstack/react-store` | 0.11.4 | MIT |
| `@tanstack/react-table` | 9.3.1 | MIT |
| `@tanstack/store` | 0.11.3 | MIT |
| `@tanstack/table-core` | 9.3.1 | MIT |
| `@types/d3-array` | 3.2.2 | MIT |
| `@types/d3-color` | 3.1.3 | MIT |
| `@types/d3-ease` | 3.0.2 | MIT |
| `@types/d3-interpolate` | 3.0.4 | MIT |
| `@types/d3-path` | 3.1.1 | MIT |
| `@types/d3-scale` | 4.0.9 | MIT |
| `@types/d3-shape` | 3.2.0 | MIT |
| `@types/d3-time` | 3.0.4 | MIT |
| `@types/d3-timer` | 3.0.2 | MIT |
| `@types/react` | 19.3.3 | MIT |
| `@types/react-dom` | 19.3.0 | MIT |
| `@types/use-sync-external-store` | 0.0.6 | MIT |
| `baseline-browser-mapping` | 2.11.42 | Apache-2.0 |
| `caniuse-lite` | 1.0.30001830 | CC-BY-4.0 |
| `class-variance-authority` | 0.7.1 | Apache-2.0 |
| `client-only` | 0.0.1 | MIT |
| `clsx` | 2.1.1 | MIT |
| `cmdk` | 1.1.1 | MIT |
| `cn` | 0.5.2 | MIT |
| `csstype` | 3.2.4 | MIT |
| `d3-array` | 3.2.5 | ISC |
| `d3-color` | 3.1.1 | ISC |
| `d3-ease` | 3.0.2 | BSD-3-Clause |
| `d3-format` | 3.1.3 | ISC |
| `d3-interpolate` | 3.0.2 | ISC |
| `d3-path` | 3.1.1 | ISC |
| `d3-scale` | 4.0.3 | ISC |
| `d3-shape` | 3.2.1 | ISC |
| `d3-time` | 3.1.1 | ISC |
| `d3-time-format` | 4.1.1 | ISC |
| `d3-timer` | 3.0.2 | ISC |
| `decimal.js-light` | 2.5.1 | MIT |
| `detect-libc` | 2.1.2 | Apache-2.0 |
| `detect-node-es` | 1.1.0 | MIT |
| `es-toolkit` | 1.53.2 | MIT |
| `eventemitter3` | 5.0.4 | MIT |
| `geist` | 1.9.2 | SIL OPEN FONT LICENSE |
| `get-nonce` | 1.0.1 | MIT |
| `immer` | 11.2.14 | MIT |
| `internmap` | 2.0.3 | ISC |
| `lucide-react` | 1.88.0 | ISC |
| `nanoid` | 3.3.20 | MIT |
| `next` | 16.5.0 | MIT |
| `picocolors` | 1.1.1 | ISC |
| `postcss` | 8.5.23 | MIT |
| `radix-ui` | 1.8.2 | MIT |
| `react` | 19.3.1 | MIT |
| `react-dom` | 19.3.1 | MIT |
| `react-hook-form` | 7.92.0 | MIT |
| `react-is` | 19.3.1 | MIT |
| `react-redux` | 9.3.1 | MIT |
| `react-remove-scroll` | 2.7.2 | MIT |
| `react-remove-scroll-bar` | 2.3.8 | MIT |
| `react-style-singleton` | 2.2.3 | MIT |
| `recharts` | 3.11.3 | MIT |
| `redux` | 5.0.1 | MIT |
| `redux-thunk` | 3.1.0 | MIT |
| `reselect` | 5.2.0 | MIT |
| `scheduler` | 0.28.0 | MIT |
| `semver` | 7.8.6 | ISC (optional) |
| `sharp` | 0.35.6 | Apache-2.0 (optional) |
| `sonner` | 2.0.8 | MIT |
| `source-map-js` | 1.3.0 | BSD-3-Clause |
| `styled-jsx` | 5.1.6 | MIT |
| `tiny-invariant` | 1.3.3 | MIT |
| `tslib` | 2.9.1 | 0BSD |
| `use-callback-ref` | 1.3.3 | MIT |
| `use-sidecar` | 1.1.3 | MIT |
| `use-sync-external-store` | 1.7.0 | MIT |
| `victory-vendor` | 38.1.1 | MIT AND ISC AND BSD-3-Clause |
| `zod` | 4.6.7 | MIT |

### 6.2 Platform-specific optional binaries

npm installs only the variant for the build platform (in the image: Linux).

| Package group (optional, one per platform) | Version | Licenses |
|---|---|---|
| `@img/sharp-*` (16 packages) | 0.35.6 | Apache-2.0, Apache-2.0 AND LGPL-3.0-or-later, Apache-2.0 AND LGPL-3.0-or-later AND MIT |
| `@img/sharp-libvips-*` (10 packages) | 1.3.5 | LGPL-3.0-or-later |
| `@next/safe-image-optimization-*` (11 packages) | 0.0.5 | MIT |
| `@next/swc-*` (8 packages) | 16.5.0 | MIT |

### 6.3 Development dependencies

493 packages: MIT 412, MPL-2.0 25, Apache-2.0 21, ISC 17, BSD-2-Clause 9, BlueOak-1.0.0 4, BSD-3-Clause 2, Python-2.0 1, CC0-1.0 1, (MIT OR CC0-1.0) 1. MPL-2.0 entries are `lightningcss` and its platform binaries plus `axe-core` (see §1); BlueOak-1.0.0 (`minimatch`, `lru-cache`, `graceful-fs`, …), Python-2.0 (`argparse`) and CC0-1.0 are permissive. Main tools: ESLint, TypeScript, Vitest, Testing Library, jsdom, Tailwind CSS, `openapi-typescript`.

## 7. End-to-end tests (npm, `tests/e2e`)

| Package | Version | License |
|---|---|---|
| `@playwright/test`, `playwright`, `playwright-core` | 1.65.2 | Apache-2.0 |
| `typescript` | 5.9.3 | Apache-2.0 |
| `@types/node` | 26.6.11 | MIT |
| `undici-types` | 8.9.0 | MIT |

## 8. CI actions

GitHub Actions used by `.github/workflows/ci.yml` (pinned to commit SHAs): `actions/checkout`, `actions/cache`, `actions/setup-node`, `actions/upload-artifact` (MIT) and `shivammathur/setup-php` (MIT). They run on GitHub's runners and are not distributed with APIShield.
