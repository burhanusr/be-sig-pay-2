<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Payment\Enums\PaymentAttemptStatus;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;

class PaymentAttempt extends Model
{
    use HasUuids;

    protected $fillable = [
        'payment_id',
        'vendor_account_id',
        'vendor_channel_id',
        'vendor_order_id',
        'vendor_reference_id',
        'payment_channel_code',
        'amount',
        'status',
        'instruction_type',
        'instruction_payload',
        'vendor_raw_response',
        'failure_code',
        'failure_message',
        'expires_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => PaymentAttemptStatus::class,
            'instruction_payload' => 'array',
            'vendor_raw_response' => 'array',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function vendorAccount(): BelongsTo
    {
        return $this->belongsTo(VendorAccount::class);
    }

    public function vendorChannel(): BelongsTo
    {
        return $this->belongsTo(VendorChannel::class);
    }
}
