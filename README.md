<div align="center">

# 🎙️ VoiceStudio

### AI Voice & Text-to-Speech Platform

**Type it. Hear it. Download the voice.**

A self-hosted text-to-speech platform with instant browser preview, a full
writing studio, pronunciation control, consent-gated custom voices, and
downloadable MP3/WAV through your own licensed TTS provider — honest limits,
never fake audio.

[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL 8](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![No framework](https://img.shields.io/badge/Stack-Core%20PHP%20%2B%20vanilla%20JS-informational)](#-tech-stack)
[![Live Demo](https://img.shields.io/badge/Live%20Demo-Try%20it%20now-success)](https://shubhamgautambagde.github.io/ai-voice-text-to-speech-platform/demo/)

</div>

---

## 🚀 Live Demo

### 👉 [Try VoiceStudio in your browser](https://shubhamgautambagde.github.io/ai-voice-text-to-speech-platform/demo/)

A **working interactive demo** — type a script, choose a voice from your
device, tune speed and pitch, press Play, teach it pronunciations, save
projects, and export a usage CSV. Everything runs in your browser; the full
PHP + MySQL app runs on your own hosting (it does not run on GitHub Pages).

> **Honest limit:** the demo is a browser voice preview only. Downloadable
> MP3/WAV needs the site owner's licensed TTS provider in the full
> self-hosted app — no fake download is offered.

---

## ✨ Features

### 🎧 Studio & preview
- **Guest browser preview** — visitors hear text instantly with a device
  voice (`speechSynthesis`); nothing is uploaded, character-capped, zero setup.
- **Full studio** — write a script, pick locale/voice, tune speed and pitch,
  and preview free before spending a single credit.
- **Projects** — save and reopen scripts with their voice settings.
- **Pronunciation control** — teach it names, brands, and places once;
  whole-word substitution is applied to the spoken text only, so your script
  stays unchanged.

### 🔐 Consent-gated custom voices
- Custom voices stay **blocked until an active consent record** from the
  voice owner exists.
- Revoking or expiring consent blocks new **and already-queued** jobs —
  enforced at both create and process time.

### 💳 Credits that never double-charge
- **1 credit per character**, reserved atomically when a job is created.
- `(user_id, idempotency_key)` is unique, so retries never double-charge.
- Failures **auto-refund exactly once** via conditional status transitions.
- Usage ledger with **CSV export**; `users.credit_balance` is the locked
  running balance.

### 📚 Private audio library
- Generated MP3/WAV lives in private storage with **ownership-checked
  downloads** — no public links, no IDOR.
- Jobs run inline or via a cron queue with a stuck-job refund safety net.

### 🛡️ Admin
- Voices, plans, credits, user suspension, and audit logs.
- Plan assignment and credit adjustment until a payment gateway is connected.

### Pages
- **Public:** home (guest studio), pricing, FAQ, privacy, terms, login,
  register, forgot/reset password
- **User:** dashboard, studio, projects, pronunciation, voices, consent,
  jobs, library, usage (+ CSV export), account, download
- **Admin:** metrics/settings, voices, users, audit log

All routes are `public/index.php?page=…`, so shared hosting needs no rewrite
rules.

| Capability | Guest | User | Admin |
|---|---|---|---|
| Browser preview | ✓ (char-capped) | ✓ | ✓ |
| Projects / pronunciation / jobs / library / usage | – | own records only | own + oversight |
| Custom voice + consent | – | plan-gated, consent required | ✓ |
| System voices, plans, credits, suspend, audit | – | – | ✓ |

---

## 🛠 Tech Stack

| Layer | Technology |
|---|---|
| Backend | Core PHP 8.1+ (8.3 recommended), no framework |
| Database | MySQL 8 (InnoDB, utf8mb4, UTC timestamps, DECIMAL money) |
| Frontend | Vanilla HTML / CSS / JavaScript — no build chain |
| Preview voices | Browser `speechSynthesis` (device voices) |
| Downloadable audio | Owner's licensed TTS provider via server-side adapter |
| Hosting | cPanel / shared hosting friendly, or any VPS |

---

## 💰 Pricing

Sample plans in INR, editable by the owner. Online payment is not wired yet
(no gateway chosen): an admin assigns plans until one is connected with
verified webhooks — no fake checkout.

| Plan | Price | Characters / month | Highlights |
|---|---|---|---|
| **Free** | **₹0/month** | 5,000 | Browser voice preview, projects & pronunciation, 1,000 chars per job |
| **Creator** | **₹999/month** | 100,000 | Downloadable MP3/WAV, private audio library, 5,000 chars per job, usage CSV export |
| **Pro** | **₹2,499/month** | 500,000 | Consent-gated custom voices, 10,000 chars per job, priority queue, everything in Creator |

---

## 📦 Installation

**Requirements:** PHP 8.1+ (8.3 recommended) with `pdo_mysql`, `curl`,
`mbstring`, `openssl`, `json`; MySQL 8.

1. Create a MySQL database + user with least privileges.
2. Upload the project and point the domain document root at `public/`
   (preferred). If you cannot, the root `.htaccess` forwards to `public/`
   and `app/`, `config/`, `storage/` deny web access — verify those URLs
   return **403** before launch.
3. Copy the config and set your DB credentials (or use the
   `DB_HOST` / `DB_NAME` / `DB_USER` / `DB_PASS` environment variables):
   ```bash
   cp config/config.example.php config/config.php
   ```
4. Run the CLI installer once from the project root. It checks extensions,
   imports `database/schema.sql` + `database/seeds.sql`, and creates the
   first admin. The admin password (12+ characters) is read from the
   `ADMIN_PASSWORD` environment variable so it never lands in shell history.
   The installer refuses to run if users already exist — it never wipes data:
   ```bash
   ADMIN_PASSWORD='your-strong-password' php scripts/install.php \
     --admin-email=you@example.com --admin-name="Your Name"
   ```
5. Enable HTTPS. Set `APP_URL` and `MAIL_FROM` for password-reset mail.
6. Schedule the queue safety net every minute (also refunds stuck jobs):
   ```cron
   * * * * * php /path/to/scripts/cron/process_jobs.php
   ```
7. Make `storage/private/audio` writable by PHP only.

### Enable downloadable audio

Set in config/env: `TTS_ENDPOINT`, `TTS_API_KEY`, `TTS_MODEL`. The adapter
POSTs JSON `{model, input, voice, response_format, speed}` with a Bearer
token and expects raw audio bytes back (the shape used by major TTS APIs —
verify against your provider's current docs, pricing, voice licensing, and
rate limits before launch). Then in **Admin → Voices**, add each licensed
provider voice ID and tick *Downloadable*. Keys live only in server
config/env, never in the database or browser.

### Tests

```bash
php tests/run_tests.php
```

Unit tests (pronunciation, credit maths) always run. Integration tests
(idempotent charging, preview-voice rejection, consent gate, refund on
unconfigured provider) run when `TEST_DB_NAME` is set and config/env point
at a throwaway database with schema + seeds imported. Also run `php -l` on
every PHP file before deploy.

---

## 🧪 Demo vs. Full App — Honest Limits

| | Browser demo | Full self-hosted app |
|---|---|---|
| Voice preview | ✅ Device voice, in-browser | ✅ Guest + studio preview |
| Projects / pronunciation | ✅ Saved in your browser only | ✅ Saved per account in MySQL |
| Downloadable MP3/WAV | ❌ Not offered — never faked | ✅ With your licensed TTS provider |
| Custom voice cloning | ❌ Consent gate shown as a simulation | ✅ Consent-gated, provider-backed |
| Credits & plans | Simulated ledger + CSV export | Real atomic credits, admin-assigned plans |
| Payments | ❌ No checkout | ❌ Not wired yet — connect a gateway with verified webhooks |

Without a TTS provider, generation jobs fail cleanly as
`provider_not_configured` and credits are refunded. Voices that are not
downloadable are labelled *preview only* and rejected for download jobs.
Seeded prices are samples, and the privacy/terms pages are placeholders for
owner review.

---

## 📁 Project Structure

```
public/index.php        Front controller — all pages (?page=…)
public/assets/          CSS / JS (vanilla, no build chain)
app/bootstrap.php       Config, DB, session, helpers
app/services.php        Domain services (credits, jobs, consent…)
config/                 config.example.php → config.php (never commit)
database/schema.sql     Clean-install schema
database/seeds.sql      Sample plans + preview voices
database/migrations/    Migration notes
scripts/install.php     CLI installer (admin creation, schema import)
scripts/cron/           process_jobs.php — queue + stuck-job refunds
storage/private/audio/  Generated audio (private, ownership-checked)
storage/logs/           Application logs
demo/index.html         Static interactive demo (GitHub Pages)
tests/run_tests.php     Unit + integration tests
```

**Database tables:** `plans`, `users`, `subscriptions`, `voice_profiles`,
`consent_records`, `speech_projects`, `pronunciation_entries`,
`synthesis_jobs`, `audio_assets`, `usage_ledger`, `password_reset_tokens`,
`login_attempts`, `settings`, `audit_logs`.

---

## 🔐 Security Notes

- Ownership is checked server-side on every record, download, and export
  (no IDOR); audio is never served from a public URL.
- Custom voices require an active consent record at create **and** process
  time; revocation/expiry blocks queued jobs too.
- Credits are reserved atomically with idempotency keys; refunds happen
  exactly once.
- TTS API keys live only in server config/environment — never in the
  database or browser.
- The installer is CLI-only, reads the admin password from the environment,
  and refuses to touch a database that already has users.
- Private folders (`app/`, `config/`, `storage/`) deny web access — verify
  the 403s on your host, enable HTTPS + HSTS, and keep error display off in
  production.
- Back up MySQL **and** `storage/private/audio` together, and test a restore.

---

## 🗺️ Roadmap / Owner Setup Checklist

**Before launch**
- [ ] Connect a licensed TTS provider and add downloadable voices
- [ ] Replace sample prices; review privacy/terms pages
- [ ] Confirm provider licence terms for commercial use
- [ ] Verify 403s on private folders, HTTPS + HSTS, cron running

**Roadmap (priority order)**
1. Payment gateway with verified webhooks → self-serve plan purchase/renewal
2. SSML/pause markers + long-form chunking for chapters
3. Team workspaces with shared library and roles
4. Provider webhooks/async jobs for very long audio; waveform editor

---

<div align="center">

**VoiceStudio** — self-hosted AI voice & text-to-speech, with honest limits.

Built by **Shubham Bagde** · [Live Demo](https://shubhamgautambagde.github.io/ai-voice-text-to-speech-platform/demo/) · [GitHub](https://github.com/shubhamgautambagde/ai-voice-text-to-speech-platform)

</div>
