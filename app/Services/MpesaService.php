<?php

namespace App\Services;

use App\Exceptions\MpesaException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class MpesaService
{
    protected string $base_url;

    protected $consumer_key;

    protected $consumer_secret;

    protected $shortcode;

    protected $passkey;

    protected $initiator_name;

    protected $initiator_password;

    protected $callback_url;

    protected $c2b_validation_url;

    protected $c2b_confirmation_url;

    protected string $timezone;

    public function __construct()
    {
        $this->base_url = config('mpesa.env') === 'production'
            ? 'https://api.safaricom.co.ke'
            : 'https://sandbox.safaricom.co.ke';
        $this->consumer_key = config('mpesa.consumer_key');
        $this->consumer_secret = config('mpesa.consumer_secret');
        $this->shortcode = config('mpesa.shortcode');
        $this->passkey = config('mpesa.passkey');
        $this->initiator_name = config('mpesa.initiator_name');
        $this->initiator_password = config('mpesa.initiator_password');
        $this->callback_url = config('mpesa.callback_url');
        $this->c2b_validation_url = config('mpesa.c2b_validation_url');
        $this->c2b_confirmation_url = config('mpesa.c2b_confirmation_url');
        $this->timezone = config('mpesa.timezone', 'Africa/Nairobi');
    }

    public function getAccessToken(): string
    {
        $url = $this->base_url.'/oauth/v1/generate?grant_type=client_credentials';

        $response = Http::withBasicAuth($this->consumer_key, $this->consumer_secret)
            ->acceptJson()
            ->timeout(30)
            ->get($url);

        if ($response->failed()) {
            throw new MpesaException(
                'Could not get a M-PESA access token (HTTP '.$response->status().').',
                $response->status()
            );
        }

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new MpesaException('M-PESA access token is missing from the response.');
        }

        return $token;
    }

    public function stkPush($amount, $phone, $accountReference, $transactionDesc): array
    {
        $url = $this->base_url.'/mpesa/stkpush/v1/processrequest';
        $timestamp = now($this->timezone)->format('YmdHis');
        $password = base64_encode($this->shortcode.$this->passkey.$timestamp);
        $accessToken = $this->getAccessToken();

        $callbackUrl = $this->callback_url ?: route('mpesa.stk_callback');

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(30)
            ->post($url, [
                'BusinessShortCode' => $this->shortcode,
                'Password' => $password,
                'Timestamp' => $timestamp,
                'TransactionType' => config('mpesa.transaction_type', 'CustomerPayBillOnline'),
                'Amount' => (int) $amount,
                'PartyA' => $phone,
                'PartyB' => $this->shortcode,
                'PhoneNumber' => $phone,
                'CallBackURL' => $callbackUrl,
                'AccountReference' => $accountReference,
                'TransactionDesc' => $transactionDesc,
            ]);

        if ($response->failed()) {
            throw new MpesaException(
                'STK Push request failed (HTTP '.$response->status().'): '.$this->errorMessage($response),
                $response->status()
            );
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new MpesaException('STK Push response is not valid JSON.', 502);
        }

        $responseCode = $data['ResponseCode'] ?? null;

        if ((string) $responseCode !== '0') {
            $description = $data['ResponseDescription'] ?? 'Unexpected response from Daraja.';

            throw new MpesaException(
                'STK Push request was not accepted: '.(is_string($description) ? $description : 'Unexpected response from Daraja.'),
                502
            );
        }

        $checkoutRequestId = $data['CheckoutRequestID'] ?? null;

        if (! is_string($checkoutRequestId) || trim($checkoutRequestId) === '') {
            throw new MpesaException('STK Push response is missing CheckoutRequestID.', 502);
        }

        return $data;
    }

    public function registerC2bUrl(): array
    {
        $url = $this->base_url.'/mpesa/c2b/v2/registerurl';
        $accessToken = $this->getAccessToken();

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(30)
            ->post($url, [
                'ShortCode' => config('mpesa.c2b_shortcode') ?: $this->shortcode,
                'ResponseType' => 'Completed',
                'ConfirmationURL' => $this->c2b_confirmation_url ?: route('mpesa.c2b_confirmation'),
                'ValidationURL' => $this->c2b_validation_url ?: route('mpesa.c2b_validation'),
            ]);

        if ($response->failed()) {
            throw new MpesaException(
                'C2B URL registration failed (HTTP '.$response->status().'): '.$this->errorMessage($response),
                $response->status()
            );
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new MpesaException('C2B URL registration response is not valid JSON.', 502);
        }

        $responseCode = $data['ResponseCode'] ?? null;

        // Daraja returns "0" on some plans and "00000000" on others for the same success result.
        if (! is_scalar($responseCode) || ! preg_match('/^0+$/', (string) $responseCode)) {
            $description = $data['ResponseDescription'] ?? 'Unexpected response from Daraja.';

            throw new MpesaException(
                'C2B URL registration was not accepted: '.(is_string($description) ? $description : 'Unexpected response from Daraja.'),
                502
            );
        }

        return $data;
    }

    public function b2cPayment($amount, $phone, $remarks): array
    {
        $url = $this->base_url.'/mpesa/b2c/v1/paymentrequest';
        $accessToken = $this->getAccessToken();

        $securityCredential = $this->getSecurityCredential();

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(30)
            ->post($url, [
                'InitiatorName' => $this->initiator_name,
                'SecurityCredential' => $securityCredential,
                'CommandID' => 'BusinessPayment',
                'Amount' => (int) $amount,
                'PartyA' => $this->shortcode,
                'PartyB' => $phone,
                'Remarks' => $remarks,
                'QueueTimeOutURL' => route('mpesa.b2c_timeout'),
                'ResultURL' => route('mpesa.b2c_result'),
                'Occasion' => '',
            ]);

        if ($response->failed()) {
            throw new MpesaException(
                'B2C request failed (HTTP '.$response->status().'): '.$this->errorMessage($response),
                $response->status()
            );
        }

        return $response->json() ?? [];
    }

    public function getSecurityCredential(): string
    {
        $publicKey = storage_path('app/public/mpesa_public_cert.cer');

        if (! is_file($publicKey)) {
            throw new MpesaException('M-PESA public certificate is missing.');
        }

        $encrypted = '';
        $success = openssl_public_encrypt(
            (string) $this->initiator_password,
            $encrypted,
            file_get_contents($publicKey),
            OPENSSL_PKCS1_PADDING
        );

        if (! $success) {
            throw new MpesaException('Could not encrypt the M-PESA security credential.');
        }

        return base64_encode($encrypted);
    }

    public function transactionStatus($transactionId): array
    {
        $url = $this->base_url.'/mpesa/transactionstatus/v1/query';
        $accessToken = $this->getAccessToken();
        $securityCredential = $this->getSecurityCredential();

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(30)
            ->post($url, [
                'Initiator' => $this->initiator_name,
                'SecurityCredential' => $securityCredential,
                'CommandID' => 'TransactionStatusQuery',
                'TransactionID' => $transactionId,
                'PartyA' => $this->shortcode,
                'IdentifierType' => 4,
                'ResultURL' => route('mpesa.transaction_status_result'),
                'QueueTimeOutURL' => route('mpesa.transaction_status_timeout'),
                'Remarks' => 'Transaction Status Query',
                'Occasion' => '',
            ]);

        if ($response->failed()) {
            throw new MpesaException(
                'Transaction status request failed (HTTP '.$response->status().'): '.$this->errorMessage($response),
                $response->status()
            );
        }

        return $response->json() ?? [];
    }

    private function errorMessage(Response $response): string
    {
        $message = $response->json('errorMessage')
            ?? $response->json('ResponseDescription')
            ?? $response->json('ResultDesc')
            ?? $response->json('error');

        if (is_string($message) && $message !== '') {
            return $message;
        }

        return 'Unexpected response from Daraja.';
    }
}
