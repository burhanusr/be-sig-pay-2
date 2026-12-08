<?php

namespace Modules\Vendor\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Vendor\Enums\VendorEnvironment;

class VendorAccount extends Model
{
    use HasUuids;

    protected $fillable = [
        'vendor_id',
        'name',
        'environment',
        'credentials',
        'is_active',
    ];

    protected $hidden = [
        'credentials',
    ];

    protected function casts(): array
    {
        return [
            'environment' => VendorEnvironment::class,
            'credentials' => 'encrypted:array',
            'is_active' => 'boolean',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
