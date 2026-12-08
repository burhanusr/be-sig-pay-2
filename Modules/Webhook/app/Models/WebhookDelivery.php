<?php

namespace Modules\Webhook\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Models\Tenant;
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;

class WebhookDelivery extends Model
{
    use HasUuids;

    protected $fillable = [
        'payment_id',
        'tenant_id',
        'event',
        'target_url',
        'payload',
        'signature',
        'http_status',
        'response_body',
        'attempt_count',
        'next_retry_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'event' => WebhookEvent::class,
            'payload' => 'array',
            'http_status' => 'integer',
            'attempt_count' => 'integer',
            'next_retry_at' => 'datetime',
            'status' => WebhookDeliveryStatus::class,
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
