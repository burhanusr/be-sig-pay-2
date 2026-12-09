<?php

namespace Modules\Tenant\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentGateway;

class Tenant extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'app_id',
        'environment',
        'payment_gateway_id',
        'api_key',
        'secret_key',
        'webhook_url',
        'result_url',
        'cancel_url',
        'is_active',
    ];

    protected $hidden = [
        'secret_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'environment' => Environment::class,
            'secret_key' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }
}
