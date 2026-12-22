# AI Voice & Text-to-Speech Platform

Core PHP 8.1+ (8.3 recommended) + MySQL 8, vanilla HTML/CSS/JS. No framework, no build chain.
Built from brief `010-AI-Voice-and-Text-to-Speech-Platform.md`.

**Honest state:** browser preview works with zero setup beyond PHP+MySQL. Downloadable
MP3/WAV requires the owner's licensed TTS provider (endpoint + API key + provider voice IDs).
Without it, jobs fail cleanly as `provider_not_configured` and credits are refunded —
audio is never faked. Prices in seeds are samples; privacy/terms are placeholders for owner review.
Online payment is not wired (no gateway chosen): admin assigns plans until one is connected
with verified webhooks.

## Scope / workflow
Guest previews text with a device voice (speechSynthesis; nothing uploaded) → registers →
writes in Studio, picks locale/voice, speed/pitch → optionally saves project + pronunciation
entries → generates downloadable audio (credits reserved atomically) → job processed inline
or by cron → audio in private library → ownership-checked download. Custom voices are blocked
until an active consent record exists; revocation/expiry blocks queued jobs too.

## Page map
Public: `home` (guest studio), `pricing`, `faq`, `privacy`, `terms`, `login`, `register`, `forgot`, `reset`
User: `dashboard`, `studio`, `projects`, `pronunciation`, `voices`, `consent`, `jobs`, `library`, `usage` (+CSV export), `account`, `download`
Admin: `admin` (metrics/settings), `admin_voices`, `admin_users` (plan assign, credit adjust, suspend), `admin_audit`
All routes are `public/index.php?page=…` so shared hosting needs no rewrite rules.

## Role matrix
| Capability | Guest | User | Admin |
|---|---|---|---|
| Browser preview | ✓ (char-capped) | ✓ | ✓ |
| Projects / pronunciation / jobs / library / usage | – | own records only | own + oversight |
| Custom voice + consent | – | plan-gated, consent required | ✓ |
| System voices, plans, credits, suspend, audit | – | – | ✓ |

Ownership is checked server-side on every record, download and export (no IDOR).

## Database
`database/schema.sql` (clean install) + `database/seeds.sql` (sample plans, preview voices).
Tables: `plans, users, subscriptions, voice_profiles, consent_records, speech_projects,
pronunciation_entries, synthesis_jobs, audio_assets, usage_ledger, password_reset_tokens,
login_attempts, settings, audit_logs`. InnoDB/utf8mb4, UTC timestamps, DECIMAL money.
Credits: 1 per character; `usage_ledger` is the audit trail, `users.credit_balance` the
locked running balance. `(user_id, idempotency_key)` is unique — retries never double-charge.
Refunds happen exactly once via conditional status transitions.

## Install (cPanel / shared hosting or VPS)
1. Create MySQL DB + user (least privileges), select PHP 8.3 with pdo_mysql, curl, mbstring, openssl.
2. Upload project; point the domain document root at `public/` (preferred). If you cannot,
   the root `.htaccess` forwards to `public/` and `app/`, `config/`, `storage/` deny web access —
   verify those URLs return 403 before launch.
3. `cp config/config.example.php config/config.php` and set DB credentials
   (or use `DB_HOST/DB_NAME/DB_USER/DB_PASS` env vars).
4. `ADMIN_PASSWORD='a-long-password' php scripts/install.php --admin-email=you@example.com`
   (refuses to run if users already exist; never wipes data).
5. Enable HTTPS. Set `APP_URL` and `MAIL_FROM` for password-reset mail.
6. Cron every minute: `php scripts/cron/process_jobs.php` (queue safety net + stuck-job refunds).
7. Make `storage/private/audio` writable by PHP only.

## Enable downloadable audio
Set in config/env: `TTS_ENDPOINT`, `TTS_API_KEY`, `TTS_MODEL`. The adapter POSTs JSON
`{model, input, voice, response_format, speed}` with a Bearer key and expects raw audio bytes
(the shape used by major TTS APIs — verify against your provider's current docs, pricing,
voice licensing and rate limits before launch). Then Admin → Voices: add each licensed
provider voice ID and tick *Downloadable*. Keys live only in server config/env, never DB/browser.

## Tests
`php tests/run_tests.php` — unit tests (pronunciation, credit maths) always run.
Integration tests (idempotent charging, preview-voice rejection, consent gate, refund on
unconfigured provider) run when `TEST_DB_NAME` is set and config/env point at a throwaway
DB with schema+seeds imported. Also run `php -l` on every PHP file before deploy.

Acceptance mapping: unsupported voices are labelled *preview only* and rejected for download
jobs; custom voices enforce consent at create **and** process time; audio downloads verify
ownership; duplicate submissions/retries cannot double-charge; failures auto-refund.

## Backup / release checklist
Back up MySQL **and** `storage/private/audio` together; test a restore. Before launch:
replace sample prices, review privacy/terms, confirm provider licence terms for commercial
use, verify 403s on private folders, HTTPS + HSTS at server level, cron running, installer
not web-accessible (CLI-only by design), error display off in production.

## Roadmap (priority order)
1. Payment gateway with verified webhooks → self-serve plan purchase/renewal.
2. SSML/pause markers + long-form chunking for chapters.
3. Team workspaces with shared library and roles.
4. Provider webhooks/async jobs for very long audio; waveform editor.

## Live demo & pricing
Static demo: https://shubhamgautambagde.github.io/ai-voice-text-to-speech-platform/demo/
(the full PHP + MySQL app needs its own hosting; it does not run on GitHub Pages).
Sample plan pricing is in INR: Free ₹0, Creator ₹999/month, Pro ₹2,499/month.
