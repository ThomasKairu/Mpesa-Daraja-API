<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'transaction_id',
        'merchant_request_id',
        'checkout_request_id',
        'mpesa_receipt_number',
        'status',
        'amount',
        'phone_number',
        'result_code',
        'result_desc',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'result_code' => 'integer',
    ];
}
