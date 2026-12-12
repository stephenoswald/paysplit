# PaySplit ledger design

Updated: 12 December 2026  
Scope: v1 NGN sandbox accounting model. This is a technical control ledger, not a legal opinion on ownership, custody or safeguarding.

## Principles

- Store every amount as integer minor units and every journal with an explicit currency.
- Every posted journal transaction must balance: total debits equal total credits.
- Posted transactions, entries, split executions and allocation snapshots are immutable. Correct mistakes with new compensating records.
- Every business source is posted idempotently using a unique source type/source ID and a unique reference.
- Balances are derived from posted entries; there is no independently mutable wallet or salary balance field.
- Provider clearing balances and customer liability balances are separate controls and must be reconciled against Paystack statements.
- A ledger posting does not itself mean a provider payout was sent.

## Account types

| Account code | Type | Scope | Purpose |
|---|---|---|---|
| provider_clearing | Asset | Paystack / NGN | Control account for funds held in the Paystack provider balance |
| salary_collection | Liability | User / NGN | Unallocated salary amount owed/available to the employee |
| wallet_balance | Liability | Wallet / NGN | Amount internally allocated to a user's wallet |
| beneficiary_payable | Liability | Beneficiary / NGN | Amount allocated and awaiting external payout |

Account keys are stable and unique. User, wallet and beneficiary liability accounts are created when first needed.

## Journal directions

### Confirmed salary received

When a signed DVA charge.success event is matched to an active collection account and the Paystack transaction verification matches the event:

- Debit provider_clearing.
- Credit the employee's salary_collection.

This records the provider-held funds and the corresponding customer liability. It does not imply that PaySplit has legal custody or that the funds are available for withdrawal outside the provider arrangement.

### Wallet allocation

For a successful wallet allocation:

- Debit salary_collection.
- Credit the destination wallet_balance.

This is an internal reclassification. It does not send a bank transfer.

### Beneficiary allocation

For a successful beneficiary allocation:

- Debit salary_collection.
- Credit the destination beneficiary_payable.

This records the amount due to the beneficiary. It does not yet initiate a transfer.

### Future successful beneficiary payout

Once Paystack confirms a payout:

- Debit beneficiary_payable.
- Credit provider_clearing.

The payout reference must be linked to the original allocation and must be posted exactly once.

### Future payout failure

A definitive failure before provider funds leave the Paystack balance requires no provider-clearing credit. If an earlier journal moved the amount into a separate payout-in-flight liability, release it with a new compensating journal. Never delete the original attempt.

### Future reversal

A reversal is a new journal with the exact opposite debit/credit directions of the original movement and a link to the original transaction. Posted history is never rewritten.

### Future fees

Fees must use explicit fee accounts and a documented payer policy. Do not infer whether fees reduce salary, a beneficiary amount or PaySplit revenue. Fee policy is not implemented yet.

### Future wallet-to-salary movement

- Debit wallet_balance.
- Credit salary_collection.

This must be a separate idempotent business operation, not a direct balance edit.

## Implemented services

- LedgerPostingService posts salary receipt and split allocations atomically.
- Salary receipt posting is idempotent by salary_payment source.
- Split allocation posting is idempotent by split_execution source.
- Account balances are derived from ledger entries using normal debit/credit balance rules.
- LedgerInvariantChecker checks every journal, every account balance and invalid entry directions.
- The ledger:check command reports invariant failures.
- Ledger transactions, entries, split executions and allocation records reject model-level updates and deletes.

## Not yet implemented

- Provider payout initiation and transfer callbacks.
- Payout-in-flight account and payout journal transitions.
- Refunds, reversals and chargebacks.
- Fees, taxes and revenue recognition.
- Provider statement import and daily reconciliation.
- A durable transactional outbox for queue dispatch.
- Administrative adjustment workflow with dual control.

## Reconciliation

The provider_clearing account is a control account, not the provider's authoritative balance. A reconciliation process must compare:
1. Paystack's provider-side balance/settlement report.
2. PaySplit's provider_clearing ledger balance.
3. The sum of customer liabilities (salary_collection + wallet_balance + beneficiary_payable), adjusted for valid in-flight provider movements and fees.

A mismatch must create an exception for review; it must not be auto-corrected by editing ledger balances.
