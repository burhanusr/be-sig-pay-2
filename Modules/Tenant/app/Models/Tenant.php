<?php

namespace Modules\Tenant\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Vendor\Models\VendorAccount;

class Tenant extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'app_id',
        'sandbox_api_key',
        'sandbox_secret_key',
        'prod_api_key',
        'prod_secret_key',
        'sandbox_vendor_account_id',
        'prod_vendor_account_id',
        'sandbox_webhook_url',
        'prod_webhook_url',
        'sandbox_default_redirect_url',
        'prod_default_redirect_url',
        'is_active',
    ];

    protected $hidden = [
        'sandbox_secret_key',
        'prod_secret_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sandbox_secret_key' => 'encrypted',
            'prod_secret_key' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public function sandboxVendorAccount(): BelongsTo
    {
        return $this->belongsTo(VendorAccount::class, 'sandbox_vendor_account_id');
    }

    public function prodVendorAccount(): BelongsTo
    {
        return $this->belongsTo(VendorAccount::class, 'prod_vendor_account_id');
    }
}
