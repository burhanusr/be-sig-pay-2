<?php

namespace Modules\Gateway\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Gateway\Enums\GatewayDriver;

class PaymentGateway extends Model
{
    use HasUuids;

    protected $table = 'payment_gateways';

    protected $fillable = [
        'code',
        'driver',
        'name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'driver' => GatewayDriver::class,
            'is_active' => 'boolean',
        ];
    }

    public function channels(): HasMany
    {
        return $this->hasMany(PaymentChannel::class, 'payment_gateway_id')
            ->orderBy('sort_order');
    }
}
