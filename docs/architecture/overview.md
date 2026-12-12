# PaySplit architecture overview

**Status:** Current-state documentation, 12 December 2026  
**Scope:** Laravel API repository and sandbox provider integration. Production financial operations remain disabled.

## Current application shape

| Area | Current implementation |
|---|---|
| HTTP/API | Versioned routes under /api/v1; JSON error rendering |
| Authentication | Sanctum bearer tokens, email verification, password reset |
| Customer resources | Owner-scoped profile, wallets, beneficiaries and split rules |
| Sensitive data | Beneficiary and collection-account numbers encrypted at rest; account numbers masked in responses |
| Verification | Provider contract with simulated local mock; mock prohibited in production |
| Collections | Paystack customer create/lookup, test-mode DVA assignment with test-bank, DVA requery adapter |
| Payments | Paystack transaction initialize/verify and test-only bank transfer adapter; no customer payout endpoint or transfer lifecycle yet |
| Webhooks | Timestamped signature validation, encrypted minimal payload inbox, duplicate-event protection and queued processing |
| Salary pay-ins | Persisted collection accounts and salary payments; DVA charge.success is verified against Paystack before posting |
| Allocation | Deterministic calculator implementing PRD v1.2; immutable execution and allocation snapshots |
| Ledger | Double-entry journal for salary receipt and internal wallet/beneficiary allocations; immutable postings and invariant checker |
| Operations | Health/readiness endpoints, request correlation IDs, database queues and ledger:check |
| Persistence | Local MySQL configured and running; SQLite and MySQL test databases |

## Current inbound salary and allocation flow

1. PaySplit creates a Paystack customer and requests a test DVA using test-bank.
2. The asynchronous assignment webhook is matched to the local pending collection account.
3. Account details are encrypted at rest; account-number matching uses an HMAC fingerprint derived with the application key.
4. A signed charge.success event is accepted into the encrypted webhook inbox.
5. The payments queue worker matches the event to an active collection account and verifies the transaction reference with Paystack.
6. Amount, currency, reference, provider transaction ID and customer ownership are compared before a SalaryPayment is recorded.
7. The salary payment is journaled: debit provider_clearing; credit the employee's salary_collection liability.
8. A separate splits queue job creates one immutable SplitExecution for the salary payment, snapshots the applicable rules and destination display data, calculates allocations and posts internal ledger reclassifications.
9. Wallet allocations credit wallet_balance. Beneficiary allocations credit beneficiary_payable. Neither operation sends an external bank transfer.
10. Remaining unallocated salary stays in salary_collection.

Duplicate provider references, transaction IDs, webhook events and split executions cannot create duplicate logical postings.

## Split-rule semantics

The SplitAllocationCalculator implements PRD v1.2:
- Active rules are ordered by priority, then creation time, then ID.
- Fixed and percentage rules can coexist.
- Percentages use the original confirmed salary amount.
- Each rule is checked against remaining available funds.
- Fixed allocations are all-or-nothing.
- An insufficient rule is skipped and later rules continue.
- Percentage calculations use integer basis points and floor-to-kobo rounding.
- The result includes requested, available, allocated and remaining amounts.
- The calculator itself never moves money.

## Ledger model

- provider_clearing is the provider-held funds control account.
- salary_collection is the employee's unallocated salary liability.
- wallet_balance is an internal wallet liability.
- beneficiary_payable is an amount allocated and awaiting an external payout.
- Salary receipt and split allocation journals are balanced and idempotent.
- Posted ledger transactions, entries, split executions and allocation records reject model-level updates and deletes.
- Balances are derived from entries, not mutable balance columns.
- Run php artisan ledger:check to detect unbalanced journals, negative account balances and invalid entry directions.

See docs/architecture/ledger-design.md for debit/credit treatment and future payout/reversal/fee entries.

## Implemented security boundaries

- Customer-resource queries are scoped to the authenticated owner.
- Email verification is required for customer profile and resource routes.
- Beneficiary and collection-account numbers are encrypted at rest.
- Collection-account number lookup uses an HMAC fingerprint, not a plain hash.
- Paystack webhook signatures are checked against the raw request body before persistence.
- Timestamped signatures enforce the 300-second tolerance and validate all supplied v1 signatures.
- Legacy X-Paystack-Signature is accepted only when the new header is absent.
- Webhook payload persistence is encrypted and allowlisted; payer name and payer account number are excluded.
- Unknown account references are retained as unmatched.
- Incoming DVA payments are verified with Paystack before ledger posting.
- Paystack API operations remain test-key-only and are blocked in production.
- Mock KYC is prohibited in production and cannot satisfy genuine identity verification.

## Not yet implemented

- Customer-facing collection-account provisioning endpoint and durable onboarding workflow.
- Payout lifecycle orchestration using the test-only Paystack transfer adapter: recipient persistence, transfer records, transfer webhook processing and ledger settlement.
- Payout-in-flight accounting, refunds, reversals, chargebacks and fee postings.
- Provider statement import and daily reconciliation.
- Transactional outbox for reliable dispatch across database commit and queue dispatch.
- Manual Run Now across unallocated salary balance.
- Customer transaction history, receipts and statements.
- Admin/finance roles and audited operational interventions.
- Real KYC provider integration.

## Production-only release gates

- Nigerian legal/compliance review of the actual funds-flow and safeguarding arrangement.
- Written Paystack confirmation of business-category eligibility, DVA access, identity-validation requirements and settlement/payout capabilities.
- Genuine production KYC provider, consent and retention design.
- Production fees, reversals, refunds, chargebacks, payout failure recovery, limits and reconciliation.
- Production credentials, monitoring, incident response and operational controls.

These gates do not block provider-independent sandbox implementation. No live-money operations are enabled.

## Operational notes

- GET /up is Laravel's application-bootstrap health route.
- GET /api/v1/health is API liveness only.
- GET /api/v1/ready checks database connectivity only.
- API responses include X-Request-ID and log context.
- Run php artisan queue:work --queue=payments,splits,default for asynchronous webhook and split processing.
- The ledger:check command checks the local journal invariants.
- A real Paystack webhook delivery still requires a publicly reachable HTTPS URL configured in the Paystack test dashboard.
