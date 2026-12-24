<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\MpesaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class MpesaStkPushTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mpesa.env' => 'sandbox',
            'mpesa.consumer_key' => 'test-key',
            'mpesa.consumer_secret' => 'test-secret',
            'mpesa.shortcode' => '174379',
            'mpesa.passkey' => 'test-passkey',
            'mpesa.callback_url' => 'https://example.test/api/payments/callbacks/stk',
            'mpesa.transaction_type' => 'CustomerPayBillOnline',
            'mpesa.timezone' => 'Africa/Nairobi',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_stk_push_and_callback_routes_are_registered(): void
    {
        $this->assertTrue(Route::has('mpesa.stk_push'));
        $this->assertTrue(Route::has('mpesa.stk_callback'));

        $this->assertSame('api/payments/stk-push', Route::getRoutes()->getByName('mpesa.stk_push')->uri());
        $this->assertSame('api/payments/callbacks/stk', Route::getRoutes()->getByName('mpesa.stk_callback')->uri());
    }

    public function test_stk_push_rejects_invalid_input(): void
    {
        Http::fake();

        $response = $this->postJson('/api/payments/stk-push', [
            'amount' => 0,
            'phone' => '0712345678',
            'account_reference' => 'REFERENCE-TOO-LONG',
            'transaction_desc' => 'DESCRIPTION-TOO-LONG',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'amount',
                'phone',
                'account_reference',
                'transaction_desc',
            ]);

        Http::assertNothingSent();
    }

    public function test_stk_push_sends_the_expected_daraja_request(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:20:30', 'Africa/Nairobi'));

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
                'expires_in' => 3599,
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'merchant-1',
                'CheckoutRequestID' => 'checkout-1',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success. Request accepted for processing',
            ]),
        ]);

        $response = $this->postJson('/api/payments/stk-push', [
            'amount' => 1500,
            'phone' => '254712345678',
            'account_reference' => 'INV-001',
            'transaction_desc' => 'Invoice 001',
        ]);

        $response->assertOk()
            ->assertJson(['CheckoutRequestID' => 'checkout-1']);

        $transaction = Transaction::where('checkout_request_id', 'checkout-1')->firstOrFail();

        $this->assertSame('pending', $transaction->status);
        $this->assertSame('checkout-1', $transaction->transaction_id);
        $this->assertSame('merchant-1', $transaction->merchant_request_id);
        $this->assertSame('1500.00', $transaction->amount);
        $this->assertSame('254712345678', $transaction->phone_number);
        $this->assertNull($transaction->mpesa_receipt_number);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/mpesa/stkpush/v1/processrequest')) {
                return false;
            }

            $timestamp = '20261224102030';

            return $request->hasHeader('Authorization', 'Bearer test-token')
                && $request['BusinessShortCode'] === '174379'
                && $request['Password'] === base64_encode('174379'.'test-passkey'.$timestamp)
                && $request['Timestamp'] === $timestamp
                && $request['TransactionType'] === 'CustomerPayBillOnline'
                && $request['Amount'] === 1500
                && $request['PartyA'] === '254712345678'
                && $request['PartyB'] === '174379'
                && $request['PhoneNumber'] === '254712345678'
                && $request['CallBackURL'] === 'https://example.test/api/payments/callbacks/stk'
                && $request['AccountReference'] === 'INV-001'
                && $request['TransactionDesc'] === 'Invoice 001';
        });
    }

    public function test_stk_push_returns_502_when_the_access_token_fails(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(
                ['errorMessage' => 'Invalid credentials'],
                401
            ),
            '*' => Http::response([], 500),
        ]);

        $response = $this->postJson('/api/payments/stk-push', [
            'amount' => 100,
            'phone' => '254712345678',
            'account_reference' => 'INV-002',
            'transaction_desc' => 'Payment',
        ]);

        $response->assertStatus(502)->assertJsonStructure(['error']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/mpesa/stkpush/'));
    }

    public function test_stk_push_returns_502_when_daraja_rejects_the_request(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'errorCode' => '400.002.02',
                'errorMessage' => 'Bad Request - Invalid Amount',
            ], 400),
        ]);

        $response = $this->postJson('/api/payments/stk-push', [
            'amount' => 100,
            'phone' => '254712345678',
            'account_reference' => 'INV-003',
            'transaction_desc' => 'Payment',
        ]);

        $response->assertStatus(502)
            ->assertJson(['error' => 'STK Push request failed (HTTP 400): Bad Request - Invalid Amount']);
    }

    public function test_stk_push_returns_502_when_daraja_response_code_is_not_zero(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'merchant-1',
                'CheckoutRequestID' => 'checkout-1',
                'ResponseCode' => '1',
                'ResponseDescription' => 'Request rejected',
            ]),
        ]);

        $response = $this->postJson('/api/payments/stk-push', [
            'amount' => 100,
            'phone' => '254712345678',
            'account_reference' => 'INV-004',
            'transaction_desc' => 'Payment',
        ]);

        $response->assertStatus(502)
            ->assertJson(['error' => 'STK Push request was not accepted: Request rejected']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_stk_push_returns_502_when_checkout_request_id_is_missing(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'merchant-1',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success. Request accepted for processing',
            ]),
        ]);

        $response = $this->postJson('/api/payments/stk-push', [
            'amount' => 100,
            'phone' => '254712345678',
            'account_reference' => 'INV-005',
            'transaction_desc' => 'Payment',
        ]);

        $response->assertStatus(502)
            ->assertJson(['error' => 'STK Push response is missing CheckoutRequestID.']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_service_uses_the_production_base_url_for_production_env(): void
    {
        config(['mpesa.env' => 'production']);

        Http::fake([
            'https://api.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'prod-token',
            ]),
        ]);

        $service = new MpesaService();
        $this->assertSame('prod-token', $service->getAccessToken());

        Http::assertSent(fn ($request) => str_starts_with(
            $request->url(),
            'https://api.safaricom.co.ke/oauth/v1/generate'
        ));
    }

    public function test_successful_callback_completes_the_pending_transaction(): void
    {
        $transaction = $this->pendingTransaction();

        $this->assertSame('pending', $transaction->status);

        $response = $this->postJson('/api/payments/callbacks/stk', $this->callbackPayload([
            'ResultCode' => 0,
            'ResultDesc' => 'The process has been successfully completed.',
            'CallbackMetadata' => [
                'Item' => [
                    ['Name' => 'Amount', 'Value' => 1500],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'SGH7ABC123'],
                    ['Name' => 'TransactionDate', 'Value' => 20261224102030],
                    ['Name' => 'PhoneNumber', 'Value' => 254712345678],
                ],
            ],
        ]));

        $response->assertOk()->assertJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

        $transaction = Transaction::where('checkout_request_id', 'checkout-1')->firstOrFail();

        $this->assertSame('completed', $transaction->status);
        $this->assertSame('merchant-1', $transaction->merchant_request_id);
        $this->assertSame('SGH7ABC123', $transaction->mpesa_receipt_number);
        $this->assertSame('1500.00', $transaction->amount);
        $this->assertSame('254712345678', $transaction->phone_number);
        $this->assertSame(0, $transaction->result_code);
        $this->assertSame(1, Transaction::count());
    }

    public function test_cancelled_callback_fails_the_pending_transaction_and_keeps_its_details(): void
    {
        $this->pendingTransaction();

        $response = $this->postJson('/api/payments/callbacks/stk', $this->callbackPayload([
            'ResultCode' => 1032,
            'ResultDesc' => 'Request cancelled by user',
        ]));

        $response->assertOk()->assertJson(['ResultCode' => 0]);

        $transaction = Transaction::where('checkout_request_id', 'checkout-1')->firstOrFail();

        $this->assertSame('failed', $transaction->status);
        $this->assertNull($transaction->mpesa_receipt_number);
        $this->assertSame('1500.00', $transaction->amount);
        $this->assertSame('254712345678', $transaction->phone_number);
        $this->assertSame(1032, $transaction->result_code);
        $this->assertSame('Request cancelled by user', $transaction->result_desc);
        $this->assertSame(1, Transaction::count());
    }

    public function test_unmatched_callback_is_rejected_and_does_not_create_a_transaction(): void
    {
        $pending = $this->pendingTransaction();

        $response = $this->postJson('/api/payments/callbacks/stk', $this->callbackPayload([
            'CheckoutRequestID' => 'checkout-unknown',
            'ResultCode' => 0,
            'ResultDesc' => 'The process has been successfully completed.',
        ]));

        $response->assertStatus(404)
            ->assertJson(['ResultCode' => 1, 'ResultDesc' => 'Transaction not found.']);

        $this->assertSame(1, Transaction::count());
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertNull(Transaction::where('checkout_request_id', 'checkout-unknown')->first());
    }

    public function test_malformed_callback_is_rejected(): void
    {
        $this->postJson('/api/payments/callbacks/stk', [])
            ->assertStatus(400)
            ->assertJson(['ResultCode' => 1]);

        $this->postJson('/api/payments/callbacks/stk', [
            'Body' => [
                'stkCallback' => [
                    'ResultCode' => 0,
                    'ResultDesc' => 'Missing identifiers',
                ],
            ],
        ])->assertStatus(400);

        $this->assertSame(0, Transaction::count());
    }

    public function test_duplicate_callback_does_not_create_or_change_the_record(): void
    {
        $this->pendingTransaction();

        $this->postJson('/api/payments/callbacks/stk', $this->callbackPayload([
            'ResultCode' => 0,
            'ResultDesc' => 'The process has been successfully completed.',
            'CallbackMetadata' => [
                'Item' => [
                    ['Name' => 'Amount', 'Value' => 1500],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'SGH7ABC123'],
                    ['Name' => 'PhoneNumber', 'Value' => 254712345678],
                ],
            ],
        ]))->assertOk();

        // A retried callback with different data must not overwrite the final result.
        $this->postJson('/api/payments/callbacks/stk', $this->callbackPayload([
            'ResultCode' => 1032,
            'ResultDesc' => 'Request cancelled by user',
        ]))->assertOk();

        $this->assertSame(1, Transaction::count());

        $transaction = Transaction::where('checkout_request_id', 'checkout-1')->firstOrFail();

        $this->assertSame('completed', $transaction->status);
        $this->assertSame('SGH7ABC123', $transaction->mpesa_receipt_number);
    }

    private function pendingTransaction(array $overrides = []): Transaction
    {
        return Transaction::create(array_merge([
            'transaction_id' => 'checkout-1',
            'merchant_request_id' => 'merchant-1',
            'checkout_request_id' => 'checkout-1',
            'status' => 'pending',
            'amount' => 1500,
            'phone_number' => '254712345678',
        ], $overrides));
    }

    private function callbackPayload(array $overrides = []): array
    {
        return [
            'Body' => [
                'stkCallback' => array_merge([
                    'MerchantRequestID' => 'merchant-1',
                    'CheckoutRequestID' => 'checkout-1',
                    'ResultCode' => 0,
                    'ResultDesc' => 'The process has been successfully completed.',
                ], $overrides),
            ],
        ];
    }
}
