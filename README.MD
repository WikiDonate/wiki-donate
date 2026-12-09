# Wiki Donate

Wiki Donate is a platform designed to streamline and facilitate donations for a variety of causes. This project includes robust features such as user authentication, article contributions, community discussions, donation management, and more. Built with a modular architecture, it ensures scalability and maintainability.

The API documentation can be accessed at `https://your-domain/api/documentation`.

## Project Structure

The entire application lives in a single Laravel project at the repository root:

- `app/`: server-side code, built using Laravel
- `resources/js/`: the client-side Vue.js SPA (Vue 3 + Vue Router + Pinia), built with Vite
- `routes/`: API and web routes
- `public/`: the web root (served directly; contains the built Vite assets in `public/build`)

### Backend

```
app/
├── Http/
│   ├── Controllers/v1/        API controllers (Admin/ = admin-only)
│   ├── Middleware/            FreshAuthGuard, OptionalAuth, …
│   └── Resources/
├── Models/                    Eloquent models
├── Services/
│   ├── Charity/               external charity lookup
│   ├── Organization/          registry + verification
│   ├── Payment/               credentials, providers, PayPalClient
│   └── Payout/                balances, ledger, reconciliation
├── Console/Commands/          artisan commands
├── Rules/  Observers/  Exceptions/  Providers/
routes/                        api.php + api/{admin,editor}.php, web.php
database/                      migrations, seeders
tests/Feature/, tests/Unit/    feature (endpoint) + unit tests
```

### Frontend

```
resources/js/
├── pages/
│   ├── public/      index, main, how-it-works, contact
│   ├── auth/        login, create-account, forgot-password, verify-email
│   ├── account/     profile, preferences, billing, donations (/my-donates)
│   ├── articles/    index, my, new
│   ├── payment/     success, cancel
│   └── admin/       dashboard, articles, donations, organizations,
│                    payouts, transactions, transaction-logs, how-it-works
├── components/
│   ├── ui/          generic controls (Button, Modal, Pagination, …)
│   ├── layout/      Header, Footer, navigation widgets
│   ├── forms/       FormInput, FormSubmitButton, FormTextarea
│   ├── article/     ArticleSelect, DonationFormulaModal
│   ├── organization/ OrganizationSelect, OrganizationStatusBadge
│   ├── donation/    DonationPaymentModal
│   └── admin/       AdminTable, AdminBadge, StatCard, admin modals
├── composables/  services/  stores/  utils/  config/  i18n/  router/  layouts/
```

Components are auto-registered from every subfolder (`Components({ deep: true })`),
so the folder does not change the tag name (`<AdminBadge>`, `<Pagination>`, …).
Route URLs are unchanged; only `router/index.js` imports the grouped pages.

## Tech Stack

### Backend

- Laravel 13: for building RESTful APIs and handling server-side logic
- MySQL: as the database solution for managing structured data
- Sanctum: token-based authentication for the SPA
- PHP 8.4+

### Frontend

- Vue 3 (Vue Router + Pinia): Single Page Application
- Vite: build tooling
- Tailwind CSS: for designing a clean and modern UI

### Deployment and Hosting

- Shared hosting / any PHP host: point the document root to `public/`
- Run `npm run build` before deploying so the compiled assets exist in `public/build`
- Deploys run `php artisan migrate --force` (plus config/route/view caching) and
  **never** seed the database — seeding is deliberately excluded. See
  [Database Seeding](#database-seeding) below.

## Features

### Core Features

#### Donation Management

- Allows users to make donations, track their contributions, and view donation history.

#### Authentication and Authorization

- Secure login and registration system for users and administrators.

#### Admin Dashboard

- Admins can manage donations, approve or reject user submissions, and generate reports.

#### Responsive Design

- A mobile-first design to ensure accessibility across devices.

### Additional Features

#### Article Contributions

- Users can write, edit, and publish articles related to donation causes, guidelines, or success stories.

#### Talk (Community Discussions)

- A dedicated space where users can engage in discussions, ask questions, or share feedback.

#### Review and Feedback System

- Allows users to leave reviews and rate their experience with the platform or specific donation campaigns.

#### Search and Filtering

- Comprehensive search functionality to filter articles, discussions, and donation campaigns.

#### Multi-Language Support

- Support for multiple languages to cater to a diverse user base.

#### Real-time Notifications

- Notify users of updates, approved articles, new comments, or milestones achieved in campaigns.

#### User Profiles

- Each user has a customizable profile that displays their activities, contributions, and reviews.

#### Analytics and Reports

- Admins can generate insights about donation trends, active users, and campaign performance.

## Development

### Prerequisites

- PHP **8.3+** (CI/deploy use 8.4) with the usual Laravel extensions
  (`pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`)
- Composer 2
- Node.js **20+** and npm (CI uses Node 22)
- MySQL 8 (the test suite uses in-memory sqlite and needs nothing extra)
- Optional: `ngrok` or `cloudflared` to receive PayPal webhooks locally

### Setup

1. Install dependencies:

   ```bash
   composer install
   npm install
   ```

2. Create the environment file and app key:

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

3. Create a database and point `.env` at it:

   ```sql
   CREATE DATABASE wikidonate CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

   ```dotenv
   APP_URL=http://localhost:8000
   APP_FRONTEND_URL=http://localhost:8000

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=wikidonate
   DB_USERNAME=root
   DB_PASSWORD=
   ```

4. Run migrations:

   ```bash
   php artisan migrate
   ```

   The `payment_methods` rows (PayPal active, `mode=sandbox`) are inserted by
   the migration — **no seeder is required** to run the app.

5. Clear cached config after any `.env` change:

   ```bash
   php artisan config:clear
   ```

Payment gateways are configured **after** migrating, in the `payment_methods`
registry (see [Gateway credentials](#gateway-credentials)).

### Database Seeding

Seeding is **manual and never part of a deployment**. Both deploy paths —
`.github/workflows/deploy.yml` and `scripts/deploy.sh` — run only
`php artisan migrate --force`, never `migrate --seed`, `migrate:fresh`, or
`db:seed`, so existing production data is never overwritten by demo rows.

Run it yourself when you actually want it:

```bash
php artisan db:seed                          # RoleSeeder + PageContentSeeder
php artisan db:seed --class=DemoDataSeeder   # demo articles/donations
php artisan db:seed --class=DonationSeeder   # sample donations
```

`DatabaseSeeder` only calls `DemoDataSeeder` when `APP_ENV=local`, so a manual
seed on production skips demo data. `migrate --force` on deploy never seeds.

### Environment Variables

Configuration lives in `.env`. Frontend (Vite) build-time variables are
consumed in the SPA via `import.meta.env` and must be prefixed with `VITE_`:

| Variable | Description |
| --- | --- |
| `VITE_API_URL` | Base URL for the API (default `/api/v1`) |
| `VITE_AI_CHATBOT_API_KEY` | API key for the AI chatbot widget |
| `VITE_APP_NAME` | App name exposed to the frontend |

| Variable | Description |
| --- | --- |
| `APP_URL` / `APP_FRONTEND_URL` | Must match the serving origin, or emailed links go to the wrong host |
| `DONATION_OPERATIONAL_COST_PERCENT` | Donor-facing platform cost shown in the donate modal (default `5`, display only) |
| `PAYOUT_FEE_ESTIMATE_PERCENT` | Pre-send fee estimate for the admin Pay modal (default `2`, display only) |
| `DONATION_CURRENCY` | The only supported currency (default `USD`) |
| `APP_ENV` | `local` enables demo seeding and trusting the loopback proxy for HTTPS tunnels (see [Running locally](#running-locally)) |
| `QUEUE_CONNECTION` | `.env.example` ships `database`; queued mail/notifications need a running `php artisan queue:work` |
| `MAIL_MAILER` | `.env.example` ships `log`; mail is written to `storage/logs/laravel.log` instead of being sent |

Changing `VITE_*` values requires a re-run of `npm run build` (or `npm run dev`)
to take effect.

**Payment gateway configuration is DB-owned, not env-owned.** There are no
`STRIPE_*` / `PAYPAL_*` / `VITE_STRIPE_*` / `VITE_PAYPAL_*` keys. Each gateway
is a row in the `payment_methods` table:

- `config` — non-secret metadata: `mode` (`sandbox` | `live`), currencies,
  webhook route + subscribed events, limits.
- `credentials` — **encrypted** (`encrypted:array`, needs `APP_KEY`): client
  id/secret and webhook id/secret. Never fillable, never returned by the API.

The SPA reads public keys from `GET /v1/payment-methods` (`public_key`) or
`GET /v1/payment-methods/{code}/public-key`; payment servers read the secrets
via `App\Services\Payment\PaymentCredentials`. Re-introducing per-gateway env
keys would create a second source of truth — don't.

#### Gateway credentials

`credentials` is cast `encrypted:array` and is not fillable, so it **must** be
written through Eloquent. A raw `UPDATE` stores plaintext; decryption then fails
silently and the value reads back as missing. Use the command:

```bash
php artisan payment:set-credential paypal client_id <client-id>
php artisan payment:set-credential paypal client_secret <client-secret>
php artisan payment:set-credential paypal webhook_id <webhook-id>

php artisan payment:set-credential stripe secret_key <sk_...>
php artisan payment:set-credential stripe publishable_key <pk_...>
php artisan payment:set-credential stripe webhook_secret <whsec_...>
```

- It **merges** into the existing set, so rotating one key never wipes the
  others.
- Keys are whitelisted per gateway (`paypal`: `client_id`, `client_secret`,
  `webhook_id`; `stripe`: `secret_key`, `publishable_key`, `webhook_secret`),
  so a typo is rejected instead of being stored and silently ignored.
- Omit the value to be prompted with hidden input, or pipe it so it stays out
  of shell history:

  ```bash
  printf %s "$SECRET" | php artisan payment:set-credential paypal client_secret
  ```

- Values are never echoed back; only the key and its length are printed.
- The command flushes the `PaymentCredentials` cache, so a running worker sees
  the new value without a restart.

The same write, if you're already in tinker:

```php
$m = App\Models\PaymentMethod::where('code', 'paypal')->firstOrFail();
$c = $m->credentials ?? [];          // merge — a bare array would wipe the rest
$c['webhook_id'] = '<webhook-id>';
$m->forceFill(['credentials' => $c])->save();   // fill() ignores it; save() encrypts
app(App\Services\Payment\PaymentCredentials::class)->flush();
```

From the shell, wrap that body in **single** quotes
(`php artisan tinker --execute='…'`); with double quotes bash expands `$m` and
`$c` before PHP sees them.

To confirm the client ID/secret match the configured `mode` (`sandbox` vs
`live`):

```bash
php artisan paypal:verify-credentials
```

### Webhooks

There is one webhook endpoint per gateway:

```
POST {APP_URL}/api/v1/webhooks/{method}
```

e.g. `https://example.com/api/v1/webhooks/paypal`. The route is public but every
delivery is **signature-verified** before processing, so an unsigned request is
rejected with `401`.

To wire up PayPal (also required for payouts — see below):

1. PayPal Developer Dashboard → **Apps & Credentials** → your app →
   **Sandbox**/**Live** → **Webhooks** → **Add Webhook**.
2. URL: `{APP_URL}/api/v1/webhooks/paypal`.
3. Subscribe to at least:

   ```
   PAYMENT.CAPTURE.COMPLETED
   PAYMENT.PAYOUTSBATCH.SUCCESS
   PAYMENT.PAYOUTSBATCH.DENIED
   PAYMENT.PAYOUTS-ITEM.SUCCEEDED
   PAYMENT.PAYOUTS-ITEM.FAILED
   PAYMENT.PAYOUTS-ITEM.RETURNED
   PAYMENT.PAYOUTS-ITEM.BLOCKED
   PAYMENT.PAYOUTS-ITEM.CANCELED
   PAYMENT.PAYOUTS-ITEM.UNCLAIMED
   ```

4. Copy the **Webhook ID** and store it on the registry row (see
   [Gateway credentials](#gateway-credentials)):

   ```bash
   php artisan payment:set-credential paypal webhook_id <webhook-id>
   ```

   The ID must belong to the app matching the row's `config.mode`: a sandbox
   ID with `mode=live` (or the reverse) fails signature verification and every
   delivery is rejected with `401`.

PayPal can only reach a **publicly resolvable HTTPS URL**. For local
development, expose `:8000` through a tunnel and point the webhook at it —
`npx localtunnel --port 8000`, `cloudflared tunnel --url http://localhost:8000`,
or `ngrok http 8000`.

Editing the URL on the **existing** webhook keeps its ID, so the stored
`webhook_id` remains valid. Creating a new webhook instead mints a new ID that
must be stored again. The tunnel URL changes on every run, so update the
dashboard each time.

A real delivery is the only way to test verification end to end: the signature
is checked against PayPal's API, so a hand-written `curl` POST is always
rejected. Trigger one from the dashboard's **Simulate** control or a sandbox
checkout, then read `payment_webhook_events` (below).

#### Local PayPal sandbox checklist

1. Developer Dashboard → **Apps & Credentials → Sandbox → Create App**. Copy the
   **Client ID** and **Secret**.
2. Store them. The seeded row is already `mode=sandbox`:

   ```bash
   php artisan payment:set-credential paypal client_id <sandbox-client-id>
   php artisan payment:set-credential paypal client_secret <sandbox-secret>
   php artisan paypal:verify-credentials
   ```

3. Create a webhook on that app pointing at the **public tunnel** URL
   (`https://<tunnel>/api/v1/webhooks/paypal`), then store its id:

   ```bash
   php artisan payment:set-credential paypal webhook_id <webhook-id>
   ```

4. Use a **Personal** sandbox account as the buyer and a **Business** sandbox
   account (its email) as the organization's payout email.
5. Keep the app running (`php artisan serve` + the tunnel) while PayPal delivers
   events. Donations are **USD-only** by default (`DONATION_CURRENCY=USD`);
   other currencies are rejected with `422`.

The **webhook URL is independent of `APP_URL`**: `APP_URL` only drives return/
cancel links and email links. For a browser checkout on the same machine, set
`APP_URL=http://localhost:8000` and use the tunnel solely for the webhook.

#### Webhook event log

Every delivery — PayPal and Stripe — is persisted to `payment_webhook_events`
before signature verification, so a forged or replayed request is recorded too.
The unique `(provider, event_id)` key is the **idempotency lock**; it is not a
cache, so `php artisan cache:clear` (run on every deploy) can no longer make a
gateway retransmission look new.

Each row carries `status` (`received` / `processed` / `failed` / `ignored`),
`event_type`, `http_status`, `signature_valid`, the decoded `payload`, a
filtered header subset (signature values are stored as a SHA-256 prefix, never
raw), and a best-effort `related_type` / `related_id` link to the
`Donation` or `OrganizationPayout` it affected.

A previously `failed` delivery is re-opened on retry, so a transient provider
error still settles. Failed rows are never pruned:

```bash
php artisan webhooks:prune --days=90          # scheduled daily
```

## Organization Payouts

Verified organizations are paid out from the donations allocated to them.

- **Ledger:** `organization_payouts` is append-only. The live balance for an
  allocation is always `owed − sum(paid + pending)`, never a stored balance.
  `owed` is derived from each donation's frozen `metadata.formula_snapshot`
  (the live formula only for legacy rows without one), so editing a formula's
  percentages never re-divides money already collected or paid.
- **Flow & fees:** an admin types a **gross** amount and the full gross is sent;
  the batch sets `fees_payer=RECEIVER`, so the provider deducts its actual
  (country/currency dependent) fee from the payout. `fee_amount`,
  `net_amount` and `fee_percent` are recorded from PayPal's `payout_item_fee`
  (fallback `batch_header.fees`) on create, sync and webhook, with `fee_source`
  (`pending_provider` | `paypal` | `legacy_fixed`). `PAYOUT_FEE_ESTIMATE_PERCENT`
  only drives the "estimated fee" preview in the Pay modal; client-supplied
  fee/net values are rejected (`prohibited`).
- **Guard:** payouts are blocked unless the organization is **verified** and the
  requested rail is enabled on it (PayPal additionally needs a receiving email).
- **Currency:** the platform is **USD-only**. `config('donations.currency')`
  (env `DONATION_CURRENCY`, default `USD`) is the single source of truth; every
  donation and payout in another code is rejected with a `422` rather than
  silently coerced. Donations are summed into one USD balance per allocation.
  Legacy non-USD `completed` rows (stored before the restriction) are **excluded**
  from USD balances rather than counted as dollars (which would overpay). List
  them with the read-only audit command `php artisan donations:legacy-currency`
  (add `--json` for machine output) and reconcile them manually.
- **Reconciliation:** PayPal settles asynchronously.

  | Mechanism | Trigger | Purpose |
  | --- | --- | --- |
  | Synchronous response | On submit | Marks `paid`/`failed` immediately when PayPal answers inline |
  | Webhook | PayPal push | Confirms `pending → paid`, records failures and reversals |
  | `php artisan payouts:sync` | Every 15 min (scheduler) + admin "Sync statuses" | Polls the PayPal Payouts API; re-submits rows PayPal never acknowledged |
  | `php artisan payouts:sync --recheck-paid` | Daily (scheduler) | Re-polls recently paid rows for a late `RETURNED`/`REFUNDED`/`REVERSED`/`UNCLAIMED` |

  The webhook is a **latency optimisation, not a dependency** — `payouts:sync`
  reconciles via outbound API calls and works without it. It runs every 15
  minutes when `php artisan schedule:work` (or a cron entry) is active.

- **Ambiguous submissions are never released.** If the submit call times out
  (no response) or PayPal returns a 5xx, the row stays `pending`; the scheduler
  re-submits it with the **same `sender_batch_id`** (the row `uuid`). PayPal
  dedupes that id, and a duplicate-id rejection is reconciled to the original
  batch instead of being marked failed — so an admin retry can never pay twice.
- **Row statuses:** `pending` (submitted, awaiting settlement), `paid`,
  `failed` (definitively rejected; excluded from the balance, safe to retry),
  `reversed` (funds returned after success; balance re-opened). Reversals are
  idempotent: the first webhook/poll wins and duplicates are ignored.
- **Admin routes** (`role:Admin`): `GET payouts`, `GET payouts/allocations`,
  `GET payouts/history`, `POST payouts`, `POST payouts/sync`.

Live production requires a running scheduler for `payouts:sync`:

```
* * * * * cd /path-to-project && php artisan schedule:run >> /dev/null 2>&1
```

(or run `php artisan schedule:work` under a supervisor). Requires a running
`queue:work` too, since notification mail is queued.

### Running locally

**Option A — Laravel serves the built SPA (no HMR):**

```bash
npm run build
php artisan serve
# open http://localhost:8000
```

**Option B — Vite dev server (HMR):**

```bash
php artisan serve     # Laravel :8000 — serves the HTML and the API
npm run dev           # Vite — serves assets + HMR
# open http://localhost:8000
```

Open **`http://localhost:8000`**, not the Vite port. `laravel-vite-plugin`
serves the SPA HTML from Laravel and uses Vite only for assets/HMR; opening the
Vite URL directly shows the plugin's "Laravel Vite" page, not the app. Vite
prints its port when it starts (5173 by default, or the next free port) and
writes `public/hot` so Laravel knows where to load assets.

Convenience: `composer run dev` starts `php artisan serve`, a queue listener and
`pail` together.

**Background workers (local):**

```bash
php artisan queue:work        # queued mail/notifications
php artisan schedule:work     # payouts:sync, donations:refund-overdue, webhooks:prune
```

**Serving through a tunnel (webhook testing / remote access):**

- Register the **public tunnel URL** as the PayPal webhook
  (`https://<tunnel>/api/v1/webhooks/paypal`); it does not have to equal
  `APP_URL`, which only drives return/cancel and email links.
- To browse the app through the tunnel, use the **built bundle**: stop Vite,
  `rm -f public/hot`, then `npm run build`. While `npm run dev` runs, Vite writes
  `public/hot` and the HTTPS page tries to load `http://127.0.0.1:<port>` assets,
  which the browser blocks (mixed content / CORS).
- Behind an HTTPS tunnel, Laravel must trust the loopback proxy's
  `X-Forwarded-Proto` to emit `https://` asset URLs. `bootstrap/app.php` trusts
  `127.0.0.1`/`::1` **only when `APP_ENV=local`** — keep that and run
  `php artisan config:clear`.
- A static ngrok domain (or a named Cloudflare tunnel) keeps the webhook URL
  stable, so you register it once.

### Testing

The backend suite runs on sqlite `:memory:` and needs no MySQL/Redis/SMTP
(configured in `phpunit.xml`):

- Backend tests: `php artisan test --compact`
- Single class while iterating: `php artisan test --filter=OrganizationPayoutTest`
- Code style: `./vendor/bin/pint --test`
- Frontend lint / format: `npm run lint` and `npm run format:check`
- Frontend production build check: `npm run build`

### Endpoint / E2E smoke

`tests/Feature` covers the full endpoint behaviour (with PayPal/Stripe faked).
For a quick live check against a running instance:

```bash
php artisan serve                # in another terminal
./scripts/smoke-endpoints.sh     # BASE_URL=https://host to target elsewhere
```

It exercises public endpoints, authenticated donor routes, admin lists,
CSV exports and the `401`/`403` permission gates. Temporary Sanctum tokens are
minted and deleted on exit; it never calls PayPal/Stripe.

CI (`.github/workflows/ci.yml`) runs all of the above on pushes/PRs to `main`.

## Troubleshooting

- **Blank page, `Mixed Content`, or CORS through an HTTPS tunnel:** stop Vite,
  `rm -f public/hot`, run `npm run build`, then `php artisan config:clear`. While
  `npm run dev` is running, Laravel loads assets from
  `http://127.0.0.1:<port>`, which an HTTPS page blocks. For HMR, browse
  `http://localhost:8000` instead.
- **Changed `APP_URL` but links still use the old host:** run
  `php artisan config:clear` (and restart `php artisan serve` if it started with
  a cached config).
- **Gateway credential errors after changing `APP_KEY`:** the `credentials`
  column is encrypted; re-run the `payment:set-credential` commands. A raw SQL
  update stores plaintext and cannot be decrypted.
- **PayPal webhook returns `401`:** the stored `webhook_id` must belong to the
  webhook endpoint that received the event, and `payment_methods.config.mode`
  (`sandbox`/`live`) must match the credentials. Inspect `payment_webhook_events`
  (`signature_valid`, `status`) and run `php artisan pail`.
- **No webhook rows at all:** the tunnel must point to `:8000` and
  `php artisan serve` must be running.
- **Donation rejected `422` for currency:** donations are USD-only by default
  (`DONATION_CURRENCY=USD`); other codes are refused, not converted.
- **Vite port conflict:** Vite picks the next free port (5174 if 5173 is taken)
  and writes it to `public/hot`; use the port it prints.
- **Tests touching the wrong database:** the suite is pinned to sqlite
  `:memory:` via `<server>` entries in `phpunit.xml`; run `php artisan test`
  rather than overriding `DB_CONNECTION`.

## Contribution

If you wish to contribute to Wiki Donate, follow these steps:

1. Fork this repository
2. Create a feature branch: `git checkout -b feature-name`
3. Commit your changes: `git commit -m "Description of changes"`
4. Push to the branch: `git push origin feature-name`
5. Open a pull request

## License

This project is licensed under the MIT License.