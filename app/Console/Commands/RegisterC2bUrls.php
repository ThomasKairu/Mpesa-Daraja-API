<?php

namespace App\Console\Commands;

use App\Exceptions\MpesaException;
use App\Services\MpesaService;
use Illuminate\Console\Command;

class RegisterC2bUrls extends Command
{
    protected $signature = 'mpesa:register-c2b';

    protected $description = 'Register the C2B validation and confirmation URLs with Daraja';

    public function handle(MpesaService $mpesaService): int
    {
        try {
            $response = $mpesaService->registerC2bUrl();
        } catch (MpesaException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('C2B URLs registered.');
        $this->line('ResponseCode: '.($response['ResponseCode'] ?? ''));
        $this->line('ResponseDescription: '.($response['ResponseDescription'] ?? ''));
        $this->line('ValidationURL: '.(config('mpesa.c2b_validation_url') ?: route('mpesa.c2b_validation')));
        $this->line('ConfirmationURL: '.(config('mpesa.c2b_confirmation_url') ?: route('mpesa.c2b_confirmation')));

        return self::SUCCESS;
    }
}
