# PaySplit API quickstart (PowerShell)

Start the local server:

```powershell
php artisan serve
```

Register a synthetic test user:

```powershell
$base = 'http://127.0.0.1:8000/api/v1'
$register = Invoke-RestMethod -Method Post -Uri "$base/auth/register" -ContentType 'application/json' -Body (@{
  first_name = 'Ada'
  last_name = 'Okafor'
  email = 'ada@example.test'
  password = 'StrongPassword123!'
  password_confirmation = 'StrongPassword123!'
} | ConvertTo-Json)
$token = $register.data.token
```

The verification link is delivered through the configured mailer (the local log mailer writes it to the Laravel log). Open the signed link, then sign in to obtain a fresh token:

```powershell
$login = Invoke-RestMethod -Method Post -Uri "$base/auth/login" -ContentType 'application/json' -Body (@{
  email = 'ada@example.test'
  password = 'StrongPassword123!'
} | ConvertTo-Json)
$token = $login.data.token
$headers = @{ Authorization = "Bearer $token"; Accept = 'application/json' }
```

Create a wallet:

```powershell
$wallet = Invoke-RestMethod -Method Post -Uri "$base/wallets" -Headers $headers -ContentType 'application/json' -Body (@{
  name = 'Emergency fund'
  category = 'savings'
  target_amount = '250000.00'
} | ConvertTo-Json)
$wallet.data
```

Create a beneficiary (use synthetic sandbox data only):

```powershell
$beneficiary = Invoke-RestMethod -Method Post -Uri "$base/beneficiaries" -Headers $headers -ContentType 'application/json' -Body (@{
  name = 'Family support'
  category = 'family'
  bank_name = 'Example Bank'
  bank_code = '000'
  account_number = '0123456789'
  account_name = 'Ada Okafor'
} | ConvertTo-Json)
$beneficiary.data
```

Create a fixed wallet allocation rule:

```powershell
$rule = Invoke-RestMethod -Method Post -Uri "$base/split-rules" -Headers $headers -ContentType 'application/json' -Body (@{
  name = 'Monthly savings'
  wallet_uuid = $wallet.data.id
  allocation_type = 'fixed'
  amount = '50000.00'
  priority = 1
} | ConvertTo-Json)
$rule.data
```

List wallets and rules:

```powershell
Invoke-RestMethod -Method Get -Uri "$base/wallets" -Headers $headers
Invoke-RestMethod -Method Get -Uri "$base/split-rules" -Headers $headers
```

Sign out and revoke this token:

```powershell
Invoke-RestMethod -Method Post -Uri "$base/auth/logout" -Headers $headers
```

A registration token is verification-limited. Customer resources require verified email. Never use real bank details or live payment credentials in these examples.

## Provider integration notes

Paystack operations are Test-mode only. Customer identity webhooks are the primary signal; Test-mode Fetch Customer is the localhost reconciliation fallback. DVA assignment is a separate queued step. A collection account is activated only after Fetch Customer confirms the matching assigned, active NGN DVA. The webhook endpoint is POST /api/v1/webhooks/paystack.

For a real webhook delivery test, configure PAYSTACK_WEBHOOK_SECRET separately from PAYSTACK_SECRET_KEY and use a publicly reachable HTTPS development endpoint configured in the Paystack Test-mode dashboard. Signed local webhook tests pass. A genuine provider-to-localhost delivery has not been completed.

The onboarding disclosure is GET /api/v1/collection-account/onboarding/notice. Start or resume onboarding with POST /api/v1/collection-account/onboarding, an Idempotency-Key header, explicit consent, and test identity data authorized for sandbox use. The request sends BVN/account number to Paystack Test mode; PaySplit does not persist those values. Paystack Fetch Customer by email is used to recover an uncertain customer-create outcome before another create request. The current account's Test-mode DVA assignment returned HTTP 403, “Dedicated NUBAN is not available for your business,” so no DVA is activated.

KYC_DRIVER=mock remains development-only and never proves identity. No live credentials, live collection, or live payout are enabled. See docs/operations/blockers.md for external and policy blockers.