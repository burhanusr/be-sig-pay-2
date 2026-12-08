<?php

namespace Modules\Vendor\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorChannel extends Model
{
    use HasUuids;

    protected $fillable = [
        'vendor_id',
        'payment_channel_id',
        'vendor_channel_code',
        'min_amount',
        'max_amount',
        'default_expiry_minutes',
        'supports_cancel',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'min_amount' => 'integer',
            'max_amount' => 'integer',
            'default_expiry_minutes' => 'integer',
            'supports_cancel' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function paymentChannel(): BelongsTo
    {
        return $this->belongsTo(PaymentChannel::class);
    }
}
