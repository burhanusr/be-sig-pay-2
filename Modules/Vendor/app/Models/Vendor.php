<?php

namespace Modules\Vendor\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Vendor\Enums\VendorCode;

class Vendor extends Model
{
    use HasUuids;

    protected $fillable = [
        'code',
        'name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'code' => VendorCode::class,
            'is_active' => 'boolean',
        ];
    }

    public function vendorAccounts(): HasMany
    {
        return $this->hasMany(VendorAccount::class);
    }

    public function vendorChannels(): HasMany
    {
        return $this->hasMany(VendorChannel::class);
    }
}
