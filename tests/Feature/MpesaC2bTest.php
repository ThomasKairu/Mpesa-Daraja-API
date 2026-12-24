<?php

namespace Tests\Feature;

use App\Exceptions\MpesaException;
use App\Models\Transaction;
use App\Services\MpesaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class MpesaC2bTest extends TestCase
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
            'mpesa.c2b_shortcode' => '600000',
            'mpesa.passkey' => 'test-passkey',
            'mpesa.callback_url' => 'https://example.test/api/payments/callbacks/stk',
            'mpesa.c2b_validation_url' => null,
            'mpesa.c2b_confirmation_url' => null,
            'mpesa.transaction_type' => 'CustomerPayBillOnline',
            'mpesa.timezone' => 'Africa/Nairobi',
        ]);
    }

    public function test_c2b_routes_are_registered(): void
    {
        $this->assertTrue(Route::has('mpesa.c2b_validation'));
        $this->assertTrue(Route::has('mpesa.c2b_confirmation'));

        $this->assertSame('api/payments/callbacks/c2b/validation', Route::getRoutes()->getByName('mpesa.c2b_validation')->uri());
        $this->assertSame('api/payments/callbacks/c2b/confirmation', Route::getRoutes()->getByName('mpesa.c2b_confirmation')->uri());
    }

    public function test_validation_accepts_a_valid_payment(): void
    {
        $response = $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload());

        $response->assertOk()
            ->assertExactJson(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_validation_rejects_an_invalid_payload(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/validation', [])
            ->assertOk()
            ->assertExactJson(['ResultCode' => 'C2B00016', 'ResultDesc' => 'Rejected']);

        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['TransAmount' => '0']))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 'C2B00016', 'ResultDesc' => 'Rejected']);
    }

    public function test_validation_rejects_bad_field_formats(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['TransTime' => '2026-12-24 12:00:00']))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 'C2B00016', 'ResultDesc' => 'Rejected']);

        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['TransTime' => '2026122412000']))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 'C2B00016', 'ResultDesc' => 'Rejected']);

        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['MSISDN' => ['254712345678']]))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 'C2B00016', 'ResultDesc' => 'Rejected']);

        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['MSISDN' => 254712345678]))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 'C2B00016', 'ResultDesc' => 'Rejected']);
    }

    public function test_validation_accepts_masked_and_hashed_msisdn_values(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['MSISDN' => '2547 ***** 126']))
            ->assertOk()
            ->assertExactJson(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);

        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload([
            'MSISDN' => str_repeat('a', 64),
        ]))
            ->assertOk()
            ->assertExactJson(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);
    }

    public function test_validation_rejects_a_shortcode_that_is_not_configured(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['BusinessShortCode' => '999999']))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 'C2B00015', 'ResultDesc' => 'Rejected']);
    }

    public function test_confirmation_records_a_completed_transaction(): void
    {
        $response = $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload());

        $response->assertOk()
            ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Success']);

        $transaction = Transaction::where('transaction_id', 'RGL9G5P8YH')->firstOrFail();

        $this->assertSame('RGL9G5P8YH', $transaction->mpesa_receipt_number);
        $this->assertSame('completed', $transaction->status);
        $this->assertSame('1500.00', $transaction->amount);
        $this->assertSame('254712345678', $transaction->phone_number);
        $this->assertSame(0, $transaction->result_code);
        $this->assertNull($transaction->checkout_request_id);
        $this->assertSame(1, Transaction::count());
    }

    public function test_confirmation_stores_a_masked_msisdn_as_received(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload([
            'TransID' => 'RGL9G5P8YM',
            'MSISDN' => '2547 ***** 126',
        ]))->assertOk()
            ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Success']);

        $transaction = Transaction::where('transaction_id', 'RGL9G5P8YM')->firstOrFail();

        $this->assertSame('2547 ***** 126', $transaction->phone_number);
        $this->assertSame('completed', $transaction->status);
    }

    public function test_confirmation_stores_a_hashed_msisdn_as_received(): void
    {
        $hashed = 'bbff37cea44ac0b2d964ee0dfb8d2df8513dc7ba1b36129a929fc3fbd6dd4af4';

        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload([
            'TransID' => 'RGL9G5P8YH',
            'MSISDN' => $hashed,
        ]))->assertOk()
            ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Success']);

        $transaction = Transaction::where('transaction_id', 'RGL9G5P8YH')->firstOrFail();

        $this->assertSame($hashed, $transaction->phone_number);
        $this->assertSame('completed', $transaction->status);
    }

    public function test_confirmation_rejects_bad_field_formats(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload(['TransTime' => '2026-12-24 12:00:00']))
            ->assertStatus(400)
            ->assertJson(['ResultCode' => 1, 'ResultDesc' => 'Invalid confirmation payload.']);

        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload(['MSISDN' => ['254712345678']]))
            ->assertStatus(400)
            ->assertJson(['ResultCode' => 1, 'ResultDesc' => 'Invalid confirmation payload.']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_duplicate_confirmation_does_not_create_or_change_the_record(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload())->assertOk();

        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload([
            'TransAmount' => '99.00',
            'MSISDN' => '254700000000',
        ]))->assertOk()
            ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Success']);

        $this->assertSame(1, Transaction::count());

        $transaction = Transaction::where('transaction_id', 'RGL9G5P8YH')->firstOrFail();

        $this->assertSame('1500.00', $transaction->amount);
        $this->assertSame('254712345678', $transaction->phone_number);
    }

    public function test_confirmation_rejects_a_malformed_payload(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/confirmation', [])
            ->assertStatus(400)
            ->assertJson(['ResultCode' => 1]);

        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload(['TransID' => '']))
            ->assertStatus(400);

        $this->assertSame(0, Transaction::count());
    }

    public function test_confirmation_rejects_a_shortcode_that_is_not_configured(): void
    {
        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload(['BusinessShortCode' => '999999']))
            ->assertStatus(400)
            ->assertJson(['ResultCode' => 1, 'ResultDesc' => 'Unexpected shortcode.']);

        $this->assertSame(0, Transaction::count());
    }

    public function test_register_c2b_url_sends_the_expected_daraja_request(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
                'expires_in' => 3599,
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'OriginatorCoversationID' => 'conv-1',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success',
            ]),
        ]);

        $response = (new MpesaService())->registerC2bUrl();

        $this->assertSame('0', $response['ResponseCode']);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/mpesa/c2b/v2/registerurl')) {
                return false;
            }

            return $request->hasHeader('Authorization', 'Bearer test-token')
                && $request['ShortCode'] === '600000'
                && $request['ResponseType'] === 'Completed'
                && $request['ConfirmationURL'] === route('mpesa.c2b_confirmation')
                && $request['ValidationURL'] === route('mpesa.c2b_validation');
        });
    }

    public function test_register_c2b_url_uses_the_configured_callback_urls(): void
    {
        config([
            'mpesa.c2b_validation_url' => 'https://public.example/hooks/c2b/validation',
            'mpesa.c2b_confirmation_url' => 'https://public.example/hooks/c2b/confirmation',
        ]);

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success',
            ]),
        ]);

        (new MpesaService())->registerC2bUrl();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/mpesa/c2b/v2/registerurl')
                && $request['ValidationURL'] === 'https://public.example/hooks/c2b/validation'
                && $request['ConfirmationURL'] === 'https://public.example/hooks/c2b/confirmation';
        });
    }

    public function test_register_c2b_url_accepts_the_zero_padded_success_code(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'OriginatorCoversationID' => 'conv-1',
                'ResponseCode' => '00000000',
                'ResponseDescription' => 'Success',
            ]),
        ]);

        $response = (new MpesaService())->registerC2bUrl();

        $this->assertSame('00000000', $response['ResponseCode']);
    }

    public function test_c2b_handlers_fall_back_to_the_main_shortcode_when_it_is_not_set(): void
    {
        config(['mpesa.c2b_shortcode' => null]);

        $this->postJson('/api/payments/callbacks/c2b/validation', $this->payload(['BusinessShortCode' => '174379']))
            ->assertOk()
            ->assertExactJson(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);

        $this->postJson('/api/payments/callbacks/c2b/confirmation', $this->payload(['BusinessShortCode' => '174379']))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Success']);

        $this->assertSame(1, Transaction::count());
    }

    public function test_register_c2b_url_throws_when_daraja_rejects_the_request(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'ResponseCode' => '1',
                'ResponseDescription' => 'Request rejected',
            ]),
        ]);

        $this->expectException(MpesaException::class);
        $this->expectExceptionMessage('C2B URL registration was not accepted: Request rejected');

        (new MpesaService())->registerC2bUrl();
    }

    public function test_register_c2b_command_reports_success(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/c2b/v2/registerurl' => Http::response([
                'OriginatorCoversationID' => 'conv-1',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success',
            ]),
        ]);

        $this->artisan('mpesa:register-c2b')
            ->expectsOutput('C2B URLs registered.')
            ->expectsOutput('ValidationURL: '.route('mpesa.c2b_validation'))
            ->expectsOutput('ConfirmationURL: '.route('mpesa.c2b_confirmation'))
            ->assertExitCode(0);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'TransactionType' => 'Pay Bill',
            'TransID' => 'RGL9G5P8YH',
            'TransTime' => '20261224120000',
            'TransAmount' => '1500.00',
            'BusinessShortCode' => '600000',
            'BillRefNumber' => 'INV-001',
            'InvoiceNumber' => '',
            'OrgAccountBalance' => '30671.00',
            'ThirdPartyTransID' => '',
            'MSISDN' => '254712345678',
            'FirstName' => 'John',
            'MiddleName' => 'Doe',
            'LastName' => '',
        ], $overrides);
    }
}
