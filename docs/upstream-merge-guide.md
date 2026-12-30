# Upstream Erugo Merge Guide

Use this document to bootstrap future sessions when merging newer releases of [`ErugoOSS/Erugo`](https://github.com/ErugoOSS/Erugo) into this fork while keeping all fork customizations intact.

---

## 1. Quick-Start Prompt (Copy-Paste for a New Session)

Start a new session with `/plan` (add `/grill-me` if upstream has diverged significantly) and paste the prompt below, replacing `<TARGET_TAG>`:

```markdown
/plan Merge the latest upstream Erugo release `<TARGET_TAG>` from https://github.com/ErugoOSS/Erugo (remote `source`) into my fork while keeping all fork features and favoring fork behavior on hard conflicts.

Before doing anything:
1. Read `docs/upstream-merge-guide.md` and `FORK_CHANGELOG.md` in full.
2. Check current branch state, remotes, and last merged upstream tag (`git describe --tags --abbrev=0 --match "v*" HEAD` and `git log --merges -n 5 --oneline`).
3. Fetch upstream tags (`git fetch source --tags`) and inspect changes between the last merged upstream tag and `<TARGET_TAG>`.
4. Present a conflict/impact plan before editing if upstream made architectural, runtime, security, or reverse-share/upload changes.

Git & commit rules:
- Work on a dedicated branch off `main` (e.g. `merge_upstream_<TARGET_TAG>`).
- Do NOT push or open a GitHub PR.
- Merge `<TARGET_TAG>` with a real 2-parent merge commit (never squash/rebase upstream history away).
- Slice follow-up changes into clean Conventional Commits (`<type>(<scope>): <subject>`).
- Every commit you create MUST use BOTH author and committer identity:
  - Name: `Megabyte`
  - Email: `314449470+mrpetavibe@users.noreply.github.com`
  - Pass `-c user.name="Megabyte" -c user.email="314449470+mrpetavibe@users.noreply.github.com"` directly on every `git commit` command. Do NOT change repo or global git config.
- Do NOT add a `Co-authored-by` trailer unless explicitly requested.
- Finish with a dedicated `docs:` commit updating `FORK_CHANGELOG.md` (and `docs/upstream-merge-guide.md` if baseline or invariants changed).

Verification required before finishing:
- Regenerate lockfiles (`composer.lock`, `package-lock.json`) if manifests changed.
- Run full PHPUnit suite in Docker (`erugo-merge-test`), expecting exit 0 and 0 failures.
- Build the production image (`docker/alpine/Dockerfile`), expecting exit 0.
- Run `node tests/frontend/translations.mjs`, `node tests/frontend/static-checks.mjs`, and `npm run build`.
- Audit `git status`, `git log --first-parent` identities, zero `Co-authored-by` trailers, and `git merge-base --is-ancestor <TARGET_TAG> HEAD`.
```

---

## 2. Last Merged Upstream Baseline & Git Strategy

- **Last merged upstream release:** `v0.5.1` (`7690642`)
- **Two-parent merge commit:** `2685666` (`chore(merge): merge upstream Erugo v0.5.1`)
- **Remotes:**
  - `origin`: your fork (`mrpetabyte/Erugo.git`)
  - `source`: upstream (`https://github.com/ErugoOSS/Erugo.git`)
- Always verify the current baseline at the start of a new session:
  ```powershell
  git fetch source --tags
  git log --merges -n 5 --oneline
  git describe --tags --abbrev=0 --match "v*" HEAD
  ```

### PR Merge Strategy (Critical)
- Open **one PR** from the merge branch into `main`.
- Always merge the PR on GitHub using **"Create a merge commit"** — **never** "Squash and merge". A normal merge commit preserves ancestry to `<TARGET_TAG>` so future merges start cleanly from the latest release instead of re-conflicting on older commits.

### Recommended Commit Slicing
1. `chore(merge): merge upstream Erugo <TARGET_TAG>` — 2-parent merge commit with conflicts resolved.
2. `build(deps): regenerate composer and npm lockfiles for <TARGET_TAG>` — only if `composer.json` or `package.json` changed.
3. Focused per-area commits (only when porting/fixing is needed): e.g. `feat(reverse-shares): ...`, `feat(auth): ...`, `feat(uploader): ...`, `feat(downloader): ...`, `feat(i18n): ...`, `fix(...): ...`.
4. `test: adapt test suite for <TARGET_TAG> and fork behavior` — keep `tests/Feature/ForkFeaturesTest.php` and upstream adaptations green.
5. `docs: update FORK_CHANGELOG for <TARGET_TAG> merge` (and update Section 2 of this guide with the new baseline tag and merge commit hash).

---

## 3. AI Commit Identity & Rules

Every commit created by an AI agent must use the following identity for **both author and committer**:

- **Name:** `Megabyte`
- **Email:** `314449470+mrpetavibe@users.noreply.github.com`

Rules:
- Never modify repository or global Git config.
- Pass overrides directly on the actual `git commit` command:
  ```powershell
  git -c user.name="Megabyte" -c user.email="314449470+mrpetavibe@users.noreply.github.com" commit -m "<type>(<scope>): <subject>"
  ```
- Re-author/re-commit after any rebase (since rebase resets committer to the repo default).
- When rewriting commits with unpushed children, stash unrelated working-tree changes first (`git stash`), rewrite, then `git stash pop`.
- Use **Conventional Commits** (`<type>(<scope>): <subject>`).
- Do **not** include a `Co-authored-by` trailer unless explicitly requested.
- Do **not** change Git identity for commits created manually by the user.
- Do **not** push or create a PR automatically.

---

## 4. Fork Invariants & Expected Conflict Hotspots

Even if few new fork changes are added going forward, these areas diverge intentionally from upstream and should be preserved during every merge:

### Reverse Shares & Guest Lifecycle
- **Key paths:** `app/Http/Controllers/ReverseSharesController.php`, `app/Http/Controllers/AuthController.php`, `app/Http/Controllers/UploadsController.php`, `app/Models/Share.php`, `app/Models/ReverseShareInvite.php`, `app/Jobs/maintainDb.php`, `resources/js/api.js`, `resources/js/components/reverseInvite.vue`, `resources/js/components/thankGuestForUpload.vue`
- **Invariants to preserve:**
  - Multi-use **link-only** invites (`invite_code` + required `label`, 14-day expiry).
  - **Email** invites strictly target **existing registered users** (reject unrecognized addresses with HTTP `422`).
  - Guest sessions use a **48-hour rolling refresh cookie**.
  - Guest share names follow `<label> – <guest name>`.
  - Guests stay logged in after uploading ("Upload More Files" / "Done") without exposing account/password controls.
  - `maintainDb` cleans up expired unused invites/guests by invite lifecycle (keeping guests alive while they own a live share).
  - `resources/js/api.js` uses `POST /api/reverse-shares/accept` and `AuthController::acceptReverseShareInvite` passes `TwoFactor::VIA_REFRESH` so guest link invites bypass 2FA.
  - `reverseInvite.vue` stays integrated with upstream's `SlideUpSheet` and `BusyButton`.

### Auth, Splash Screen & Security
- **Key paths:** `app/Providers/AppServiceProvider.php`, `app/Http/Controllers/AuthController.php`, `app/Http/Controllers/SettingsController.php`, `resources/views/app.blade.php`, `resources/js/store.js`, `resources/js/App.vue`, `resources/js/components/auth.vue`
- **Invariants to preserve:**
  - Tightened named rate limiters in `AppServiceProvider.php` (`auth-login`, `auth-forgot-password`, `auth-resend-verification`, `auth-register`, `auth-verify-email`).
  - Cookie `Secure` flag uses `request()->isSecure()` (both `AuthController` and `ExternalAuthController`).
  - Default web session lifetimes: **30-day** `refresh_token` cookie (`jwt.refresh_token_ttl.web`) and **24-hour** access token (`jwt.ttl = 1440`). Guest reverse-share sessions stay at 48 hours.
  - `AuthTokens::payloadIsRefreshToken()` legacy fallback includes `+ 300`s leeway for `iat`/`exp` clock ticks.
  - Admin-disabled accounts return generic `401` on login; valid-password unverified accounts keep the `EMAIL_NOT_VERIFIED` redirect.
  - `fetchWithAuth` must never log users out on HTTP `403`.
  - Keep upstream security hardening (`SettingAccess` allowlist, `erugo-jwt` `token_version`, `TUSD_HOOK_SECRET`, `trusted_proxies`, `Haikunator::shareId()`).
  - Full-screen branded splash loading screen (prevents UI/login flash before auth completes) and `post_login_redirect` flow.

### Uploads, Tusd Hooks & Downloads
- **Key paths:** `app/Http/Controllers/TusdHooksController.php`, `app/Http/Controllers/UploadsController.php`, `app/Services/ShareDownloads.php`, `routes/web.php`, `resources/js/components/uploader.vue`, `resources/js/components/ExpiryPicker.vue`, `resources/js/components/downloader.vue`
- **Invariants to preserve:**
  - **`TusdHooksController`:** Keep upstream's `status = 'partial'` tracking in `postCreate`, `partialUploadsBelongTo` IDOR check, `deletePartialUploads` in `postFinish`, `TUSD_HOOK_SECRET` check, deferred-length handling, and NUL-byte-first path sanitization **combined with** fork's HTTP `200` `RejectUpload` JSON envelope, full `filesize` check on partial uploads, and non-destructive quota rejection.
  - **`UploadsController`:** Keep `upload_batch_id` idempotency and capped retry backoff (`min(1000, 100 * pow(2, $attempt))` ms; `2` retries in unit tests).
  - **Uploader UX:** Screen Wake Lock during uploads, extended mobile retry/backoff, sliding-window speed + EMA ETA, guest inline name and label/progress headers, hidden guest password toggle, disabled dropzone click, and minimum expiry `1` (`ExpiryPicker` blur clamp).
  - **Downloader UX:** `?directdl=1` direct download, `Str::ascii()` ZIP filename fallback in `ShareDownloads.php`, `FolderOpen` icon, Login button + `post_login_redirect` on missing shares, and `isDark` on every view route in `routes/web.php`.

### Translations (EN/DE Policy)
- **Key paths:** `resources/js/lib/languages.js`, `resources/js/i18n/en.json`, `resources/js/i18n/de.json`, `tests/frontend/translations.mjs`
- **Invariants to preserve:**
  - Only **English (`en`)** and **German (`de`)** are active in `resources/js/lib/languages.js`.
  - Merge `en.json` and `de.json` carefully (3-way merge when large) to retain fork keys and German phrasing refinements.
  - Accept upstream's untouched `fr.json`, `it.json`, `nl.json`, `pt.json`, `pt-BR.json`.
  - Keep `tests/frontend/translations.mjs` checking only active `languages` files on disk plus English fallback for unsupported locales.

### Docker, Caddy & Repo Hygiene
- **Key paths:** `docker/alpine/Dockerfile`, `docker/dev/Dockerfile`, `docker/alpine/Caddyfile`, `docker-compose.yml`, `.gitignore`, `.github/workflows/`
- **Invariants to preserve:**
  - Keep `TARGETARCH` fallback, Node 22 build stage, `imagemagick-policy.xml`, PHP `>= 8.4.29` (`8.4.28` temporary arm64 floor) check, and read-only `root:erugo` webroot (writable `bootstrap/cache`) in Dockerfiles.
  - Keep `X-Frame-Options` omitted in `docker/alpine/Caddyfile`, `/files/*` gzip exclusion, `/files/*` single-hex-segment guard (`^/files/[0-9a-fA-F]*/?$`) proxied to `127.0.0.1:8080` without raw `header_up X-Forwarded-*` overrides (so Caddy honors `trusted_proxies`), and `@uploaded_php` 404 block in `Caddyfile`.
  - Keep `VITE_DEV_HOST: '${VITE_DEV_HOST:-localhost}'` in `docker-compose.yml`.
  - Keep `docker-compose-prod.yml` deleted and gitignored.
  - Review any newly added or changed files in `.github/workflows/` (upstream added `tests.yml`, `release.yml`, `discord-release.yml` in `v0.5.0`).

### Adapted Test Suite
- Fork-specific coverage lives in `tests/Feature/ForkFeaturesTest.php`.
- Upstream tests intentionally adapted for fork contracts (check these first if they fail on future merges):
  - `AccountActivationTest.php`, `ApiTokensTest.php`, `AuthRateLimitTest.php`, `EmailCaseInsensitivityTest.php`, `GuestShareRaceTest.php`, `NotificationEventsTest.php`, `ReverseShareInviteRetryTest.php`, `RouteBackTest.php`, `SecurityFollowupsTest.php`, `ShareAndInviteRulesTest.php`, `TusdHooksControllerTest.php`, `TusdParallelUploadTest.php`, `UploadLimitsTest.php`.

---

## 5. Verification Playbook (Windows PowerShell 5.1 + Docker)

> **Shell note:** Windows PowerShell 5.1 does **not** support `&&` or `||`. Chain commands with `;` and check `$LASTEXITCODE`. PHP/Composer are run via Docker because they may not be installed natively on the host.

### 1. Dev Image & Lockfiles (when `composer.json` / `package.json` / Dockerfile changed)
```powershell
docker build -f docker/dev/Dockerfile -t erugo-merge-test .
docker run --rm --entrypoint composer -v "${PWD}:/var/www/html" -w /var/www/html erugo-merge-test update --no-interaction --no-scripts --prefer-dist
npm install --no-audit --no-fund
```

### 2. Full PHPUnit Test Suite (in Docker)
```powershell
docker run --rm --entrypoint php -v "${PWD}:/var/www/html" -w /var/www/html erugo-merge-test artisan test --compact
```
- Expect exit code `0` and **0 failures**.
- Note: warnings mentioning `file_get_contents(/var/www/html/.env)` are benign when no `.env` exists in the worktree.

### 3. Production Alpine Docker Build
```powershell
docker build -f docker/alpine/Dockerfile -t erugo-fork:test .
```
- Expect exit code `0` across all build stages.

### 4. Frontend Checks & Production Build
```powershell
node tests/frontend/translations.mjs; Write-Output "translations exit:$LASTEXITCODE"
node tests/frontend/static-checks.mjs; Write-Output "static-checks exit:$LASTEXITCODE"
npm run build; Write-Output "build exit:$LASTEXITCODE"
```
- Expect exit code `0` for all three.

### 5. Git Hygiene, Identity & Ancestry Audit
Replace `<BASE_COMMIT>` with the fork commit right before the merge commit and `<TARGET_TAG>` with the merged upstream release tag:
```powershell
git status
git log --first-parent --format="%h | %an <%ae> | %cn <%ce> | %s" <BASE_COMMIT>..HEAD
git log --first-parent --format="%B" <BASE_COMMIT>..HEAD | Select-String -Pattern "Co-authored-by"
git merge-base --is-ancestor <TARGET_TAG> HEAD; Write-Output "ancestry exit:$LASTEXITCODE"
```
- Expect clean working tree, every commit authored & committed by `Megabyte <314449470+mrpetavibe@users.noreply.github.com>`, Conventional Commits messages, no `Co-authored-by` lines, and `ancestry exit:0`.
