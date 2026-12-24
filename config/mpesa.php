<?php

return [
    'consumer_key' => env('MPESA_CONSUMER_KEY'),
    'consumer_secret' => env('MPESA_CONSUMER_SECRET'),
    'shortcode' => env('MPESA_SHORTCODE'),
    'c2b_shortcode' => env('MPESA_C2B_SHORTCODE', env('MPESA_SHORTCODE')),
    'passkey' => env('MPESA_PASSKEY'),
    'initiator_name' => env('MPESA_INITIATOR_NAME'),
    'initiator_password' => env('MPESA_INITIATOR_PASSWORD'),
    'env' => env('MPESA_ENV', 'sandbox'),
    'callback_url' => env('MPESA_CALLBACK_URL'),
    'c2b_validation_url' => env('MPESA_C2B_VALIDATION_URL'),
    'c2b_confirmation_url' => env('MPESA_C2B_CONFIRMATION_URL'),
    'transaction_type' => env('MPESA_TRANSACTION_TYPE', 'CustomerPayBillOnline'),
    'timezone' => env('MPESA_TIMEZONE', 'Africa/Nairobi'),
];
