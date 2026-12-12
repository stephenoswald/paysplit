# PaySplit API

PaySplit is a backend-only salary allocation service. It exposes a Laravel JSON API under `/api/v1`; web and mobile clients are outside this project.

## Current state and safety boundary

The repository includes Paystack Test-mode customer identity reconciliation, signed webhook processing, persisted collection accounts and salary payments, balanced ledger postings, immutable split execution, a test-mode payout lifecycle, financial history/balance APIs, idempotent in-app notifications, outbox replay/inspection, and queue health thresholds.

A genuine Paystack Test-mode DVA assignment returned HTTP 403: “Dedicated NUBAN is not available for your business.” No collection account is activated until Paystack confirms eligibility and Fetch Customer verifies the assigned DVA. Live collection and payout operations are disabled. Provider and policy blockers are recorded in [docs/operations/blockers.md](docs/operations/blockers.md).

The onboarding API is Test-mode only. It presents a versioned disclosure, requires consent, and sends submitted identity data directly to Paystack. PaySplit stores only an HMAC of those identity fields; never use real BVN/account details in development or automated tests.

## Requirements and local setup

- PHP 8.3+ and Composer
- SQLite is the simplest local database. MySQL concurrency behavior still needs separate integration verification.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File -Force database/database.sqlite
php artisan migrate
php artisan serve
```

Set matching Paystack Test-mode keys in the untracked `.env`. Never commit credentials, customer data, BVNs or raw provider payloads.

## Verification

```powershell
php artisan test
vendor/bin/pint --test
php artisan ledger:check
php artisan financial:inspect
```

The backend CI workflow validates Composer and OpenAPI, checks PHP syntax and formatting, runs static analysis, and runs migrations and tests against clean SQLite. There is no frontend in this project. A public HTTPS endpoint and Paystack dashboard configuration are needed for a genuine webhook delivery test.

## Authentication and customer endpoints

Customer resources require a valid Sanctum bearer token and verified email. All customer reads are owner-scoped.

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/api/v1/auth/register`, `/api/v1/auth/login` | Register and sign in |
| GET | `/api/v1/collection-account/onboarding/notice` | Read the Test-mode identity disclosure |
| POST | `/api/v1/collection-account/onboarding` | Start or resume idempotent identity onboarding |
| GET | `/api/v1/collection-account` | Read collection-account status and masked details |
| GET | `/api/v1/dashboard/summary` | Expected salary date, ledger-derived balances, month totals and recent activity |
| GET | `/api/v1/salary-payments` | Filterable, paginated salary history (`status`, `from`, `to`, `search`, `per_page`) |
| GET | `/api/v1/salary-payments/{uuid}` | Read a salary payment and linked split result |
| GET | `/api/v1/salary-payments/{uuid}/receipt` | Download a JSON receipt |
| GET | `/api/v1/statements.csv?from=YYYY-MM-DD&to=YYYY-MM-DD` | Download a reconciled CSV statement |
| GET | `/api/v1/account/data-export` | Download the authenticated user's own profile and financial data as JSON (sensitive account numbers stay masked) |
| GET | `/api/v1/split-executions` | Filterable, paginated split history with masked destination snapshots |
| GET | `/api/v1/split-executions/{uuid}` | Read a split execution and masked allocation details |
| GET | `/api/v1/wallets/{uuid}/balance` | Ledger-derived wallet balance |
| GET | `/api/v1/beneficiaries/{uuid}/balance` | Payable, in-flight, reserved and available balances |
| POST | `/api/v1/beneficiaries/{uuid}/resolve` | Confirm bank details and create a Test-mode recipient |
| GET, POST | `/api/v1/payout-transfers` | List payouts or submit an idempotent Test-mode payout |
| GET | `/api/v1/payout-transfers/{uuid}` | Read payout status |
| GET | `/api/v1/notifications` | Read in-app financial notifications |
| PATCH | `/api/v1/notifications/{uuid}/read` | Mark an owned notification as read |
| GET, PATCH | `/api/v1/notification-preferences` | Read or update per-event in-app and email preferences (email delivery is not enabled yet) |
| GET, PUT | `/api/v1/profile` | Read profile or set optional `expected_salary_day` (1–31); expected dates never initiate payments |
| GET, POST | `/api/v1/wallets`, `/api/v1/beneficiaries`, `/api/v1/split-rules` | Manage owned destinations and split rules |

Money is stored as integer kobo and returned as decimal strings. Beneficiary and collection-account numbers are encrypted at rest and masked in API responses. Payout requests require an `Idempotency-Key` header.

## Tool choices

- PHP 8.3 and Laravel 13 provide the API, validation, queue, database transactions and scheduled commands in one backend stack.
- Laravel Sanctum provides bearer-token authentication for API clients.
- SQLite is used for local automated tests because it runs without a separate database service; MySQL locking behavior has not yet been verified.
- Paystack Test mode is the payment sandbox for customer identity, dedicated collection accounts, incoming-payment webhooks and beneficiary payouts. Live credentials and live transfers are disabled. Test-mode DVA provisioning is currently blocked by Paystack business eligibility.
- Provider contracts keep the allocation and ledger core independent of payment vendors. KYC currently has only a local mock; selecting and integrating a real provider remains outstanding.
- PHPUnit tests, Pint formatting, OpenAPI linting and PHPStan/Larastan checks are configured for backend verification; local static analysis is pending dependency network access.

## Operations

- `php artisan outbox:dispatch` dispatches due durable messages. The scheduler runs it every minute.
- `php artisan financial:inspect` reports queue backlog, stale claims, webhook states and failed jobs. Configure thresholds with `OPS_MAX_*` values.
- `php artisan financial:inspect outbox` and `financial:inspect webhook` list safe metadata only; focused inspection takes a record ID.
- Replay is console-only and requires `financial:inspect outbox ID --replay --confirm` or `financial:inspect webhook ID --replay --confirm`. Webhook replay is limited to retained Paystack payloads in failed/unmatched states.
- `php artisan ledger:check` checks ledger invariants.

Scheduled metrics are reported through Laravel's configured logging/error-reporting path. Operations must configure a real alert destination before launch.

## Documentation

- [TODO and verification status](TODO.md)
- [OpenAPI contract](docs/api/openapi.yaml)
- [API quickstart](docs/api/quickstart.md)
- [Architecture overview](docs/architecture/overview.md)
- [Data protection and incident-response draft](docs/operations/data-protection-and-incident-response.md)
- [Tracked blockers](docs/operations/blockers.md)
- [GitHub Actions workflow](.github/workflows/ci.yml)

Production release remains blocked on Paystack eligibility, legal/compliance approval, genuine KYC selection, approved chargeback/fee policy, privacy and retention approvals, staff authorization controls, MySQL integration verification, real webhook delivery, and operational alert setup.
