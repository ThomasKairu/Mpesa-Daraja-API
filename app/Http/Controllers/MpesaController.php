<?php

namespace App\Http\Controllers;

use App\Exceptions\MpesaException;
use App\Models\Transaction;
use App\Services\MpesaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class MpesaController extends Controller
{
    public function stkPush(Request $request, MpesaService $mpesaService): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'phone' => ['required', 'string', 'regex:/^2547\d{8}$/'],
            'account_reference' => ['required', 'string', 'max:12'],
            'transaction_desc' => ['required', 'string', 'max:13'],
        ]);

        try {
            $response = $mpesaService->stkPush(
                $validated['amount'],
                $validated['phone'],
                $validated['account_reference'],
                $validated['transaction_desc']
            );
        } catch (MpesaException $exception) {
            Log::warning('STK Push request failed.', [
                'status' => $exception->getCode(),
            ]);

            return response()->json([
                'error' => $exception->getMessage(),
            ], 502);
        }

        Transaction::create([
            'transaction_id' => $response['CheckoutRequestID'],
            'merchant_request_id' => $response['MerchantRequestID'] ?? null,
            'checkout_request_id' => $response['CheckoutRequestID'],
            'status' => 'pending',
            'amount' => $validated['amount'],
            'phone_number' => $validated['phone'],
        ]);

        return response()->json($response);
    }

    public function stkPushCallback(Request $request): JsonResponse
    {
        $callback = $request->input('Body.stkCallback');

        if (! is_array($callback)) {
            return response()->json([
                'ResultCode' => 1,
                'ResultDesc' => 'Invalid callback payload.',
            ], 400);
        }

        $validator = Validator::make($callback, [
            'MerchantRequestID' => ['required', 'string'],
            'CheckoutRequestID' => ['required', 'string'],
            'ResultCode' => ['required', 'integer'],
            'ResultDesc' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ResultCode' => 1,
                'ResultDesc' => 'Invalid callback payload.',
            ], 400);
        }

        $checkoutRequestId = $callback['CheckoutRequestID'];
        $resultCode = (int) $callback['ResultCode'];
        $successful = $resultCode === 0;

        $existing = Transaction::where('checkout_request_id', $checkoutRequestId)->first();

        // A callback must match a pending transaction created by this application.
        if (! $existing) {
            Log::warning('STK Push callback did not match a transaction.', [
                'checkout_request_id' => $checkoutRequestId,
            ]);

            return response()->json([
                'ResultCode' => 1,
                'ResultDesc' => 'Transaction not found.',
            ], 404);
        }

        // A retried callback must not change a result that was already recorded.
        if (in_array($existing->status, ['completed', 'failed'], true)) {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }

        $metadata = [];
        $items = data_get($callback, 'CallbackMetadata.Item', []);

        if (is_array($items)) {
            foreach ($items as $item) {
                if (is_array($item) && isset($item['Name'])) {
                    $metadata[$item['Name']] = $item['Value'] ?? null;
                }
            }
        }

        $existing->update([
            'merchant_request_id' => $callback['MerchantRequestID'],
            'mpesa_receipt_number' => $successful ? ($metadata['MpesaReceiptNumber'] ?? null) : null,
            'status' => $successful ? 'completed' : 'failed',
            'amount' => $metadata['Amount'] ?? $existing->amount,
            'phone_number' => isset($metadata['PhoneNumber'])
                ? (string) $metadata['PhoneNumber']
                : $existing->phone_number,
            'result_code' => $resultCode,
            'result_desc' => $callback['ResultDesc'],
        ]);

        Log::info('STK Push callback processed.', [
            'checkout_request_id' => $checkoutRequestId,
            'result_code' => $resultCode,
        ]);

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    private function c2bShortcode(): string
    {
        return (string) (config('mpesa.c2b_shortcode') ?: config('mpesa.shortcode'));
    }

    public function c2bConfirmation(Request $request): JsonResponse
    {
        $payload = $request->all();

        $validator = Validator::make($payload, [
            'TransID' => ['required', 'string', 'max:191'],
            'TransactionType' => ['nullable', 'string', 'max:191'],
            'BillRefNumber' => ['nullable', 'string', 'max:191'],
            'TransTime' => ['required', 'string', 'regex:/^\d{14}$/'],
            'TransAmount' => ['required', 'numeric', 'gt:0'],
            'BusinessShortCode' => ['required'],
            // C2B v1 sends a SHA-256 hash and v2 sends a masked number; do not require a full phone number.
            'MSISDN' => ['required', 'string', 'max:191'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ResultCode' => 1,
                'ResultDesc' => 'Invalid confirmation payload.',
            ], 400);
        }

        if ((string) $payload['BusinessShortCode'] !== (string) $this->c2bShortcode()) {
            Log::warning('C2B confirmation shortcode did not match.', [
                'trans_id' => $payload['TransID'],
            ]);

            return response()->json([
                'ResultCode' => 1,
                'ResultDesc' => 'Unexpected shortcode.',
            ], 400);
        }

        $transId = $payload['TransID'];

        $existing = Transaction::where('transaction_id', $transId)
            ->orWhere('mpesa_receipt_number', $transId)
            ->first();

        // A retried confirmation must not create a duplicate or change the recorded payment.
        if ($existing) {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Success']);
        }

        Transaction::create([
            'transaction_id' => $transId,
            'mpesa_receipt_number' => $transId,
            'status' => 'completed',
            'amount' => $payload['TransAmount'],
            'phone_number' => (string) $payload['MSISDN'],
            'result_code' => 0,
            'result_desc' => 'Success',
        ]);

        Log::info('C2B confirmation processed.', [
            'trans_id' => $transId,
        ]);

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Success']);
    }

    public function c2bValidation(Request $request): JsonResponse
    {
        $payload = $request->all();

        $validator = Validator::make($payload, [
            'TransID' => ['required', 'string', 'max:191'],
            'TransactionType' => ['nullable', 'string', 'max:191'],
            'BillRefNumber' => ['nullable', 'string', 'max:191'],
            'TransTime' => ['required', 'string', 'regex:/^\d{14}$/'],
            'TransAmount' => ['required', 'numeric', 'gt:0'],
            'BusinessShortCode' => ['required'],
            // C2B v1 sends a SHA-256 hash and v2 sends a masked number; do not require a full phone number.
            'MSISDN' => ['required', 'string', 'max:191'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ResultCode' => 'C2B00016',
                'ResultDesc' => 'Rejected',
            ]);
        }

        if ((string) $payload['BusinessShortCode'] !== (string) $this->c2bShortcode()) {
            Log::warning('C2B validation shortcode did not match.', [
                'trans_id' => $payload['TransID'],
            ]);

            return response()->json([
                'ResultCode' => 'C2B00015',
                'ResultDesc' => 'Rejected',
            ]);
        }

        Log::info('C2B validation accepted.', [
            'trans_id' => $payload['TransID'],
        ]);

        return response()->json(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);
    }

    public function b2cResult(Request $request)
    {
        Log::info('B2C Result received.');

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function b2cTimeout(Request $request)
    {
        Log::info('B2C Timeout received.');

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function transactionStatusResult(Request $request)
    {
        Log::info('Transaction Status Result received.');

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function transactionStatusTimeout(Request $request)
    {
        Log::info('Transaction Status Timeout received.');

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function b2cPayment(Request $request, MpesaService $mpesaService)
    {
        $amount = $request->input('amount');
        $phone = $request->input('phone');
        $remarks = $request->input('remarks');

        try {
            $response = $mpesaService->b2cPayment($amount, $phone, $remarks);
        } catch (MpesaException $exception) {
            return response()->json(['error' => $exception->getMessage()], 502);
        }

        return response()->json($response);
    }

    public function transactionStatus(Request $request, MpesaService $mpesaService)
    {
        $transactionId = $request->input('transaction_id');

        try {
            $response = $mpesaService->transactionStatus($transactionId);
        } catch (MpesaException $exception) {
            return response()->json(['error' => $exception->getMessage()], 502);
        }

        return response()->json($response);
    }
}
