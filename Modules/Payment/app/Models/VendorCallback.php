<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Payment\Enums\CallbackProcessingStatus;
use Modules\Vendor\Models\VendorAccount;

class VendorCallback extends Model
{
    use HasUuids;

    protected $fillable = [
        'vendor_code',
        'vendor_account_id',
        'payment_attempt_id',
        'vendor_order_id',
        'vendor_reference_id',
        'headers',
        'payload',
        'signature_valid',
        'processing_status',
        'error_message',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'payload' => 'array',
            'signature_valid' => 'boolean',
            'processing_status' => CallbackProcessingStatus::class,
            'processed_at' => 'datetime',
        ];
    }

    public function vendorAccount(): BelongsTo
    {
        return $this->belongsTo(VendorAccount::class);
    }

    public function paymentAttempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class);
    }
}
