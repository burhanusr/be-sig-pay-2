<?php

namespace Modules\Gateway\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Gateway\Enums\PaymentChannelCategory;

class PaymentChannel extends Model
{
    use HasUuids;

    protected $table = 'payment_channels';

    protected $fillable = [
        'payment_gateway_id',
        'code',
        'category',
        'name',
        'icon',
        'min_amount',
        'max_amount',
        'default_expiry_minutes',
        'supports_cancel',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'category' => PaymentChannelCategory::class,
            'min_amount' => 'integer',
            'max_amount' => 'integer',
            'default_expiry_minutes' => 'integer',
            'supports_cancel' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }
}
