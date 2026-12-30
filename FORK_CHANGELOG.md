# FORK Changelog

> **Translation policy of this fork:** Only **English and German** are actively maintained and offered in the UI. The language selector has been reduced to these two languages, and the other locale files (`fr`, `it`, `nl`, `pt`, `pt-BR`) still exist but are no longer updated when UI strings change.

## Relaxed Session Lifetimes & Trusted-User Hardening (`fix/relax-ux-security-constraints`)
- **Auth & session UX fixes (`3c81599`)**:
  - Extended default web session lifetimes to a **30-day** `refresh_token` cookie (matching the mobile app) and **24-hour** access token (`JWT_TTL=1440`); guest reverse-share sessions remain at 48 hours
  - Added 300s clock-tick leeway to `AuthTokens::payloadIsRefreshToken()` legacy fallback heuristic so a 1s `iat`/`exp` boundary tick can never reject a valid access token (explicit `typ=refresh` and `typ=guest` tokens remain rejected)
  - Allowed `SharesController::checkShareAccess()` to fall back to `Auth::user()` (Bearer token) when the `refresh_token` cookie is absent or unusable
  - Issued a fresh `refresh_token` cookie when an admin updates their own password via `PUT /api/users/{id}`, preventing self-lockout
  - Changed `ExternalAuthController::createAuthCookieAndRedirect()` cookie `Secure` flag from hardcoded `true` to `request()->isSecure()` to match `AuthController`
- **Reverted overly restrictive trusted-user hardening (`20f016d`)** (all outsider-attack, RCE, account-takeover, ImageMagick/FFmpeg, and `v0.5.1` fixes remain intact):
  - Removed cumulative `partial` upload byte cap in `TusdHooksController::preCreate()`
  - Omitted `X-Frame-Options` in `docker/alpine/Caddyfile` again (restoring iframe/dashboard embedding)
  - Removed `email_unconfirmed` block on liveshare email invites (`LivesharesController` / `AppLivesharesController`)
  - Restored suffix `Range` (`bytes=-N`) handling in `DownloadResume::rangeStart()`
  - Allowed admins to edit `layout.twig` again in `EmailTemplatesController::update()`

## Upstream `v0.5.1` Merge & Security Hardening
- Merged upstream `ErugoOSS/Erugo` `v0.5.1` (`7690642`, merge commit `2685666`) with a 2-parent merge commit while preserving all fork invariants
- **Upstream security fixes adopted (`GHSA-7qj9-p3w3-75fv`, CVSS 9.9)**: Bundle extraction moved out of `tusd`'s upload folder into `storage/app/bundles` (`UploadSession::bundleExtractPath()` + two-folder `maintainDb` sweep while keeping fork's `cleanupGuestUsers()`), Caddy `/files/*` restricted to single hex upload IDs (`^/files/[0-9a-fA-F]*/?$`) proxied to `127.0.0.1:8080`, `tusd -host 127.0.0.1`, and PHP `>= 8.4.29` (`8.4.28` temporary arm64 floor) build check in `docker/alpine/Dockerfile`
- **Security review hardening**:
  - Auth & reverse shares (`ad1c60e`): Prevented reverse-share invite account takeover & 2FA bypass, blocked deactivated-account self-reactivation, fixed `jwt-auth` `Factory::$claims` leak, rejected refresh/guest tokens as access tokens, enforced `$user->active`, revoked sessions/tokens on admin password updates, and added `reverse-share-accept` rate limiting
  - Media & container startup (`644aa60`): Default-deny ImageMagick `policy.xml` (using `rsvg:` for admin SVG conversion), EPUB/MIME validation in `ThumbnailService`, FFmpeg `-nostdin -protocol_whitelist file`, quoted `start-container` exports + `0640` secret permissions, sanitized `storage/cors.origin`, `@uploaded_php` 404 block in Caddy, and `tusd -host 127.0.0.1`
  - Frontend dependencies (`837fbe7`): Patched 5 npm advisories (4 High, 1 Moderate) via `npm audit fix`
  - Additional hardening (`8615aac`): Cumulative `partial` upload byte cap, blocked `layout.twig` edits, cleared `$_SESSION['oidc_linking_data']` after read and enforced active/unlinked checks on external auth linking, liveshare invite/filename hardening, rejected suffix `Range` bypasses in `DownloadResume`, validated `setDownloadLimit()` `amount`, read-only `root:erugo` webroot with writable `bootstrap/cache`, `X-Frame-Options "SAMEORIGIN"` in prod Caddyfile, and removed raw `header_up X-Forwarded-*` overrides on `/files/*` so Caddy honors `trusted_proxies`
  - Residual `v0.5.1` gaps (`5c68042`): Strictly reject mixed/invalid/empty `PartialUploads` arrays in `TusdHooksController::preCreate()`, cap `__erugo_manifest__.json` at 10 MiB, stream-extract bundle entries with cumulative byte cap and POSIX symlink skipping, deduplicate manifest paths, clean up failed bundle artifacts on every failure path and in `postTerminate()`, enforce hex upload IDs in `UploadSession::bundleExtractPath()` and upload verify endpoints, and align `docker/dev/Dockerfile`'s PHP version floor with prod

## Upstream `v0.5.0` Merge
- Merged upstream `ErugoOSS/Erugo` `v0.5.0` (`4d8d425`) while preserving fork features and favoring fork behavior on hard conflicts
- **Runtime & deployment upgrade**: PHP 8.4 (`>= 8.4.27`), Laravel 13, PHPUnit 12, `tusd 2.10.4`, OPcache, and thumbnail generation tools (`imagemagick`, `poppler-utils`, `librsvg`, `libheif`, `exiftool`, `php84-pecl-imagick`); kept Node 22 build stage, `jwt-auth: ^2.9`, `webauthn-lib: ^5.3`, `vite: ^6.4.5`, and `vue: ^3.5.44` (dropped unused `kovah/laravel-socialite-oidc`)
- **Upstream features adopted**: Streamed ZIP downloads, selective file downloads, thumbnails, `ExpiryPicker`, password generator, 2FA, API tokens, Liveshares, notification channels, and redesigned uploader/downloader
- **Upstream security & upload hardening adopted**: `SettingAccess` allowlist, `erugo-jwt` `token_version`, `TUSD_HOOK_SECRET`, `trusted_proxies`, and `status = 'partial'` tracking in `TusdHooksController::postCreate` with `partialUploadsBelongTo` IDOR protection and `deletePartialUploads` in `postFinish`
- **Upload retry fix**: Capped retry backoff in `UploadsController::createShareFromUploads` at 1s per retry (and 2 retries in unit tests) to prevent excessive blocking when upload sessions are missing

## Reverse Shares
- Reverse Shares: Add option for link-only invite
- Reverse Shares: Remove option for guest email invites (only existing users can be invited via email)
- Reverse Shares: Link invites create a guest account (multi-use); email invites target existing registered users only
- Reverse Shares: Email invites to an unrecognized address are rejected with an error
- Reverse Shares: Allow multiple uses of the same invite
- Reverse Shares: Link-only invites expire after 14 days
- Reverse Shares: Add a link/email mode switch to the reverse invite dialog (ported to upstream `SlideUpSheet` and `BusyButton`)
- Reverse Shares: Link-only invites generate a copyable invite URL after creation
- Reverse Shares: Require a label when creating a link-only invite
- Reverse Shares: Preserve the active invite label across authentication and page reloads
- Reverse Shares: Show the invite label as a title above the upload buttons so guests know they clicked the right link
- Reverse Shares: Guest-created shares are named "<invite label> – <guest name>"
- Reverse Shares: Removed the redundant "invite accepted" toast when accepting via link

## Guest Upload Experience
- Reverse Shares: Uploaders stay logged in to upload multiple files; the uploader name is remembered and editable per batch
- Reverse Shares: Guest sessions use a 48-hour rolling refresh cookie
- Reverse Shares: After uploading, guests can choose "Upload More Files" or "Done"
- Guests can upload additional batches without exposing account settings or password controls (password toggle hidden for guests)
- Redesigned the guest name field with an inline label; theme-aware dark styling
- Added an upload progress header with the reverse-share label and upload status
- Enforce a minimum expiry value of one
- Expiry time display uses proper singular/plural forms for all languages (ICU)
- File dropzone no longer opens the file picker when clicked; the hand cursor was removed

## Uploads & Downloads
- Direct download supported via ?directdl=1
- Faster and resumable multi-file uploads with Screen Wake Lock during uploads and extended mobile retry/backoff
- Added `upload_batch_id` idempotency for share creation from uploads
- Tusd hooks return HTTP 200 `RejectUpload` JSON envelopes with non-destructive quota checks and full `filesize` validation on partial uploads
- Improved estimated upload time display (sliding-window speed + EMA ETA)
- Downloaded ZIP filenames use safe ASCII fallbacks to avoid malformed names in some clients
- Downloader uses `FolderOpen` icon and offers a Login button with `post_login_redirect` on missing shares

## Interface & Theming
- Added a full-screen loading screen while the initial authentication state is determined
- Prevented the main UI and login form from flashing before initial authentication completes
- Fixed layout issue on mobile
- Fixed dark seam artifacts between upload sections on mobile
- Server-side theme category now determines the initial dark/light mode without operating-system detection

## Security & Reliability
- Various security improvements and removal of security vulnerabilities
- RCE fix in uploads controllers
- Forbidden API responses no longer log users out; logout is reserved for expired sessions
- Tightened named auth rate limiters (`auth-login`, `auth-forgot-password`, `auth-resend-verification`, `auth-register`, `auth-verify-email`)
- Cookie `Secure` flag respects `request()->isSecure()`
- Admin-disabled accounts return a generic `401` on login while valid-password unverified accounts keep the `EMAIL_NOT_VERIFIED` redirect
- Infrastructure hygiene: omitted `X-Frame-Options` in `docker/alpine/Caddyfile`, added `TARGETARCH` fallback in Dockerfiles, defaulted `VITE_DEV_HOST` in `docker-compose.yml`, and gitignored `docker-compose-prod.yml`
- Fixed a 500 error on downloading non-public shares that had no reverse-share invite (null `invite` guard in `SharesController::checkShareAccess`)
- Harden the share-notification jobs (`sendExpiredWarningEmails`, `sendDeletionWarningEmails`, `sendExpiryWarningEmails`) against ownerless (guest/deleted-account) shares so they no longer crash and retry every night
- Guarded `File::user()` against a null share relationship
- Reworked guest-user cleanup in `maintainDb` to run by invite lifecycle instead of an age sweep: expired-unused link invites and their guests are removed together (fixing a nightly foreign-key constraint failure). Invites (and their guests) are kept alive as long as the invite still has a live share, so a share's access and cleanup remain intact until the share itself is deleted at `deletes_at` (`expires_at + clean_files_after_days`)

## Translations
- Language selector now offers only English and German; other locales are no longer maintained in this fork
- Major and continued German translation improvements
- Added upload progress title translations for all supported locales
