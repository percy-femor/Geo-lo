# Geo-Lo Attendance System

A geofencing-based attendance system for businesses that need trusted check-in and check-out times.

Geo-Lo is multi-tenant. The **Geo-Lo owner** (super admin) hooks organizations onto the product. Each **organization admin** then tracks only that company's workers.

## Features

- Super admin console for onboarding organizations and their admins
- Organization admin console for workers, locations, shifts, and payroll
- Worker login with organization name, email and PIN, plus device binding
- Mandatory face recognition: a worker enrolls their face on first sign-in (before any session is issued) and must pass a face match on every subsequent login
- Liveness check before every capture: the worker must turn their head as prompted, so a printed photo or a frozen screen cannot pass; the captured frame is shown while the face is verified
- Geofenced check-in and check-out (both refused outside the work area), with a per-shift cut-off that closes check-in once the day's period has ended, plus GPS accuracy and travel checks
- In-browser face recognition on check-in and login via `face-api.js` (128-D embeddings; only the numeric descriptor reaches the server, never the image)
- Shifts with lateness, absence, overtime, and grace periods
- Multiple punches per day, missed-checkout auto-close, manager corrections + audit log
- Live “who’s at work” dashboard and exception alerts
- Payroll export (CSV / Excel)
- Multiple work locations per organization, with each worker assigned to one site at registration: their check-in and check-out are only accepted at that location (unassigned workers fall back to the organization's default site)

## Access

Apache on this machine is typically `http://localhost:8080`.

- Website (landing page + "Get Started" form): `http://localhost:8080/Geo-lo/website/index.html`
- Geo-Lo owner console: `http://localhost:8080/Geo-lo/website/owner.php`
- Worker app: `http://localhost:8080/Geo-lo/frontend/login.html`
- Organization admin login: `http://localhost:8080/Geo-lo/frontend/admin-login.html` → `admin.php`
- Geo-Lo owner login: `http://localhost:8080/Geo-lo/website/owner-login.html` → `owner.php`

On the Docker/Render deployment the website is the site root and the app is mounted at `/app`:

- Website: `/`
- Worker app: `/app/login.html`
- Organization admin: `/app/admin-login.html`
- Geo-Lo owner: `/owner-login.html`

**Geo-Lo owner:** signs in as `boss@geo-lo`. The password comes from `OWNER_PASSWORD`
in `.env` on first boot (a random one is generated if it is left blank), and the owner
is asked to choose a private password at first sign-in — so nothing is published here.
Organization admins sign in with the account created when their company was hooked on.

Existing installs keep current workers under “Existing organization” until you assign an org admin.

## Onboarding a company

Companies request access through the website's "Get Started" form, which verifies
payment with Paystack and stores the request in `onboarding_requests` (same
database as the app). The Geo-Lo owner opens **Onboarding** in the owner console,
picks a company and registers it — the organization is created with the plan that
company chose, and the request is linked to the new organization.

The contact and first-admin emails must be free: an address already held by a worker,
an admin or an earlier onboarding request is refused before the payment sheet opens,
so the same inbox cannot register twice.

## Plans, renewal and expiry

Every organization sits on a plan (Free, Pro, Ultra, plus Test — a live-payment smoke
test that behaves like Free). `api/plans.php` is the single source of truth: it holds the
seat and site caps and the feature switches, and the server refuses a create or a report
the plan does not allow. The customer-facing wording lives in `website/index.html`.

Free never lapses. A paid plan carries a `plan_expires_at` date on the organization:

- **Reminders** go to the organization's contact address and its active admins 7, 3 and 1
  days before the plan ends, and once more when it lapses.
- **Grace period.** For 3 days past the end date everything still works, so a payment that
  is a day or two late does not lock a team out.
- **Downgrade.** After the grace period the organization drops to Free. Nothing is deleted —
  the records stay, and only creates past the Free limits are refused. Renewing restores the
  plan at once.

There is no scheduler on the free Render deployment, so the check runs lazily: the first
authenticated request each hour sweeps the organizations (`requireAuth()` →
`geoloSweepPlans()`), throttled through a marker in `schema_meta`. That means a dormant
organization — one nobody signs into — would get its reminders late or not at all, so the
Geo-Lo owner also has a **Send plan reminders** button in the owner console. It runs the
same sweep immediately (`geoloSweepPlans($db, true)`), ignoring the throttle but still
honouring which reminders were already sent, so running it never double-emails an active
organization. The action is recorded in the audit log.

The Geo-Lo owner changes a plan and renews it from the owner console. Each renewal pushes
the end date out by whole months, counting from whichever is later — today, or the day the
paid period already ends — so renewing early never loses paid time.

**Buying several months at once.** On the marketing site a company pays for any whole
number of months (1 to 60) in one go. The term total is the monthly price times the number
of months, less a **5% discount when the term is longer than a month**. The months paid are
carried through checkout (`website/index.html`) into the request (`website/save-request.php`,
`onboarding_requests.plan_months`) and onto the organization, so its plan runs for exactly
that many months before the usual grace period and downgrade cut it off. The cap and the
discount are mirrored in `api/plans.php` (`geoloPlanMonthCap`, `geoloPlanMonths`).

**Paystack webhook.** Point Paystack's webhook URL at `https://<host>/api/paystack_webhook.php`
(Settings → API Keys & Webhooks). The endpoint verifies the `x-paystack-signature` HMAC
(SHA-512 with `PAYSTACK_SECRET_KEY`), records each reference once in `payment_events` so a
retried delivery cannot extend a plan twice, and on `charge.success` renews the matching
organization for the number of months in the payment's metadata and emails a receipt.

## Operational calendar (breaks & holidays)

Organizations do not all operate the same way. A school, for example, runs in semesters
and closes for breaks before reopening, so days that are not worked must not be counted
as absences. Each organization gets a set of **closures** — inclusive date ranges for
semester breaks, holidays, or any other non-operating period — managed from the
**Calendar** tab in the organization console (`api/calendar.php`, backed by the
`org_closures` table).

On a closed day:

- **No absences.** Attendance is never expected, so workers are not marked absent and the
  day is excluded from scheduled days, the monthly summary, the live "not arrived" list
  and payroll absence counts.
- **Optional work.** Workers can still check in. The punch is never late, and the hours
  worked count as overtime rather than regular time.

The rule is enforced server-side (`isOrgClosedOn` in `api/work_rules.php`, and the report
queries in `api/reports.php`), so the calendar takes effect everywhere, not just in the UI.

**Public holidays are automatic.** The app pulls Ghana's statutory public holidays from a
public holidays service (Nager.Date) and caches them in the `public_holidays` table. The
cache is refreshed in the background by the hourly billing sweep (`api/plans.php` →
`geoloRefreshHolidaysIfStale`), and enforcement reads only the cache, so a check-in never
waits on the network. Public holidays behave exactly like closures — no absences, and any
work counts as overtime — and appear read-only in the Calendar tab. Admins can still add
their own closures alongside them (for example an extra local day).

## Installable app (PWA)

The worker check-in page and the organization-admin console install as standalone
apps. Workers and admins start the install from the **Download app** item in the top
menu. A single endpoint serves two manifests — `frontend/manifest.php?app=worker`
and `?app=admin` — so each install keeps its own name, icon and launch screen.
`frontend/sw.js` caches the app shell (scripts, icons, the login pages) and falls
back to `offline.html` when a navigation has no connection. Everything under
`/api/` is deliberately left out of the cache, so attendance, face and session
data are always live.

Requirements: icons live in `frontend/icons/`, and installation needs **HTTPS**
(or `localhost`) — browsers only offer it in a secure context, so a phone hitting
your machine over `http://<lan-ip>` cannot install. Deploy over HTTPS (Render
already is), or use an HTTPS tunnel for local device testing. **iOS never installs
from a button** — Safari has no programmatic install, so the menu item there only
shows the Share → Add to Home Screen steps. There is no build step; edit the files
and bump the `?v=` query on the script tag to bust caches.

## Installation

1. Create MySQL database `geo_lo` and import `database/schema.sql` (optional if tables already exist — the API also creates missing tables on first request).
2. Copy `env.example` to `.env` in the project root. Local XAMPP often uses `root` with a blank password. If you set a MySQL password, put the **same** value in `.env` as `DB_PASSWORD`. That is the app setting — it is not a column inside the `geo_lo` tables.
3. Website settings in the same `.env`: `PAYSTACK_SECRET_KEY`, `RESEND_API_KEY`, `MAIL_FROM`, `OWNER_PASSWORD` and `OWNER_RECOVERY_EMAIL`. The Paystack public key is public by design and is hardcoded in `website/index.html`; without the secret key the "Get Started" form cannot verify a payment.
4. Use HTTPS in production so the browser can access GPS and camera.

## Passwords and resets

Workers, organization admins and the owner all reset through the same page
(`website/reset.html`): enter the account email, receive a 6-digit code by email, then
choose a new password. Codes last 15 minutes and stop working after 5 wrong guesses.
A worker's email is only unique inside an organization, so workers also type their
organization name; without it an email shared by two organizations is refused rather
than resetting the wrong person. Admins and the owner leave it blank.

`boss@geo-lo` is not a real mailbox, so the owner's codes are sent to
`OWNER_RECOVERY_EMAIL` instead — set it, otherwise the owner cannot recover the account.
Worker PINs are short on purpose, so failed logins are throttled.

Accounts created with a password somebody else chose (the seeded owner, or users an
admin adds) sign in normally and are then sent to `frontend/set-password.html` to pick
their own before they can use the console.

**Resend free tier:** `onboarding@resend.dev` only delivers to the inbox that owns the
Resend account. Until a domain is verified in Resend and `MAIL_FROM` is switched to that
domain, reset codes and onboarding emails will not reach other addresses.

## Run live on Render (free)

Render has **no free MySQL**. A MySQL private service on Render needs a paid disk, so this project does not create one.

Free setup = **Render free web service** (this PHP app) + a **free MySQL somewhere else**. [TiDB Cloud Starter](https://tidbcloud.com/) is MySQL-compatible and has a free quota. Do not put the database on the Render web instance: free web disks are wiped when the app sleeps or redeploys.

1. Create a free [TiDB Cloud](https://tidbcloud.com/) account (no credit card required for the Starter free quota).
2. Create a **Starter** cluster. Open **Connect**, choose **Public**, and copy host, port, user, password. Port is usually **`4000`**, not 3306. Create a database named `geo_lo` (or use the default `test` name and put that in `DB_NAME`).
3. Push this project to GitHub, then in [Render](https://dashboard.render.com) click **New** → **Blueprint** and select the repo. Choose the **Free** plan for `geo-lo`. When prompted, paste:

   | Variable | Value |
   | --- | --- |
   | `DB_HOST` | TiDB public host |
   | `DB_PORT` | `4000` |
   | `DB_NAME` | `geo_lo` (or `test`) |
   | `DB_USER` | TiDB user |
   | `DB_PASSWORD` | TiDB password |
   | `PAYSTACK_SECRET_KEY` | Paystack secret key |
   | `RESEND_API_KEY` | Resend API key |
   | `MAIL_FROM` | `Geo-Lo <onboarding@resend.dev>` |
   | `OWNER_PASSWORD` | Owner console password (first boot only) |
   | `OWNER_RECOVERY_EMAIL` | Inbox that receives the owner's reset codes |
   | `APP_TIMEZONE` | Zone your shifts are written in, e.g. `Africa/Accra` |

   `DB_SSL=1` and `APP_ENV=production` are set automatically. Optional: `APP_URL=https://your-service.onrender.com`.

4. Wait until the web service is live. The first API request creates tables and the owner account.
5. Open:

   - Website: `https://your-service.onrender.com/`
   - Worker: `https://your-service.onrender.com/app/login.html`
   - Organization admin: `https://your-service.onrender.com/app/admin-login.html`
   - Geo-Lo owner: `https://your-service.onrender.com/owner-login.html`

Free Render apps sleep after idle time; the first request can take about a minute. The owner sets a private password on the first live login, so `OWNER_PASSWORD` is only a bootstrap value.

## Smoke test

`tests/smoke.php` checks the things that break quietly: the schema migration, the
organization-scoped worker login, the geofence punch rules, the reports, failed-login
throttling, and the reset / forced-change / team flows. It talks to a running server and
writes to the database, so run it against local or staging — never production.

```
SMOKE_BASE_URL=http://localhost:8080/Geo-lo php tests/smoke.php
```

It creates only `smoke_…` rows and deletes them again; the exit code is non-zero when
anything fails.

## API notes

All operational endpoints require `Authorization: Bearer <token>` or `X-Auth-Token`.  
Login: `POST /api/auth.php` (`role: admin` + `console: org` with organization + admin name + password, `console: super` with owner email + password, or worker email + organization + PIN).  
Organization admins only see data for their `organization_id`.  
Team: `/api/admins.php` (organization admins manage their own portal users).  
Password reset: `POST /api/password_reset.php` with `action=request` then `action=confirm`.  
Super-admin endpoints: `/api/super.php` (Geo-Lo owner only).
