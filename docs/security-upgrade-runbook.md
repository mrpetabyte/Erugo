# Security Review and Dependency Upgrade Runbook

Use this document when asked to perform a security review and dependency upgrade for Erugo. It captures the environment quirks, the exact commands that worked, the current baseline, security review checkpoints, and the known upgrade blockers so another agent can repeat the process without rediscovering them.

Last completed review: **2026-12-20**

## 1. Ground rules

- **Do not run Laravel Pint.** `vendor/bin/pint` is forbidden as a formatting or verification step. Preserve existing formatting and make only targeted manual edits.
- **Verify Docker availability first** with `docker version`. When Docker is available, prefer running Composer, PHPUnit, and image builds inside Alpine + PHP 8.4 containers so dependency resolution and runtime behavior match production. If Docker is unavailable, validate upstream tags/packages via APIs and state clearly that the image was not built.
- **Do not assume PHP or Composer are installed on the Windows host.** Use Docker (`php:8.4-cli-alpine` / `composer:latest`) first, or fall back to portable PHP 8.4 on Windows.
- **Do not commit unless the user explicitly asks.** If asked, use the mandated Git identity for both author and committer:
  - Name: `Megabyte`
  - Email: `314449470+mrpetavibe@users.noreply.github.com`
  - Apply it directly on every commit command, without changing repo/global Git config and without `Co-authored-by` trailers:
    ```cmd
    git -c user.name="Megabyte" -c user.email="314449470+mrpetavibe@users.noreply.github.com" commit -m "chore(deps): ..."
    ```
- **Never commit `AGENTS.md`, `prod_logs/`, `.env`, `public/build/`, `vendor/`, or `node_modules/`.**
- **Only stage intended files.** Inspect `git status`, `git diff`, and `git diff --cached` before committing.
- **Use Conventional Commits**, for example:
  - `fix(security): prevent reverse-share account takeover and auth bypasses`
  - `fix(security): harden media processing, ImageMagick policy, and container startup`
  - `fix(deps): patch frontend security advisories`
  - `docs(security): refresh security upgrade runbook for PHP 8.4 and Laravel 13`
- **Production Docker is not reachable from this workspace.** Do not reference production containers, logs, or volumes.

## 2. Environment

- Shell: PowerShell 5.1 (or `cmd.exe`) on Windows
- Host Node: `v24.21.0`
- Host npm: `12.0.2`
- Production runtime: **PHP 8.4** (`php84 8.4.29-r0`, Dockerfile enforces `PHP_VERSION_ID >= 80429 && < 80500` on `amd64`, temporarily allowing `80428` on `arm64` until Alpine's arm builders publish `8.4.29`), **Node 22** build stage (`node:22-alpine`), **Alpine 3.24**, **Caddy 2.11.9**, **tusd 2.10.4**, **Supervisor 4.3.0**, **ImageMagick 7.1.2.38** (hardened `/etc/ImageMagick-7/policy.xml`), **FFmpeg 8.1.4**, **ExifTool 13.68**, **Poppler 25.12.0**
- CI runtime (`.github/workflows/tests.yml`): PHP `8.4`, Node `22`
- Backend package manager: Composer
- Frontend package manager: npm
- Tests: PHPUnit 12, using in-memory SQLite and a testing `APP_KEY` from `phpunit.xml`, plus `node tests/frontend/static-checks.mjs` and `node tests/frontend/translations.mjs`
- **Do not use WSL PHP 8.5 for Composer resolution** — always resolve against PHP 8.4 so lockfiles match the Docker runtime and CI.

## 3. Baseline after the 2026-12-20 review (incl. upstream `v0.5.1`)

Commits created during the review and `v0.5.1` merge (on branch `security_upgrade_runbook_review`):

| Commit | Purpose |
|---|---|
| `ad1c60e` | Prevent reverse-share invite account takeover & 2FA bypass, block deactivated self-reactivation, harden `JwtGuard`/`AuthTokens` (fix `Factory::$claims` leak, reject refresh/guest tokens as access tokens, enforce `$user->active`), revoke sessions/API tokens on admin password update, add `reverse-share-accept` rate limiter |
| `644aa60` | Ship default-deny ImageMagick `policy.xml` (using `rsvg:` for admin SVG conversion), validate EPUB cover extensions/MIME, reject text/markup MIME mismatches in `ThumbnailService`, restrict FFmpeg to `-nostdin -protocol_whitelist file`, quote `convert` coder prefixes, quote `start-container` exports + `0640` secret permissions, sanitize `storage/cors.origin`, block `*.php` under upload symlinks in Caddy, bind `tusd` to `127.0.0.1` |
| `837fbe7` | Patch 5 npm vulnerabilities (4 High including Rollup path traversal, 1 Moderate) via `npm audit fix` |
| `8615aac` | Cap cumulative `partial` upload bytes, block `layout.twig` edits, clear `oidc_linking_data` after read & harden external auth linking, harden liveshare invites/filenames, block suffix `Range` bypasses in `DownloadResume`, validate `setDownloadLimit()` `amount`, enforce read-only `root:erugo` webroot + writable `bootstrap/cache`, add `X-Frame-Options "SAMEORIGIN"` to prod Caddyfile, and drop raw `header_up X-Forwarded-*` overrides on `/files/*` |
| `2685666` | Merge upstream Erugo `v0.5.1` (`7690642`): fix `GHSA-7qj9-p3w3-75fv` RCE (`storage/app/bundles` extraction, Caddy hex upload ID guard + `127.0.0.1:8080`, `tusd -host 127.0.0.1`) and bump Dockerfile PHP floor to `80429` (`80428` arm64) |
| `5c68042` | Close residual `v0.5.1` gaps: strictly reject mixed/invalid/empty `PartialUploads` in `preCreate()`, cap bundle manifest at 10 MiB, stream-extract bundles with cumulative byte limit & symlink skipping, deduplicate manifest paths, clean up failed bundles and `postTerminate()`, enforce hex upload IDs in `bundleExtractPath()` & verify endpoints, align `docker/dev/Dockerfile` PHP floor |
| `3c81599` | Fix JWT clock-tick rejection (`+ 300`s leeway on legacy heuristic), extend default web sessions to 30-day refresh cookie / 24-hour access token, add Bearer fallback in `SharesController::checkShareAccess()`, issue fresh refresh cookie on admin self-password update, use `request()->isSecure()` in `ExternalAuthController` |
| `20f016d` | Revert overly restrictive trusted-user hardening while keeping outsider/RCE/account-takeover fixes: remove cumulative `partial` upload cap, omit `X-Frame-Options` in prod Caddyfile, remove liveshare `email_unconfirmed` block, restore suffix `Range` in `DownloadResume`, allow admins to edit `layout.twig` |

Key versions at that point:

- Docker:
  - `php:8.4-cli-alpine` (Composer build stage)
  - `node:22-alpine` (frontend build stage)
  - `alpine:3.24` (final image; `php84 8.4.29-r0`, `caddy 2.11.9-r0`, `ffmpeg 8.1.4-r0`, `imagemagick 7.1.2.38-r0`, `librsvg 2.62.3-r0`, `libheif 1.23.7-r0`, `exiftool 13.68-r0`, `poppler-utils 25.12.0-r1`)
  - `tusd 2.10.4` (latest upstream release as of 2026-11-26)
- Backend:
  - `laravel/framework 13.48.0`
  - `twig/twig 3.31.1`
  - `guzzlehttp/guzzle 7.19.1`
  - `league/commonmark 2.10.15`
  - `league/flysystem 3.36.0`
  - `phpseclib/phpseclib 3.0.59`
  - `web-auth/webauthn-lib 5.3.19`
  - `phpunit/phpunit 12.5.50`
  - `firebase/php-jwt 7.3.1`
  - `rcrowe/twigbridge 0.14.8`
  - `fedeisas/laravel-mail-css-inliner 6.0.0`
  - `php-open-source-saver/jwt-auth 2.10.0`
  - `jumbojett/openid-connect-php 1.0.2`
  - `laravel/socialite 5.30.0`
  - `intervention/image 3.11.10`
- Frontend:
  - `vue 3.5.44`
  - `dompurify 3.5.0`
  - `vite 6.4.5` (lockfile patched to `6.4.6` during `npm audit fix`)
- Audit and verification state after the review:
  - `composer audit --locked`: **0 advisories** (also verified via OSV batch query)
  - `npm audit --audit-level=low`: **0 vulnerabilities**
  - PHPUnit (Alpine 3.24, PHP `8.4.29`, hardened `imagemagick-policy.xml`): **796 passed (4277 assertions), 0 failures, 0 warnings**
  - `npm run build` + `tests/frontend/static-checks.mjs` + `tests/frontend/translations.mjs`: passed
  - `docker build -f docker/alpine/Dockerfile -t erugo-prod .` + `caddy validate` (prod & dev): succeeded

These versions are a baseline, not a ceiling. Always re-run audits before upgrading.

## 4. Review workflow

### 4.1 Inspect the repository

```cmd
git status --short
git log --oneline -10
git diff
git diff --cached
```

### 4.2 Audit dependencies

Prefer Docker for Composer so resolution always uses PHP 8.4:

```powershell
docker run --rm -v "${PWD}:/app:ro" -w /app composer:latest audit --locked --abandoned=report --no-interaction
docker run --rm -v "${PWD}:/app:ro" -w /app composer:latest show --locked --outdated --direct --no-interaction
npm audit --audit-level=low
npm outdated
```

For versions not installed yet, also query OSV:

```powershell
node -e "fetch('https://api.osv.dev/v1/querybatch',{method:'POST',headers:{'content-type':'application/json'},body:JSON.stringify({queries:[{package:{ecosystem:'Packagist',name:'laravel/framework'},version:'13.48.0'},{package:{ecosystem:'npm',name:'vite'},version:'6.4.6'}]})}).then(r=>r.json()).then(j=>console.log(JSON.stringify(j,null,2)))"
```

Classify findings:

- **Runtime**: affects the served app, API, mail, auth, uploads, or browser UI.
- **Build/dev**: affects Vite, Rollup, test tooling, or local development only. Still fix when easy.
- **Skipped major**: document why and check the target version against OSV before accepting the risk.

### 4.3 Application & container security review checklist

Verify these critical boundaries on every review:

- **Auth & Reverse Shares**:
  - `ReverseSharesController::createInvite()`: `invite_code` must only be generated for link-mode guest invites (`!$request->recipient_email`).
  - `AuthController::acceptReverseShareInvite()`: must reject `recipient_email !== null`, completed invites, and any user that is not active `is_guest`.
  - `AppReverseSharesController::accept()`: must use `AuthTokens::userFromGuestInviteToken()`.
  - `AuthTokens::issueRefreshToken()` and `ReverseShareInviteToken::issue()`: must call `Auth::factory()->emptyClaims()` after `Auth::claims([])` so `typ` claims never leak into subsequent tokens.
  - `JwtGuard::user()` and `AuthTokens::userFromToken()`: must enforce `$user->active` and `payloadIsAccessToken($payload)`.
  - `SelfRegistrationController` & `AppAuthController` verification endpoints: must require `AccountActivation::awaitingVerification($user)` and constant-time `hash_equals()`.
  - Admin password updates (`UsersController::update()`): must increment `token_version` and delete Sanctum tokens.
- **Media Processing & ImageMagick**:
  - Keep `docker/alpine/imagemagick-policy.xml` and `docker/dev/imagemagick-policy.xml` synchronized and copied to `/etc/ImageMagick-7/policy.xml`.
  - Default-deny coders/delegates/filters/modules (`MSL`, `URL`, `VIDEO`), indirect `@file` reads, pipes, stdin/stdout, and symlink following.
  - `AppBrandingController::convertSvgToPng()` uses the `rsvg:` prefix so built-in `librsvg` renders SVG logos/favicons while external delegates stay disabled.
  - `ThumbnailService`: EPUB covers allowlisted to raster extensions + `finfo` buffer check; reject text/markup/script MIME mismatches before calling `ffmpeg`/`convert`/`pdftoppm`/`Imagick`; quote explicit coder prefixes (`heic:`, `psd:`, `tiff:`) inside `escapeshellarg()`.
  - All `ffmpeg` calls must include `-nostdin -protocol_whitelist file`.
- **Twig / Email Templates**:
  - Verify `config/twigbridge.php` keeps dangerous Laravel extensions disabled and registers `[App\Twig\EmailTemplateSandbox::class, 'make']`.
- **SSRF & `tusd` Hooks**:
  - Notification channels must go through `AddressGuard` (DNS pinning via `CURLOPT_RESOLVE`, redirects off).
  - `tusd` must bind to `-host 127.0.0.1`, Caddy must drop external requests matching `(?i)tusd-hooks`, and `TusdHooksController` must verify `TUSD_HOOK_SECRET` with `hash_equals()`.
- **Container Startup & Caddy**:
  - Quote every `export VAR="$(cat ...)"` in both `start-container` scripts.
  - Keep `storage/app.key`, `storage/jwt.secret`, `.env`, and `.env.runtime` owned `root:erugo` with mode `0640`.
  - `SettingsController::write()` must sanitize `application_url` before writing `storage/cors.origin`.
  - Caddy must block `*.php` under `/storage|backgrounds|images/`.

### 4.4 Portable PHP 8.4 fallback (if Docker is unavailable)

If Docker is not reachable, resolve the latest Windows PHP 8.4 ZIP from `https://windows.php.net/downloads/releases/releases.json` (key `8.4`, prefer `nts-vs17-x64`), extract to `%TEMP%\opencode\php84`, create a `php.ini` with `openssl`, `mbstring`, `curl`, `fileinfo`, `zip`, `pdo_sqlite`, `sqlite3`, `intl`, `sodium`, and `memory_limit = 1G`, download Composer's `composer.phar`, and run every Composer command with `php.exe -c php.ini composer.phar ...`.

## 5. Upgrade sequence

Prefer focused Conventional Commits separated by concern:

1. Security code & container hardening fixes (if any)
2. Docker/base-image changes
3. Backend/Composer changes
4. Frontend/npm changes
5. Runbook/documentation updates

### 5.1 Docker/base images

Files:

- `docker/alpine/Dockerfile` (production, build context is repo root)
- `docker/dev/Dockerfile` (development, build context is `docker/dev`)
- `docker/alpine/imagemagick-policy.xml` and `docker/dev/imagemagick-policy.xml` (keep identical)

Before editing:

- Check current `alpine:<version>`, `node:<version>-alpine`, and `php:8.4-cli-alpine` tags exist.
- Check the pinned `tusd` release exists at `https://github.com/tus/tusd/releases`.
- Keep `ENV TUSD_VERSION` synchronized across both Dockerfiles.
- Keep the `php84 -r` minimum-version guard updated when bumping PHP security baselines.
- Alpine `community` packages (`php84`, `caddy`, `ffmpeg`, `imagemagick`, `exiftool`) are only supported until the next stable Alpine release; simulate `apk add` in the target Alpine tag before upgrading.
- Build and verify:
  ```cmd
  docker build -f docker/alpine/Dockerfile -t erugo-prod .
  ```
  If Docker is unavailable, report that clearly and do not claim the image was built.

### 5.2 Backend/Composer

Run updates with PHP 8.4 (Docker preferred; never `--ignore-platform-reqs` and never WSL PHP 8.5):

```cmd
composer update --no-scripts --with-all-dependencies --no-interaction
php artisan package:discover --ansi
composer validate --no-check-publish --no-interaction
composer audit --locked --no-interaction
```

Commit `composer.json` and `composer.lock` together.

### 5.3 Frontend/npm

```cmd
npm audit fix
npm audit --audit-level=low
npm run build
node tests/frontend/static-checks.mjs
node tests/frontend/translations.mjs
```

- Prefer `npm audit fix` without `--force`.
- Commit `package.json` (if modified) and `package-lock.json` together. Never commit `public/build/` or `node_modules/`.

## 6. Verification

### 6.1 PHPUnit (matching production Alpine 3.24 + PHP 8.4 + hardened ImageMagick policy)

Build a temporary test image with the extensions from `.github/workflows/tests.yml` (plus `sqlite3`, `iconv`, `xmlreader`, `pcntl`, `ffmpeg`, `imagemagick`, `librsvg`, `libheif`, `exiftool`, `poppler-utils`), mount `docker/alpine/imagemagick-policy.xml` to `/etc/ImageMagick-7/policy.xml:ro`, copy `.env.example` to `.env` inside the container only, and run:

```cmd
composer dump-autoload --no-interaction -q
php artisan package:discover --ansi -q
php artisan test --colors=never
```

If running on the host instead, create a temporary `.env` from `.env.example`, run `php artisan test --colors=never`, and delete `.env` afterwards.

### 6.2 ImageMagick policy verification

Inside the container with `imagemagick-policy.xml` mounted:

- Confirm `convert -background none -density 300 rsvg:/tmp/logo.svg -resize 64x64 /tmp/logo.png` exits `0`.
- Confirm `MSL`, `MSVG`, `HTTP`, and `LABEL`/`@file` reads fail with policy errors.

### 6.3 Package, frontend, and Docker checks

```cmd
composer validate --no-check-publish --no-interaction
composer audit --locked --no-interaction
npm audit --audit-level=low
npm run build
node tests/frontend/static-checks.mjs
node tests/frontend/translations.mjs
docker build -f docker/alpine/Dockerfile -t erugo-prod .
```

## 7. Known upgrade blockers and compatibility notes

- **Laravel Socialite 5.31+ (currently `5.33.0`)**: requires `phpseclib/phpseclib ^4.0`. `jumbojett/openid-connect-php 1.0.2` (latest release) still requires `phpseclib/phpseclib ^3.0.7`. Composer keeps Socialite at `5.30.0` with `phpseclib 3.0.59`. Re-check `jumbojett/openid-connect-php` before forcing Socialite forward.
- **Alpine 3.24 -> 3.25**: Alpine 3.25 was released on `2026-12-03` (so 3.24's community repo is exiting active support). All apk packages resolve on 3.25, though `php84-pecl-redis` is currently at `6.4.0_rc2-r0` (release candidate) and `ffmpeg` jumps to `9.1-r0`. Test thoroughly before upgrading.
- **Old transitive JWT dependency**: `namshi/jose 7.2.3` is still required by `jwt-auth` and dates from 2016. No current advisory; monitor `jwt-auth`.
- **Node**: Docker build stage uses Node 22 (maintenance LTS through ~April 2027). Node 24 is available as an optional LTS upgrade.
- **PHP**: Runtime is on PHP 8.4 (security-supported through December 2028).
- **Pint**: Never run Pint.

## 8. Skipped upgrades and risk assessment from 2026-12-19

| Skipped upgrade | Reason | Security assessment |
|---|---|---|
| `laravel/socialite 5.33.0` | `phpseclib ^4` conflicts with `jumbojett/openid-connect-php 1.0.2` | `5.30.0` + `phpseclib 3.0.59` has 0 Composer/OSV advisories |
| `intervention/image 4.4.3` | Major API change | `3.11.10` has 0 advisories |
| `phpunit/phpunit 13.5.4` | Major dev test-framework upgrade | Dev-only; `12.5.50` has 0 advisories |
| `vite 8.4.4` / `@vitejs/plugin-vue 6.1.1` / `laravel-vite-plugin 3` | Major build-toolchain upgrade | `vite 6.4.6` patched; 0 npm advisories |
| `@tolgee/vue 7.4.1`, `lucide-vue-next 1.0.0`, `vue-toastification 1.7.14` | Non-security frontend majors | 0 npm advisories |
| Alpine `3.25` | Contains `php84-pecl-redis 6.4.0_rc2-r0` (RC) and `ffmpeg 9.1-r0`; discuss/test before bumping | `php84` is already `8.4.29-r0` on both 3.24 and 3.25; plan upgrade once RC clears |
| Node `24` | Node 22 remains supported LTS | Build-stage only; no security gap |

## 9. Final checklist

- [ ] `git status` reviewed; only intended files staged
- [ ] Backend `composer.json` + `composer.lock` committed together (if changed)
- [ ] Frontend `package.json` (if changed) + `package-lock.json` committed together
- [ ] `ENV TUSD_VERSION` and `imagemagick-policy.xml` synchronized across production and dev Dockerfiles
- [ ] `composer validate` and `composer audit --locked` clean
- [ ] `npm audit --audit-level=low` clean
- [ ] `npm run build`, `static-checks.mjs`, and `translations.mjs` pass
- [ ] PHPUnit passes with hardened `imagemagick-policy.xml` (no `.env` left in workspace)
- [ ] ImageMagick policy smoke test (`rsvg:` works; `MSL`/`MSVG`/`HTTP`/`LABEL` blocked) passed
- [ ] Docker build status reported accurately
- [ ] Skipped majors documented with reasons and OSV assessment
- [ ] Commits use the required `Megabyte` identity and Conventional Commit messages

## 10. Production deployment

After everything is done, tell the user to run the following commands on the production host:

```cmd
git pull
sudo docker compose -f /volume2/docker/lib/erugo/docker-compose.yaml build --no-cache --pull erugo
sudo docker compose -f /volume2/docker/lib/erugo/docker-compose.yaml pull tunnel
sudo docker compose -f /volume2/docker/lib/erugo/docker-compose.yaml up -d --force-recreate
sudo docker compose -f /volume2/docker/lib/erugo/docker-compose.yaml logs --tail=50 --follow erugo
```
