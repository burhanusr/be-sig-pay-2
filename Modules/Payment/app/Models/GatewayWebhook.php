<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Payment\Enums\GatewayWebhookProcessingStatus;

class GatewayWebhook extends Model
{
    use HasUuids;

    protected $fillable = [
        'payment_id',
        'gateway_code',
        'signature_valid',
        'headers',
        'payload',
        'processing_status',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'signature_valid' => 'boolean',
            'headers' => 'array',
            'payload' => 'array',
            'processing_status' => GatewayWebhookProcessingStatus::class,
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
