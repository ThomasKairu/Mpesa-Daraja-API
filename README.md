# M-PESA Daraja API Integration (Laravel)

A Laravel application that integrates with Safaricom's M-PESA Daraja API. The completed feature is **STK Push (M-PESA Express)**, including request validation and callback processing. Sandbox use is free; production needs a live M-PESA shortcode and normal M-PESA transaction charges apply.

## Status

| Feature | Status |
| --- | --- |
| STK Push request | Done |
| STK Push callback processing | Done |
| Input validation and API error handling | Done |
| Daraja tests | Done |
| C2B | Planned |
| B2C | Planned (needs M-PESA public certificate and initiator credentials) |
| Transaction status | Planned (needs M-PESA public certificate and initiator credentials) |

The C2B, B2C, and transaction-status callback methods in the controller are placeholders and are **not registered as routes**. Do not use them as production endpoints.

## How STK Push works

1. The client sends a payment request with amount, phone, account reference, and description.
2. The server gets an access token from Daraja.
3. The server sends the STK Push request to Daraja.
4. The customer receives a prompt and enters their M-PESA PIN.
5. Safaricom sends the final result to the callback URL.
6. The application stores the result using `CheckoutRequestID` and, on success, the M-PESA receipt number.

The immediate STK Push response is **not** proof of payment. Only the callback result is final.

Official reference: https://developer.safaricom.co.ke/apis/MpesaExpressSimulate

## Requirements

- PHP 8.1 or newer with PDO and OpenSSL extensions
- Composer
- A Daraja sandbox account with consumer key, consumer secret, shortcode, and passkey
- A public HTTPS callback URL when testing callbacks from Safaricom (for example, a tunnel to your local server)

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

Add your Daraja sandbox credentials to `.env`:

```dotenv
APP_URL=https://your-public-domain.example

MPESA_ENV=sandbox
MPESA_CONSUMER_KEY=
MPESA_CONSUMER_SECRET=
MPESA_SHORTCODE=
MPESA_PASSKEY=
MPESA_TRANSACTION_TYPE=CustomerPayBillOnline
MPESA_TIMEZONE=Africa/Nairobi
MPESA_CALLBACK_URL=https://your-public-domain.example/api/payments/callbacks/stk
```

- Use `MPESA_TRANSACTION_TYPE=CustomerPayBillOnline` for a Paybill and `CustomerBuyGoodsOnline` for a Till.
- Never commit real credentials to the repository.
- A local callback URL such as `http://localhost` cannot receive Safaricom callbacks. Use a public HTTPS URL and set `MPESA_CALLBACK_URL` to it.
- Keep `MPESA_ENV=sandbox` for development. Production credentials must be separate.

Verify the routes:

```bash
php artisan route:list --name=mpesa
```

## Routes

| Method | Path | Route name | Purpose |
| --- | --- | --- | --- |
| POST | `/api/payments/stk-push` | `mpesa.stk_push` | Start an STK Push |
| POST | `/api/payments/callbacks/stk` | `mpesa.stk_callback` | Receive the STK Push result from Safaricom |

## Example request

```bash
curl -X POST https://your-public-domain.example/api/payments/stk-push \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "amount": 100,
    "phone": "254712345678",
    "account_reference": "INV-001",
    "transaction_desc": "Invoice 001"
  }'
```

Validation rules:

- `amount`: required integer, minimum 1
- `phone`: required, format `2547XXXXXXXX`
- `account_reference`: required, maximum 12 characters
- `transaction_desc`: required, maximum 13 characters

If Daraja authentication or the STK Push request fails, the endpoint returns HTTP 502 with an `error` message. If input validation fails, it returns HTTP 422.

## Callback handling

`POST /api/payments/callbacks/stk` reads `Body.stkCallback` and:

1. Rejects payloads without `MerchantRequestID`, `CheckoutRequestID`, `ResultCode`, or `ResultDesc` with HTTP 400.
2. Treats `ResultCode: 0` as success and extracts `MpesaReceiptNumber`, `Amount`, `PhoneNumber`, and `TransactionDate` from `CallbackMetadata.Item`.
3. Records other result codes as failed without a receipt.
4. Stores results in the `transactions` table, keyed on `CheckoutRequestID`.
5. Keeps the first final result if Safaricom retries the callback.
6. Logs only safe identifiers and the result code, not the full payload or customer data.

The callback route is public and does not use CSRF protection, because Safaricom calls it directly.

## Tests

Tests use an isolated in-memory SQLite database.

```bash
php artisan test
```

Daraja-specific tests are in `tests/Feature/MpesaStkPushTest.php`. They cover route registration, input validation, access-token failure, STK Push request construction and timestamp, API error handling, sandbox and production base URLs, and successful, cancelled, malformed, and duplicate callbacks.

## Production notes

Before using this in production:

- Complete Safaricom's go-live process and use live credentials.
- Use a live M-PESA shortcode.
- Set a public HTTPS callback URL.
- Set `MPESA_ENV=production`.
- Expect normal M-PESA transaction charges.

## Planned work

- **C2B:** register validation and confirmation URLs and process the payloads.
- **B2C:** add the M-PESA public certificate at `storage/app/public/mpesa_public_cert.cer`, configure initiator credentials, register result and timeout routes, and process results.
- **Transaction status:** configure the initiator and security credential, register result and timeout routes, and test reconciliation.

Do not treat these features as complete until their routes, certificate, callback handling, and tests exist.
