# M-PESA Daraja API Integration (Laravel)

A Laravel application that integrates with Safaricom's M-PESA Daraja API. The completed feature is **STK Push (M-PESA Express)**, including request validation and callback processing. Sandbox use is free; production needs a live M-PESA shortcode and normal M-PESA transaction charges apply.

## Status

| Feature | Status |
| --- | --- |
| STK Push request | Done |
| STK Push callback processing | Done |
| Input validation and API error handling | Done |
| Daraja tests | Done |
| C2B | Implemented; sandbox callback verification pending |
| B2C | Planned (needs M-PESA public certificate and initiator credentials) |
| Transaction status | Planned (needs M-PESA public certificate and initiator credentials) |

The B2C and transaction-status callback methods in the controller are placeholders and are **not registered as routes**. Do not use them as production endpoints.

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
# Sandbox C2B uses the test shortcode 600000; leave unset to use MPESA_SHORTCODE
MPESA_C2B_SHORTCODE=
MPESA_PASSKEY=
MPESA_TRANSACTION_TYPE=CustomerPayBillOnline
MPESA_TIMEZONE=Africa/Nairobi
MPESA_CALLBACK_URL=https://your-public-domain.example/api/payments/callbacks/stk
# Optional: explicit C2B callback URLs; leave unset to build them from APP_URL
MPESA_C2B_VALIDATION_URL=
MPESA_C2B_CONFIRMATION_URL=
```

- Use `MPESA_TRANSACTION_TYPE=CustomerPayBillOnline` for a Paybill and `CustomerBuyGoodsOnline` for a Till.
- Set `MPESA_C2B_SHORTCODE` to the shortcode used for C2B. In the sandbox, C2B uses the test shortcode `600000`. In production, leave it unset to use the paybill shortcode.
- Never commit real credentials to the repository.
- A local callback URL such as `http://localhost` cannot receive Safaricom callbacks. Use a public HTTPS URL and set `MPESA_CALLBACK_URL` to it.
- Set `MPESA_C2B_VALIDATION_URL` and `MPESA_C2B_CONFIRMATION_URL` to the exact public URLs that Daraja should call. If they are unset, the URLs are built from `APP_URL` with the named routes. Check the registered URLs before each sandbox test.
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
| POST | `/api/payments/callbacks/c2b/validation` | `mpesa.c2b_validation` | Receive a C2B validation request from Safaricom |
| POST | `/api/payments/callbacks/c2b/confirmation` | `mpesa.c2b_confirmation` | Receive a C2B confirmation from Safaricom |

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

If Daraja authentication or the STK Push request fails, the endpoint returns HTTP 502 with an `error` message. If input validation fails, it returns HTTP 422. The response from Daraja must have `ResponseCode` equal to `0` and a non-empty `CheckoutRequestID`; otherwise the endpoint returns HTTP 502.

After Daraja accepts the request, the endpoint saves a `pending` transaction with the returned `CheckoutRequestID`, `MerchantRequestID`, amount, and phone number.

## Callback handling

`POST /api/payments/callbacks/stk` reads `Body.stkCallback` and:

1. Rejects payloads without `MerchantRequestID`, `CheckoutRequestID`, `ResultCode`, or `ResultDesc` with HTTP 400.
2. Rejects callbacks that do not match an existing transaction with HTTP 404. It does not create a new record.
3. Treats `ResultCode: 0` as success and extracts `MpesaReceiptNumber`, `Amount`, `PhoneNumber`, and `TransactionDate` from `CallbackMetadata.Item`.
4. Records other result codes as failed without a receipt. If the callback has no amount or phone number, the pending record keeps its original values.
5. Updates only the matching record in the `transactions` table, keyed on `CheckoutRequestID`.
6. Keeps the first final result if Safaricom retries the callback.
7. Logs only safe identifiers and the result code, not the full payload or customer data.

The callback route is public and does not use CSRF protection, because Safaricom calls it directly.

## C2B

Register the C2B validation and confirmation URLs with Daraja:

```bash
php artisan mpesa:register-c2b
```

The command calls `/mpesa/c2b/v2/registerurl` with `ResponseType` set to `Completed` and sends the validation and confirmation URLs. It uses `MPESA_C2B_VALIDATION_URL` and `MPESA_C2B_CONFIRMATION_URL` when they are set. Otherwise it builds the URLs from `APP_URL` with `mpesa.c2b_validation` and `mpesa.c2b_confirmation`. Daraja returns `ResponseCode` as `0` or `00000000` for success; both are accepted.

`POST /api/payments/callbacks/c2b/validation` checks `TransID` (string), `TransactionType` (optional string), `BillRefNumber` (optional string), `TransTime` (14 digits, `YYYYMMDDHHMMSS`), `TransAmount` (positive number), `BusinessShortCode`, and `MSISDN` (string):

1. Accepts a valid payment for the configured C2B shortcode with `{"ResultCode":"0","ResultDesc":"Accepted"}`.
2. Rejects a malformed payload with `{"ResultCode":"C2B00016","ResultDesc":"Rejected"}`.
3. Rejects a payment for another shortcode with `{"ResultCode":"C2B00015","ResultDesc":"Rejected"}`.

Validation does not create a transaction row.

`POST /api/payments/callbacks/c2b/confirmation` checks the same fields and the configured C2B shortcode:

1. Stores a `completed` transaction keyed on `TransID`. `transaction_id` and `mpesa_receipt_number` are both set to `TransID`, with `amount` from `TransAmount`, `phone_number` from `MSISDN`, `result_code` 0, and `result_desc` `Success`.
2. Returns `{"ResultCode":0,"ResultDesc":"Success"}`.
3. A duplicate confirmation for the same `TransID` returns the same response and does not create or change a record.
4. A malformed payload or a different shortcode returns HTTP 400 with `ResultCode` 1 and creates no record.

`MSISDN` in a C2B callback is not always a full phone number. Daraja sends a masked number in v2 (for example `2547 ***** 126`) and a SHA-256 hash in v1. The handlers accept either and store the value as received, so `phone_number` cannot be used to call or SMS the payer.

**Sandbox limitation:** the confirmation handler trusts the submitted payload. It does not match `BillRefNumber` to an order, check the amount against an order, or verify that the caller is Safaricom. The callback route is public. Before production use, add source verification, order matching, amount checks, and reconciliation. See Production notes.

Official reference: https://developer.safaricom.co.ke/apis/CustomerToBusiness

## Sandbox verification

The STK Push flow was verified against the real Daraja sandbox with a public callback URL on 24 December 2026:

| Case | Request / callback | Result |
| --- | --- | --- |
| Successful payment | KES 1 to a real Safaricom number, prompt approved with the M-PESA PIN | Callback `ResultCode: 0`; the `pending` row became `completed` with the M-PESA receipt number; amount and phone matched the original request |
| Cancelled payment | Prompt dismissed on the phone | Callback `ResultCode: 1032` ("Request Cancelled by user."); the `pending` row became `failed` with no receipt; original amount and phone kept |
| No response | Prompt not answered before timeout | Callback did not arrive. A manual one-off STK Push Query request (not an app feature) returned `ResultCode: 1037` ("No response from user."); the row was updated to `failed` by hand |
| Duplicate callback | Same callback sent again | HTTP 200 `{"ResultCode":0,"ResultDesc":"Accepted"}`; row unchanged, no duplicate record |
| Unknown `CheckoutRequestID` | Callback for an unknown request | HTTP 404 `{"ResultCode":1,"ResultDesc":"Transaction not found."}`; no record created |

Note: the sandbox test MSISDN `254708374149` is a test number. The callback result depends on the user action on the prompt, not on the number itself. Safaricom's own successful callback example uses this number. During local testing, prompts to this number timed out without a response, so a real Safaricom number was used for the success path.

C2B sandbox check on 24 December 2026:

| Case | Request / callback | Result |
| --- | --- | --- |
| URL registration | `php artisan mpesa:register-c2b` with shortcode `600000` | HTTP 200, `ResponseCode: 00000000` ("Success"), first with v1 and then with v2. The STK shortcode `174379` returned HTTP 500 (`500.003.1001`) for C2B registration. |
| URL registration with explicit URLs (v2) | Re-registered with `MPESA_C2B_VALIDATION_URL` and `MPESA_C2B_CONFIRMATION_URL` set to the tunnel URLs | `ResponseCode: 00000000` ("Success"); the command printed the exact registered URLs |
| Simulated payment | C2B simulate (v2), KES 1 to `254708374149` | Accepted (`ResponseCode: 0`) on every attempt, but Safaricom did not deliver the validation or confirmation callback within 45 seconds. The cause is not confirmed; check the registered URLs and retry. |
| Handlers via the public tunnel | Safaricom's documented C2B payload shape posted to the tunnel URLs | Validation accepted, confirmation stored a `completed` row, and a duplicate did not add a row. The test row was deleted afterwards. |

Official query reference: https://developer.safaricom.co.ke/apis/MpesaExpressQuery

## Tests

Tests use an isolated in-memory SQLite database.

```bash
php artisan test
```

Daraja-specific tests are in `tests/Feature/MpesaStkPushTest.php` and `tests/Feature/MpesaC2bTest.php`.

- STK Push tests cover route registration, input validation, access-token failure, STK Push request construction and timestamp, API error handling, response-body validation, sandbox and production base URLs, the pending → completed/failed lifecycle, unmatched callbacks, and successful, cancelled, malformed, and duplicate callbacks.
- C2B tests cover route registration, validation accept and reject responses, field format checks, masked and hashed `MSISDN` values, confirmation storage, duplicate confirmations, malformed payloads, other shortcodes, v2 URL registration request construction, explicit C2B callback URL settings, zero-padded success codes, the shortcode fallback, and the `mpesa:register-c2b` command.

## Production notes

Before using this in production:

- Complete Safaricom's go-live process and use live credentials.
- Use a live M-PESA shortcode.
- Set a public HTTPS callback URL.
- Set `MPESA_ENV=production`.
- Set `MPESA_C2B_VALIDATION_URL` and `MPESA_C2B_CONFIRMATION_URL` to the live HTTPS URLs. Production C2B URLs must be HTTPS and must not contain blocked words or tunnel names.
- Add source verification for C2B callbacks, match `BillRefNumber` to an order, check the amount against that order, and reconcile missed callbacks.
- Expect normal M-PESA transaction charges.

## Planned work

- **B2C:** add the M-PESA public certificate at `storage/app/public/mpesa_public_cert.cer`, configure initiator credentials, register result and timeout routes, and process results.
- **Transaction status:** configure the initiator and security credential, register result and timeout routes, and test reconciliation.

Do not treat these features as complete until their routes, certificate, callback handling, and tests exist.
