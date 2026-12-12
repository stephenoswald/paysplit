# Production data protection and incident response

Status: implementation guidance, pending approval by Nigerian counsel, the privacy lead, and Paystack.
Last reviewed: 12 December 2026.

This document is an operational draft. It does not establish legal retention periods or constitute legal advice. Production must remain disabled until the approvals and controls listed below are recorded.

## Data inventory and handling

| Data | Purpose | Storage and access |
|---|---|---|
| Name, email, phone | Account, customer and support operations | User record; restrict staff access; do not include in logs |
| Bank account number | Collection and payout routing | Encrypted at rest; API responses and logs must mask it |
| BVN and identity documents | Paystack KYC only | Send directly to the provider; do not persist in PaySplit or logs |
| Provider customer, recipient and transfer IDs | Reconciliation and payout processing | Persist identifiers and status; never persist secret keys |
| Webhook payload | Verify and process provider events | Encrypted inbox; inspect metadata only; keep payload out of operator output |
| Ledger and payment history | Financial accounting and customer statements | Immutable; correct with compensating entries, not deletion |

Use TLS in transit, least-privilege account access, secret rotation, encrypted backups, and separate test and production credentials. Never place payment data, credentials, BVN, full account numbers, or raw webhook payloads in application logs, support tickets, or analytics.

## Consent and privacy workflow

Before collection or disclosure, show a versioned privacy notice describing data categories, purposes, Paystack and other recipients, retention, user rights, and support contact. Record the notice version, user, timestamp, and consent scope. Collect only fields required for the requested flow. Explain that withdrawal may stop collection or payout services while legally required financial records remain retained.

Provide authenticated access and correction requests. Route deletion requests to privacy review; do not delete immutable ledger records or provider evidence until retention and legal-hold rules have been approved. Record the decision and any retained categories. Do not use real BVN or bank details in local development or automated tests.

## Retention schedule requiring approval

No retention windows are assigned here because the legal and accounting periods have not been approved. Before launch, the privacy lead and counsel must set and document periods for:

- inactive accounts and profile data;
- KYC and provider identifiers;
- webhook payloads and operational logs;
- customer support and consent evidence;
- payment, payout, ledger and reconciliation records;
- backups and exported reports.

Implement automated deletion or anonymization jobs only after those periods, exceptions, legal holds, and audit requirements are approved. Financial records requiring retention must be access-restricted and separated from ordinary profile data where practical.

## Incident response

1. **Detect and record:** open a restricted incident record with discovery time, reporter, affected systems, and initial evidence. Do not copy secrets or full customer data into the ticket.
2. **Contain:** disable affected credentials or integrations, restrict compromised accounts, and pause the affected queue or money movement. Keep all payout controls fail-closed.
3. **Preserve evidence:** retain relevant encrypted webhook IDs, correlation IDs, audit records, deployment versions, and access logs. Avoid editing ledger entries or deleting evidence.
4. **Assess:** identify affected data and users, time window, provider, financial exposure, and whether a transfer is pending or uncertain. Verify transfer status with the provider before retrying.
5. **Escalate:** notify the security/privacy lead, finance owner, legal counsel, and Paystack through approved channels. Counsel determines regulatory and customer notification duties and timing.
6. **Recover:** rotate credentials, restore from verified backups if needed, reconcile provider statements and the ledger, and resume queues gradually after approval.
7. **Close:** document root cause, customer impact, remediation, approvals, and follow-up actions. Add regression coverage and review alert thresholds.

## Launch gates

- Appoint named security, privacy, finance, and incident commanders with an on-call path.
- Approve the retention schedule, privacy notice, consent text, access process, and deletion/hold process.
- Verify backups and restore procedure; test credential rotation and provider incident contacts.
- Configure alert delivery and escalation; scheduled command output alone is not an alert destination.
- Approve provider eligibility, legal/compliance review, and production money-movement controls.
- Run a tabletop incident exercise and record actions before handling live customer funds.
