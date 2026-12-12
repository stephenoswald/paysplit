# PaySplit open decisions and implementation gates

Updated: 12 December 2026

This register distinguishes decisions already made for the sandbox build from external dependencies that remain production-only. Live-money operations remain disabled.

## Resolved for v1 sandbox implementation

### 1. Operating model

PaySplit receives salary on behalf of an employee. Each eligible employee has a dedicated Paystack collection account. Collected funds remain with Paystack under the provider's collection/settlement arrangement while PaySplit coordinates allocation and distribution according to user rules.

This is the implementation direction, not a legal assertion that Paystack provides escrow or a particular safeguarding structure. Production legal/provider review remains a launch gate, not a reason to stop sandbox implementation.

### 2. Salary eligibility

- The dedicated salary collection account is the source of eligible salary credits.
- Only a signed, confirmed provider credit that matches an active PaySplit collection account and passes Paystack transaction verification can be recorded.
- v1 does not add sender-specific or minimum-amount rules; those are outside the PRD scope.
- Expected salary dates never trigger allocation.
- A confirmed incoming payment is uniquely identified and can create only one split execution.

### 3. Split semantics

The PRD v1.2 specifies:
- Fixed-amount and percentage rules may coexist as separate destination rules.
- Each Wallet or Beneficiary has at most one rule.
- Priority is 1–10, ascending; earlier-created rules win equal-priority ties.
- Percentages are calculated against the original confirmed salary amount.
- Every rule must still pass the available-funds check against the remaining amount.
- Fixed rules are all-or-nothing. Insufficient rules are skipped, not partially funded.
- Processing continues to later rules after a skip.
- Remaining salary stays in the collection account.
- Integer kobo/basis-point arithmetic is mandatory. The implementation adopts floor-to-kobo rounding to ensure it cannot over-allocate.
- Execution records preserve immutable snapshots of the rules and destinations used.

See docs/decisions/financial-operating-model.md and docs/architecture/ledger-design.md.

### 4. KYC development approach

Use the existing provider-independent VerificationProvider contract and simulated mock provider for local development and automated tests. Mock outcomes remain explicitly simulated and prohibited in production. Production KYC provider selection and genuine BVN/NIN/liveness integration are deferred; this does not block provider-independent sandbox domain work.

No simulated KYC result may satisfy production eligibility or override any identity check required by Paystack.

### 5. Database

The configured MySQL server is running. Laravel connects to the existing paysplit database. A separate paysplit_test database is used for MySQL integration tests. The local .env database selection was not changed.

## Implemented technical work

- Persisted customer-linked collection accounts and incoming salary payments.
- Encrypted collection-account number storage with an application-key HMAC lookup fingerprint.
- Minimal encrypted webhook payload inbox and duplicate-event protection.
- Queued DVA assignment success/failure and charge.success processing.
- Paystack transaction verification before recording a salary payment.
- Double-entry ledger for confirmed salary receipt.
- Deterministic allocation calculator implementing PRD v1.2.
- Immutable split execution and per-rule allocation snapshots.
- Ledger posting for internal Wallet allocations and Beneficiary payable allocations.
- Idempotent business-source posting and model-level immutability for posted journal and split records.
- Ledger balance queries derived from entries and ledger:check invariant command.

## Production-only gates (not sandbox implementation blockers)

1. Obtain qualified Nigerian legal/compliance review of the operating model and the actual safeguarding/custody arrangement.
2. Obtain written Paystack confirmation of PaySplit business-category eligibility, DVA access, identity-validation requirements, settlement semantics and payout/split capabilities.
3. Select a production KYC provider and approve consent, data-retention and deletion requirements.
4. Finalize production fees, reversals, refunds, chargebacks, payout failure recovery, limits and operational reconciliation.
5. Complete production security, monitoring, incident response and operational controls.

Do not enable live credentials, live DVA provisioning or live transfers until these gates are met.

## Remaining technical work

- Customer-facing collection-account provisioning endpoint and durable onboarding/recovery workflow.
- Provider payout adapter, recipient management, transfer initiation and transfer webhook processing.
- Payout-in-flight ledger transitions, refunds, reversals, chargebacks and fee postings.
- Provider statement import and daily reconciliation.
- Transactional outbox for reliable queue dispatch across database commit and queue dispatch.
- Manual Run Now against eligible unallocated salary balance.
- Transaction history, receipts, statements and finance/admin audit workflows.
- Complete MySQL concurrency tests for simultaneous event processing and split execution.
- Complete a real Paystack test webhook delivery through a publicly reachable HTTPS endpoint.
- Keep the real KYC provider integration deferred as requested.

## Safety and implementation rules

- No floating-point money.
- No balance mutation without a ledger posting.
- Posted ledger entries are immutable; correct with reversals/adjustments.
- No duplicate processing of provider events, pay-ins or split executions.
- No blind payout retry after an uncertain provider outcome.
- No expected-date-triggered disbursement.
- No simulated KYC approval in production.
- No live-money operation until production-only gates are complete.
