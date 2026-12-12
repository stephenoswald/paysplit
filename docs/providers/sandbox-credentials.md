# Provider configuration and sandbox integration

PaySplit uses Laravel Sanctum for application authentication. KYC identity verification is separate from application login.

## Current provider decisions

- **Payments and salary collection: Paystack test mode.** The payment gateway and collection-account adapter use server-side test credentials.
- **KYC: provider selection deferred.** The provider-independent VerificationProvider contract and local mock are used for development and automated tests only.
- **Local KYC simulation:** Every mock result includes simulated=true. The mock is prohibited in production and cannot satisfy genuine identity requirements.
- **Production:** Paystack payment and collection-account API operations are explicitly blocked. Do not configure live keys or accept real customer funds.

## Environment variables

| Variable | Purpose |
|---|---|
| PAYSTACK_PUBLIC_KEY | Matching Paystack test public key (pk_test_...) |
| PAYSTACK_SECRET_KEY | Matching Paystack test secret key (sk_test_...) |
| PAYSTACK_WEBHOOK_SECRET | Test-mode webhook signing secret (whsec_...); separate from API secret |
| PAYSTACK_BASE_URL | Optional API base URL; defaults to https://api.paystack.co |
| KYC_DRIVER | Local-only mock until a real provider is selected |
| KYC_MOCK_OUTCOME | Local simulated outcome |

The local .env must not be committed. Keep Paystack public/secret keys from the same mode. Never place secret keys or webhook signing secrets in frontend variables.

## Implemented Paystack slice

- Server-side transaction initialization and verification adapters.\n- Test-only Paystack transfer adapter for bank-account resolution, recipient creation, transfer initiation and transfer verification. It validates provider response references and only accepts test API keys.
- Customer creation and lookup.
- DVA requery.
- Webhook endpoint POST /api/v1/webhooks/paystack.
- Raw-body signature verification using Paystack-Signature and the configured signing secret, with a 300-second timestamp tolerance and rotation signature support.
- Legacy X-Paystack-Signature verification only when the new header is absent.
- Encrypted webhook payload inbox with minimal allowlisted fields and duplicate-event protection.
- Signed customeridentification webhooks are the primary identity-confirmation path; successful confirmation records its source and timestamp.
- Local Test-mode fallback fetches the customer and confirms identity only when Paystack returns domain=test and identified=true.
- Identity confirmation is separate from DVA assignment. A durable outbox dispatches the assignment worker after confirmation.
- DVA assignment uses an atomic claim, checks Fetch Customer for an existing account before assignment, and checks again before activating the collection account.
- Queued handling for DVA assignment success/failure and DVA charge.success events.
- Webhook processing, DVA assignment and salary split dispatch use durable queue/outbox paths.
- Incoming DVA charges are verified through Paystack's transaction verification endpoint and matched to an active PaySplit collection account before a salary-payment record is created.
- Double-entry ledger posting for confirmed salary receipt and internal split allocations.
- Deterministic allocation and immutable split execution snapshots.

## Dedicated Virtual Accounts (DVA)

The salary collection workflow is designed around customer-linked Paystack DVAs, not generic one-off checkout initialization.

The adapter supports customer creation, customer lookup, local Test-mode identity reconciliation and DVA requery. Test-bank assignment runs only after Paystack confirms customer identity. Production DVA assignment remains disabled.

When Paystack cannot reach a localhost webhook, run `php artisan paystack:customer:reconcile-identity {collectionAccountId}`. This command is restricted to local/testing environments with an `sk_test_` key. It reads Fetch Customer and does not treat a missing or pending identity result as verified.

Paystack's [Validate Customer guide](https://paystack.com/docs/v2/payments/channels/dedicated-virtual-accounts/validate-customer) currently shows a 12-digit BVN test value, but the Test API rejected it with HTTP 400 and required 11 digits. The sandbox command now uses synthetic 11-digit test data; Paystack accepted the identity submission.

A genuine Test-mode assignment request returned HTTP 403 with Paystack's message: “Dedicated NUBAN is not available for your business.” Paystack must confirm or enable business eligibility before this integration can receive a DVA. The local collection account is marked failed and was not activated.

No simulated KYC result may be represented as real provider validation. The sandbox walkthrough uses synthetic customer and test identity data only. Do not use real BVN/NIN or other personal identification data until eligibility, consent and retention requirements are approved.

## Important processing boundaries

- A webhook event is not trusted as a balance update by itself. The signed event is retained, then the transaction is verified against Paystack.
- Unknown account references are retained as unmatched for reconciliation.
- Amount, currency, transaction reference, provider transaction ID and customer ownership must match.
- Duplicate events and duplicate provider payment references do not create duplicate salary-payment records.
- Salary-payment persistence and ledger posting do not themselves initiate a bank payout.
- Beneficiary allocations are recorded as beneficiary_payable liabilities; no transfer is sent yet.
- Run a worker for asynchronous processing: php artisan queue:work --queue=payments,splits,default.

## Webhook delivery test

The local webhook receiver and automated signature tests pass. Actual Paystack delivery requires:
1. A publicly reachable HTTPS endpoint.
2. The endpoint URL configured in the Paystack test dashboard.
3. A Paystack test delivery or a valid sandbox DVA transfer.
4. Confirmation that the endpoint returns HTTP 200 and the event is processed once.

The Browser Bridge is currently unavailable, so the Paystack dashboard URL cannot be configured through the connected browser. Do not use live credentials or live transfers for this test.

## Production-only gates

- Nigerian legal/compliance review of the actual funds-flow and safeguarding arrangement.
- Written Paystack confirmation of business-category eligibility, DVA access, identity-validation requirements and settlement/payout capabilities.
- Genuine production KYC provider, consent and retention design.
- Fees, reversals, refunds, chargebacks, payout failure recovery and reconciliation.
- Production credentials, limits, monitoring and operational controls.

These gates do not block provider-independent sandbox domain implementation. No live-money operation is enabled.
