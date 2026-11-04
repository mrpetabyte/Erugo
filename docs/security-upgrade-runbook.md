# Security Review and Dependency Upgrade Runbook

Use this document when asked to perform a security review and dependency upgrade for Erugo. It captures the environment quirks, the exact commands that worked, the current baseline, and the known upgrade blockers so another agent can repeat the process without rediscovering them.

Last completed review: **2026-11-04**

## 1. Ground rules

- **Do not run Laravel Pint.** `vendor/bin/pint` is forbidden by `AGENTS.md`, including as a formatting or verification step. Preserve existing formatting and make only targeted manual edits.
- **Do not assume Docker is available.** The Docker daemon was unavailable during the last review. Verify with `docker version`; if it fails, validate upstream tags/packages instead and report that the image was not built.
- **Do not assume PHP or Composer are installed.** Neither was available on the Windows host. Use the portable PHP 8.3 procedure below.
- **Do not commit unless the user explicitly asks.** If asked, use the mandated Git identity:
  - Name: `Megabyte`
  - Email: `314449470+mrpetavibe@users.noreply.github.com`
  - Apply it directly on the commit command, for example:
    ```cmd
    git -c user.name="Megabyte" -c user.email="314449470+mrpetavibe@users.noreply.github.com" commit -m "chore(deps): ..."
    ```
- **Never commit `AGENTS.md` or `prod_logs/`.** They are intentionally untracked.
- **Only stage intended files.** Inspect `git status`, `git diff`, and `git diff --cached` before committing.
- **Use Conventional Commits**, for example:
  - `build(docker): upgrade to Node 22, Alpine 3.24, and tusd 2.10.1`
  - `chore(deps): upgrade Laravel to 12.71 and backend packages`
  - `fix(deps): patch frontend security advisories`
- **Production Docker is not reachable from this workspace.** Only the development container is intended to be usable here, and even that was unavailable. Do not reference production containers, logs, or volumes.

## 2. Environment

- Repository: `C:\Coding\Erugo`
- Shell: `cmd.exe` on Windows
- Host Node: `v24.22.2`
- Host npm: `11.21.1`
- Production runtime: PHP 8.3, Node 22, Alpine 3.24, Caddy, tusd, Supervisor
- Backend package manager: Composer
- Frontend package manager: npm
- Tests: PHPUnit, using in-memory SQLite and a testing `APP_KEY` from `phpunit.xml`
- WSL is available but its Ubuntu image only has PHP 8.5. **Do not use WSL PHP for Composer resolution**: Composer would resolve packages for PHP 8.5 and could select versions incompatible with the Docker runtime. Use portable PHP 8.3 instead.

## 3. Baseline after the 2026-11-04 review

Commits created during the review:

| Commit | Purpose |
|---|---|
| `4f718a1` | Node 22, Alpine 3.24, tusd 2.10.1 |
| `c885827` | Laravel 12.71 + backend dependency stack |
| `f4ce832` | Frontend security patches |

Key versions at that point:

- Docker:
  - `node:22-alpine`
  - `alpine:3.24`
  - `php83` packages from Alpine community
  - `tusd 2.10.1`
- Backend:
  - `laravel/framework 12.71.0`
  - `twig/twig 3.30.0`
  - `guzzlehttp/guzzle 7.16.1`
  - `guzzlehttp/psr7 2.13.2`
  - `league/commonmark 2.10.7`
  - `league/flysystem 3.36.0`
  - `phpseclib/phpseclib 3.0.58`
  - `web-auth/webauthn-lib 5.3.12`
  - `psy/psysh 0.12.24`
  - `phpunit/phpunit 11.5.57`
  - `symfony/* 7.4.22`
  - `firebase/php-jwt 7.2.1`
  - `rcrowe/twigbridge 0.14.8`
  - `fedeisas/laravel-mail-css-inliner 6.0.0`
  - `kovah/laravel-socialite-oidc 0.8.0`
  - `php-open-source-saver/jwt-auth 2.9.3`
- Frontend:
  - `vue 3.5.44`
  - `dompurify 3.4.17`
  - `vite 6.4.5`
- Audit state after the review:
  - `composer audit`: no advisories
  - `npm audit`: 0 vulnerabilities
  - PHPUnit: 32 tests passed, 166 assertions

These versions are a baseline, not a ceiling. Always re-run the audit before upgrading.

## 4. Review workflow

### 4.1 Inspect the repository

```cmd
git status --short
git log --oneline -10
git diff
git diff --cached
```

Confirm that `AGENTS.md` and `prod_logs/` are untracked and leave them alone.

### 4.2 Install the portable PHP 8.3 toolchain

The last review used PHP `8.3.36` and Composer `2.11.1` from temporary folders. Any current PHP 8.3 patch release is fine.

1. Resolve the latest PHP 8.3 Windows ZIP from:
   `https://windows.php.net/downloads/releases/releases.json`

   The JSON key is `8.3`; use the `nts-vs16-x64` entry's `zip.path` when available, or `ts-vs16-x64` if that is what the current release provides. Example helper:

   ```cmd
   node -e "fetch('https://windows.php.net/downloads/releases/releases.json').then(r=>r.json()).then(j=>{const a=j['8.3'];const k=Object.keys(a).find(k=>k.includes('x64')&&a[k].zip);console.log(a[k].zip.path)})"
   ```

2. Download and extract it:

   ```cmd
   if not exist "%TEMP%\opencode\php83" mkdir "%TEMP%\opencode\php83"
   curl -L -o "%TEMP%\opencode\php83.zip" "https://windows.php.net/downloads/releases/<FILE-FROM-STEP-1>"
   tar -xf "%TEMP%\opencode\php83.zip" -C "%TEMP%\opencode\php83"
   ```

3. Create `%TEMP%\opencode\php83\php.ini` with an absolute `extension_dir` for the extracted folder:

   ```ini
   extension_dir = "C:\Users\svenr\AppData\Local\Temp\opencode\php83\ext"
   extension=openssl
   extension=mbstring
   extension=curl
   extension=fileinfo
   extension=zip
   extension=pdo_sqlite
   extension=sqlite3
   extension=intl
   extension=sodium
   memory_limit = 1G
   ```

   Adjust the path if the extraction location differs. `dom`, `xml`, `tokenizer`, `ctype`, and `json` are built into the Windows PHP 8.3 build.

4. Download Composer:

   ```cmd
   curl -L -o "%TEMP%\opencode\composer.phar" "https://getcomposer.org/download/latest-stable/composer.phar"
   "%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" --version
   ```

Use the full `php.exe -c php.ini composer.phar ...` form for every Composer command below.

### 4.3 Audit current dependencies

```cmd
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" audit --locked --no-interaction
npm audit --audit-level=low
```

Also compare installed versions with available updates:

```cmd
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" outdated --direct --no-interaction
npm outdated
```

Classify findings:

- **Runtime**: affects the served app, API, mail, auth, uploads, or browser UI.
- **Build/dev**: affects Vite, test tooling, formatters, or local development only. Still fix when easy, but lower priority.
- **Skipped major**: document why and check the target version against OSV before accepting the risk.

### 4.4 Check target versions for advisories

Use the package managers first. For versions that are not installed yet, query OSV:

```cmd
node -e "fetch('https://api.osv.dev/v1/querybatch',{method:'POST',headers:{'content-type':'application/json'},body:JSON.stringify({queries:[{package:{ecosystem:'Packagist',name:'laravel/framework'},version:'13.40.0'},{package:{ecosystem:'npm',name:'vite'},version:'8.3.5'}]})}).then(r=>r.json()).then(j=>console.log(JSON.stringify(j,null,2)))"
```

Do not assume that a newer major fixes a vulnerability. Check release notes and the advisory feed.

## 5. Upgrade sequence

Prefer **2-3 focused commits**, in this order:

1. Docker/base-image changes
2. Backend/Composer changes
3. Frontend/npm changes

### 5.1 Docker/base images

Files:

- `docker/alpine/Dockerfile` (production, build context is repo root)
- `docker/dev/Dockerfile` (development, build context is `docker/dev`)

Before editing:

- Check the current `alpine:<version>` and `node:<version>-alpine` tags exist.
- Check the pinned `tusd` release exists.
- For Alpine, verify every `apk` package still exists in `main`/`community` for the target release, especially:
  `php83`, `php83-*` extensions, `caddy`, `ffmpeg`, `supervisor`, `cronie`, `su-exec`.
- The production Dockerfile needs the community repository line **active** for `php83`:
  ```dockerfile
  RUN echo "http://dl-cdn.alpinelinux.org/alpine/v3.24/community" >> /etc/apk/repositories
  ```
  It was commented out in the working tree before the last review; leaving it commented makes `apk add php83` fail. Keep it active.
- The build stage uses `php:8.3-cli-alpine`, which is independent of the Alpine community repository.
- Update `ENV TUSD_VERSION` in both Dockerfiles together.
- Alpine community packages are only fully supported until the next stable Alpine release. After moving to 3.24, expect to move to 3.25 when it becomes stable, or consider an official `php:8.3-fpm-alpine` base for longer PHP patch coverage.
- If Docker becomes available, build both images:
  ```cmd
  docker compose build
  docker build -f docker/alpine/Dockerfile -t erugo-prod .
  ```
  If Docker is unavailable, verify tags and package availability via the Docker Hub API, GitHub releases, and `pkgs.alpinelinux.org`, and state that the image was not built.

### 5.2 Backend/Composer

Edit `composer.json`, then update:

```cmd
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" update --no-scripts --with-all-dependencies --no-interaction
```

Why `--no-scripts`: it avoids package-discovery and asset-publish side effects during the update. Afterwards run:

```cmd
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" artisan package:discover --ansi
```

Then verify:

```cmd
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" validate --no-check-publish --no-interaction
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" audit --locked --no-interaction
```

Important:

- Do **not** use `--ignore-platform-reqs`. Resolve with PHP 8.3 so the lock file matches the Docker runtime.
- Do **not** run `composer update` from WSL PHP 8.5.
- `composer update` rewrites `composer.lock`; commit it with `composer.json`.
- If Composer resolves a dev tool that requires a newer PHP than the declared platform, decide explicitly whether to bump `config.platform`/the `php` constraint or pin the tool.

### 5.3 Frontend/npm

Update direct vulnerable packages, then apply compatible transitive fixes:

```cmd
npm install dompurify@^3.4.17 vue@^3.5.44 vite@^6.4.5
npm audit fix
npm audit --audit-level=low
npm run build
```

Notes:

- `npm audit fix` without `--force` is preferred. Do not force major upgrades just to clear an audit.
- `npm update` can refresh transitive packages within their existing ranges.
- Vite advisories are usually dev-server/build-time, not production runtime, but still fix them when a patched minor is available.
- Commit `package.json` and `package-lock.json` together.
- `public/build/` is not committed; rebuild it only for local verification.

## 6. Verification

### 6.1 Tests

The repository intentionally has no committed `.env`. Tests need one temporarily, and it must be deleted afterwards.

```cmd
copy /Y .env.example .env
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" artisan test --colors=never
del /Q .env
```

Expected baseline: **32 tests, 166 assertions**, including `SharesControllerSecurityTest` and `UploadsControllerSecurityTest`.

If `.env` is missing, PHPUnit reports warnings from `file_get_contents(C:\Coding\Erugo\.env)`; those are environmental, but create the temporary `.env` for a clean run.

### 6.2 Package and build checks

```cmd
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" validate --no-check-publish --no-interaction
"%TEMP%\opencode\php83\php.exe" -c "%TEMP%\opencode\php83\php.ini" "%TEMP%\opencode\composer.phar" audit --locked --no-interaction
npm audit --audit-level=low
npm run build
```

### 6.3 Docker

If Docker is available:

```cmd
docker compose build
docker build -f docker/alpine/Dockerfile -t erugo-prod .
```

If Docker is unavailable, report that clearly. Do not claim the image was built.

## 7. Known upgrade blockers and compatibility notes

Check these again before attempting the next major upgrade:

- **Laravel 13**: blocked at the last review by `php-open-source-saver/jwt-auth 2.9.3`, which only supports `illuminate/* ^10|^11|^12`. Laravel 12.71 remains security-supported until roughly February 2027. Re-check the latest `jwt-auth` before trying Laravel 13.
- **Laravel Socialite 5.31+**: requires `phpseclib/phpseclib ^4.0`. The app also uses `jumbojett/openid-connect-php`, which requires `phpseclib ^3.0.7`. Composer therefore kept Socialite at 5.30.0 with phpseclib 3.0.58. Check whether `jumbojett` supports phpseclib 4 before forcing Socialite forward.
- **TwigBridge**: use `rcrowe/twigbridge >= 0.14.8` for Laravel 12/13 and Twig `~3.21`. Older versions only support Laravel 9-11.
- **Mail CSS inliner**: use `fedeisas/laravel-mail-css-inliner ^6.0` for Laravel 12/13.
- **Socialite OIDC**: use `kovah/laravel-socialite-oidc ^0.8` for Laravel 12/13 and `firebase/php-jwt ^7`.
- **Pint**: `laravel/pint 1.32.1` requires PHP `^8.3`, while `composer.json` still declares `php ^8.2`. The Docker runtime is PHP 8.3, so this is not a production issue. If bare-metal PHP 8.2 development must remain supported, pin Pint to `<=1.30.4` or bump the PHP constraint. Never run Pint.
- **Alpine community support**: `php83` lives in `community`, not `main`. Community packages are fully supported until the next stable Alpine release. Plan the next Alpine upgrade rather than staying on an aging branch indefinitely.
- **tusd**: keep the version pin in both Dockerfiles synchronized. Verify the GitHub release exists before bumping.
- **Node**: Node 22 is maintenance LTS through about April 2027. Node 24 is the next LTS upgrade, not an immediate security requirement.
- **PHP**: PHP 8.3 is in security-only support through December 2027. PHP 8.4/8.5 are optional platform upgrades.
- **Old transitive JWT dependency**: `namshi/jose 7.2.3` is still required by `jwt-auth` and dates from 2016. It has no current advisory, but monitor `jwt-auth` for a release that removes it.

## 8. Skipped upgrades and risk assessment from 2026-11-04

The target versions below returned no advisories from OSV. They were skipped for compatibility or because they are non-security majors, not because of known vulnerabilities.

| Skipped upgrade | Reason | Security assessment |
|---|---|---|
| `laravel/framework 13.40` | `jwt-auth 2.9.3` only supports Laravel <= 12 | No OSV advisories; Laravel 12.71 is patched and supported until early 2027 |
| `laravel/socialite 5.31` | `phpseclib ^4` conflicts with `jumbojett/openid-connect-php` | 5.30 + phpseclib 3.0.58 has no known advisories |
| `laravel/tinker 3` | Major REPL upgrade, no security need | Dev-only; no advisories |
| `phpunit/phpunit 12` | Major test-framework upgrade; 11.5.57 is patched | Dev-only; no advisories |
| `intervention/image 4` | Major API change; 3.11.10 is clean | No advisories |
| `vite 8` / `@vitejs/plugin-vue 6` / `laravel-vite-plugin 3` | Major build-toolchain upgrade; 6.4.5 has current fixes | OSV-clean; Vite exposure is dev/build-time |
| `@tolgee/vue 7`, `lucide-vue-next 1`, `vue-toastification 1.7` | Non-security frontend majors | OSV-clean |
| Node 24 | Node 22 remains supported | No current security gap |
| PHP 8.4/8.5 | PHP 8.3 remains security-supported | No current security gap |

## 9. Final checklist

- [ ] `git status` reviewed; only intended files staged
- [ ] `AGENTS.md` and `prod_logs/` untouched
- [ ] Backend `composer.json` + `composer.lock` committed together
- [ ] Frontend `package.json` + `package-lock.json` committed together
- [ ] Dockerfile versions synchronized across production and dev
- [ ] Production community-repository line active for `php83`
- [ ] `composer validate` passes
- [ ] `composer audit` clean
- [ ] `npm audit` clean
- [ ] `npm run build` passes
- [ ] PHPUnit passes with temporary `.env` removed afterwards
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