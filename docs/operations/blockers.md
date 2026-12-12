# PaySplit remaining blockers and decisions

Updated: 12 December 2026

This log records work that cannot be truthfully marked complete yet, the evidence, and the action that unblocks each item.

## External provider and environment blockers

### Paystack Test-mode DVA eligibility

- **Evidence:** A genuine Test-mode DVA assignment returned HTTP 403 with message: Dedicated NUBAN is not available for your business. The local collection account remains inactive with no account number, assignment timestamp, or DVA verification timestamp.
- **Effect:** No genuine DVA-funded salary receipt or end-to-end collection test can be completed.
- **Unblock:** Paystack must confirm/enable DVA eligibility for the integration. Re-run only with sk_test_ credentials after confirmation.

### Public webhook delivery

- **Evidence:** The app is being run on localhost, which Paystack cannot call; no configured public HTTPS callback and dashboard setup were available in this session.
- **Effect:** Local signature, inbox, and worker tests pass, but a genuine provider-to-app webhook delivery has not been observed.
- **Unblock:** Deploy a temporary or permanent HTTPS endpoint, configure the Paystack Test-mode webhook URL, and send a genuine Test-mode event.

### Real KYC sandbox integration

- **Evidence:** The code has a provider-independent verification contract and a local mock, but no real Nigeria KYC provider adapter or sandbox credentials are configured. The Backend Engineer brief requires a real sandbox integration, including BVN/NIN and liveness where required.
- **Effect:** KYC and liveness verification requirements are not met; the local mock cannot validate real provider status mapping or eligibility controls.
- **Unblock:** Select an approved provider, obtain test credentials and supported test identity fixtures, and approve privacy/retention requirements before integrating it.

### API deployment

- **Evidence:** No deployed API URL or hosting configuration is present in the project; verification is local.
- **Effect:** The required live API deliverable and hosted end-to-end demonstration are incomplete.
- **Unblock:** Select an available free host, configure its database, queue, secrets and public HTTPS URL, then deploy and verify the API.

### MySQL concurrency verification

- **Evidence:** PHP has pdo_mysql, but no local MySQL/MariaDB service was found. Current automated verification uses SQLite.
- **Effect:** Concurrency behavior against MySQL locking and isolation semantics has not been exercised.
- **Unblock:** Provide an isolated MySQL test database/service and run the concurrency suite there. Do not point concurrency tests at a live or shared database.

### Static analyzer package download

- **Evidence:** The locked Larastan package is absent from vendor/. Composer installation stalled because DNS resolution for repo.packagist.org failed. Composer validation passes; phpstan.neon and a PHPStan workflow step are configured.
- **Effect:** Local static analysis and execution of that workflow step remain unverified.
- **Unblock:** Restore Packagist DNS/network access, install the locked dependency, run the configured analysis locally, and confirm the CI workflow completes.

### Provider statement import sample

- **Evidence:** No genuine Paystack Test-mode settlement or transaction statement export was available in the repository or account session.
- **Effect:** The import schema and reconciliation matching rules cannot be verified against the provider's actual export format.
- **Unblock:** Supply a redacted genuine Test-mode export and approve the matching and exception rules before implementation.

### Alert delivery configuration

- **Evidence:** Financial queue and webhook thresholds are evaluated by the scheduled inspection command, but no operations alert destination or credentials are configured.
- **Effect:** Threshold breaches are visible in command output/logging; no external on-call notification is sent.
- **Unblock:** Operations chooses and configures an approved alert destination and delivery credentials.

## Decisions needed before safe completion

### Salary chargebacks and provider fees

- Payout reversal accounting is implemented and tested. A salary chargeback can arrive after allocations have been spent; the recovery policy (negative wallet/beneficiary balances, collection freeze, employer recovery, or write-off) is not defined. Provider fee rates and fee allocation are also unapproved.
- **Unblock:** Finance and product owners approve chargeback recovery behavior and the exact fee source/accounting. Then implement compensating journals and tests.

### Manual Run Now

- A salary payment currently has one immutable split execution, and percentage rules are based on original salary. The meaning of Run Now for already-split, partially allocated salary is not specified.
- **Unblock:** Decide whether Run Now runs only before the first execution or creates a second execution on the remaining balance, and how fixed/percentage rules apply to that second run.

### Production privacy approvals

- Draft privacy, retention, consent, and incident-response procedures are in docs/operations/data-protection-and-incident-response.md.
- **Effect:** Retention periods, privacy notice text, named data owners, alert destinations, and legal holds have not been approved. No deletion job or live alert channel should be inferred from the draft.
- **Unblock:** Privacy lead and counsel approve the policy values and owners; operations configures alert delivery and runs a tabletop exercise.

### Staff roles and dual control

- No staff authorization matrix, named admin/finance operators, or defined intervention action types currently exist.
- **Unblock:** Product/finance/security owners approve role permissions, intervention types, required evidence, and review/expiry rules before sensitive actions are exposed.

## Deferred live-money gate

Live collection and payout remain disabled. Production activation requires written Paystack eligibility and product capability confirmation, legal/compliance approval, production KYC selection, approved operations and monitoring, and a separate launch review. No live credentials were used.
