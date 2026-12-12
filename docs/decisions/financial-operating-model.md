# PaySplit financial operating model — sandbox implementation

Updated: 12 December 2026

## Product direction

PaySplit receives salary payments on behalf of an employee. The employee's dedicated Paystack collection account receives the salary; funds remain with Paystack under the provider's collection/settlement arrangement while PaySplit coordinates distribution according to the employee's saved rules.

The implementation models Paystack as the provider holding the collected funds and PaySplit as the instruction, allocation and reconciliation layer. This is the product direction for sandbox development. It is not a claim that Paystack provides escrow, trust custody or any particular legal safeguarding structure.

No live-money operations are enabled.

## v1 collection and eligibility

- Each eligible employee is associated with a customer-linked Paystack Dedicated Virtual Account.
- Only a confirmed, available incoming credit associated with that employee's dedicated salary collection account is eligible for salary allocation.
- v1 does not add sender-specific or minimum-incoming-amount conditions; those are outside the PRD scope.
- Expected salary dates are informational and never trigger a split.
- Each confirmed incoming payment is uniquely identified and cannot create duplicate execution. Manual Run Now may act only on eligible, unallocated funds.
- Provider event delivery is not itself proof that funds are available. Payment status and amount/currency must be verified against provider records before allocation.

## Split-rule semantics from PRD v1.2

- A Wallet or Beneficiary has at most one rule.
- Rules may independently be fixed-amount or percentage; mixed rule types can coexist.
- Priority is 1–10, with 1 highest. Rules execute in ascending priority order.
- Equal priorities are ordered by earlier creation time, then stable database ID.
- Percentage requests are calculated against the original confirmed salary amount, not the amount remaining after earlier rules.
- Every allocation must also pass the available-funds check against the amount remaining when its turn arrives.
- Fixed-amount rules are all-or-nothing. If the full amount is unavailable, the rule is skipped; partial fulfilment is not allowed.
- Processing continues after a skipped rule so later, smaller rules can still succeed.
- A skipped rule records the requested amount, available amount and reason.
- Successful allocations must never exceed available funds.
- Unallocated salary remains in the dedicated salary collection account; it is not automatically sent to another destination.
- Percentage arithmetic uses integer basis points and integer minor units. The implementation rounds down to the nearest kobo so rounding cannot create an over-allocation.
- Each execution must retain an immutable snapshot of the rules and destinations used, so later edits/deletions do not rewrite history.

## Wallets and Beneficiaries

- Wallet allocations are internal PaySplit allocations represented by the financial ledger; they are not new incoming income.
- Beneficiary allocations are external payments and must be reconciled against the payout provider's authoritative result.
- Wallet-to-salary-account movement remains conditional on provider support and is not enabled by this decision alone.

## KYC

- Development and automated tests use the existing mock VerificationProvider. Its results are always marked simulated and it is prohibited in production.
- Production provider selection and real BVN/NIN/liveness integration are deferred. This does not block domain, API, sandbox and test development.
- Production restricted actions must require genuine provider-backed approval; a simulated approval must never satisfy production eligibility.

## Production-only gates

The following are deferred from sandbox implementation and remain mandatory before live launch:
- Nigerian legal/compliance review of the actual PaySplit/Paystack funds-flow and safeguarding arrangement.
- Written Paystack confirmation of business-category eligibility, DVA availability, identity checks, settlement semantics and payout/split capabilities.
- Production KYC provider, consent, data-retention and identity-verification design.
- Fees, reversals, refunds, chargebacks, payout failure recovery and reconciliation policy.
- Production credentials, limits, monitoring, incident response and operational controls.

These gates must not be used to block provider-independent sandbox domain work. Live credentials and transfers remain disabled until the gates are satisfied.

## Current sandbox implementation status

- Confirmed salary pay-ins are persisted only after a signed DVA event matches an active collection account and Paystack transaction verification agrees.
- Salary receipt posts debit provider_clearing / credit salary_collection.
- The split engine creates an immutable execution snapshot and posts wallet_balance or beneficiary_payable reclassifications.
- Beneficiary payable is not a bank transfer; payout initiation, transfer callbacks, reversals, fees and provider reconciliation remain unimplemented.
- DVA assignment is deliberately fail-closed until Paystack confirms PaySplit eligibility and the required customer identity-validation path. No simulated KYC result may replace a provider-required identity check.
