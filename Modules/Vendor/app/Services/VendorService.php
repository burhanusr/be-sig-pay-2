<?php

namespace Modules\Vendor\Services;

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Modules\Vendor\Adapters\E2PayFiuuAdapter;
use Modules\Vendor\Adapters\SimulatorAdapter;
use Modules\Vendor\Contracts\VendorAdapterInterface;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\PaymentMethod;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;

class VendorService
{
    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginate(array $dto): LengthAwarePaginator
    {
        $query = Vendor::query();

        if (! empty($dto['search'])) {
            $searchTerm = $dto['search'];
            $query->where(function ($builder) use ($searchTerm) {
                $builder->where('name', 'like', "%{$searchTerm}%")
                    ->orWhere('code', 'like', "%{$searchTerm}%");
            });
        }

        if (array_key_exists('isActive', $dto) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortColumnMap = [
            'name' => 'name',
            'code' => 'code',
            'createdAt' => 'created_at',
            'isActive' => 'is_active',
        ];

        $sortColumn = $sortColumnMap[$dto['sortField'] ?? 'name'] ?? 'name';
        $sortDirection = $dto['sortDirection'] ?? 'asc';
        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findOrFail(string $id): Vendor
    {
        return Vendor::query()
            ->withCount(['vendorAccounts', 'vendorChannels'])
            ->with('vendorChannels.paymentChannel')
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginateAccounts(array $dto): LengthAwarePaginator
    {
        $query = VendorAccount::query()->with('vendor');

        if (! empty($dto['search'])) {
            $searchTerm = $dto['search'];
            $query->where('name', 'like', "%{$searchTerm}%");
        }

        if (! empty($dto['vendorId'])) {
            $query->where('vendor_id', $dto['vendorId']);
        }

        if (! empty($dto['environment'])) {
            $query->where('environment', $dto['environment']);
        }

        $sortColumnMap = [
            'name' => 'name',
            'environment' => 'environment',
            'createdAt' => 'created_at',
        ];

        $sortColumn = $sortColumnMap[$dto['sortField'] ?? 'name'] ?? 'name';
        $sortDirection = $dto['sortDirection'] ?? 'asc';
        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findAccountOrFail(string $id): VendorAccount
    {
        return VendorAccount::query()->with('vendor')->findOrFail($id);
    }

    public function findActiveAccount(string $vendorAccountId, VendorEnvironment $environment): VendorAccount
    {
        $vendorAccount = VendorAccount::query()
            ->with('vendor')
            ->find($vendorAccountId);

        if (! $vendorAccount) {
            throw new BusinessException(
                'Vendor account not found.',
                404,
                'VENDOR_ACCOUNT_NOT_FOUND'
            );
        }

        if ($vendorAccount->environment !== $environment) {
            throw new BusinessException(
                "Vendor account environment mismatch. Expected {$environment->value}.",
                422,
                'VENDOR_ACCOUNT_ENVIRONMENT_MISMATCH'
            );
        }

        if (! $vendorAccount->vendor || ! $vendorAccount->vendor->is_active) {
            throw new BusinessException(
                'Parent vendor is inactive.',
                422,
                'VENDOR_INACTIVE'
            );
        }

        return $vendorAccount;
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginatePaymentMethods(array $dto): LengthAwarePaginator
    {
        $query = PaymentMethod::query()->withCount('paymentChannels');

        if (! empty($dto['search'])) {
            $searchTerm = $dto['search'];
            $query->where(function ($builder) use ($searchTerm) {
                $builder->where('name', 'like', "%{$searchTerm}%")
                    ->orWhere('code', 'like', "%{$searchTerm}%");
            });
        }

        if (array_key_exists('isActive', $dto) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortColumnMap = [
            'name' => 'name',
            'code' => 'code',
            'sortOrder' => 'sort_order',
            'createdAt' => 'created_at',
            'isActive' => 'is_active',
        ];

        $sortColumn = $sortColumnMap[$dto['sortField'] ?? 'sortOrder'] ?? 'sort_order';
        $sortDirection = $dto['sortDirection'] ?? 'asc';
        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findPaymentMethodOrFail(string $id): PaymentMethod
    {
        return PaymentMethod::query()->withCount('paymentChannels')->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginatePaymentChannels(array $dto): LengthAwarePaginator
    {
        $query = PaymentChannel::query()->with(['paymentMethod', 'vendorChannels.vendor']);

        if (! empty($dto['search'])) {
            $searchTerm = $dto['search'];
            $query->where(function ($builder) use ($searchTerm) {
                $builder->where('name', 'like', "%{$searchTerm}%")
                    ->orWhere('code', 'like', "%{$searchTerm}%");
            });
        }

        if (! empty($dto['paymentMethodId'])) {
            $query->where('payment_method_id', $dto['paymentMethodId']);
        }

        if (array_key_exists('isActive', $dto) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortColumnMap = [
            'name' => 'name',
            'code' => 'code',
            'sortOrder' => 'sort_order',
            'createdAt' => 'created_at',
            'isActive' => 'is_active',
        ];

        $sortColumn = $sortColumnMap[$dto['sortField'] ?? 'sortOrder'] ?? 'sort_order';
        $sortDirection = $dto['sortDirection'] ?? 'asc';
        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findPaymentChannelOrFail(string $id): PaymentChannel
    {
        return PaymentChannel::query()->with('paymentMethod')->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginateVendorChannels(array $dto): LengthAwarePaginator
    {
        $query = VendorChannel::query()->with(['vendor', 'paymentChannel.paymentMethod']);

        if (! empty($dto['search'])) {
            $searchTerm = $dto['search'];
            $query->where(function ($builder) use ($searchTerm) {
                $builder->where('vendor_channel_code', 'like', "%{$searchTerm}%")
                    ->orWhereHas('paymentChannel', function ($channelQuery) use ($searchTerm) {
                        $channelQuery->where('code', 'like', "%{$searchTerm}%")
                            ->orWhere('name', 'like', "%{$searchTerm}%");
                    })
                    ->orWhereHas('vendor', function ($vendorQuery) use ($searchTerm) {
                        $vendorQuery->where('code', 'like', "%{$searchTerm}%")
                            ->orWhere('name', 'like', "%{$searchTerm}%");
                    });
            });
        }

        if (! empty($dto['vendorId'])) {
            $query->where('vendor_id', $dto['vendorId']);
        }

        if (! empty($dto['paymentChannelId'])) {
            $query->where('payment_channel_id', $dto['paymentChannelId']);
        }

        if (array_key_exists('isActive', $dto) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortColumnMap = [
            'vendorChannelCode' => 'vendor_channel_code',
            'minAmount' => 'min_amount',
            'maxAmount' => 'max_amount',
            'defaultExpiryMinutes' => 'default_expiry_minutes',
            'supportsCancel' => 'supports_cancel',
            'isActive' => 'is_active',
            'createdAt' => 'created_at',
        ];

        $sortColumn = $sortColumnMap[$dto['sortField'] ?? 'vendorChannelCode'] ?? 'vendor_channel_code';
        $sortDirection = $dto['sortDirection'] ?? 'asc';
        $perPage = (int) ($dto['perPage'] ?? 15);
        $page = (int) ($dto['page'] ?? 1);

        return $query
            ->orderBy($sortColumn, $sortDirection)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findVendorChannelOrFail(string $id): VendorChannel
    {
        return VendorChannel::query()->with(['vendor', 'paymentChannel.paymentMethod'])->findOrFail($id);
    }

    /**
     * @return Collection<int, VendorChannel>
     */
    public function getAvailableChannelsForAccount(VendorAccount $account, ?int $amount = null): Collection
    {
        $account->loadMissing('vendor');

        if (! $account->vendor || ! $account->vendor->is_active) {
            return new Collection;
        }

        $query = VendorChannel::query()
            ->select('vendor_channels.*')
            ->join('payment_channels', 'payment_channels.id', '=', 'vendor_channels.payment_channel_id')
            ->join('payment_methods', 'payment_methods.id', '=', 'payment_channels.payment_method_id')
            ->with(['vendor', 'paymentChannel.paymentMethod'])
            ->where('vendor_channels.vendor_id', $account->vendor_id)
            ->where('vendor_channels.is_active', true)
            ->where('payment_channels.is_active', true)
            ->where('payment_methods.is_active', true);

        if ($amount !== null) {
            $query->where('vendor_channels.min_amount', '<=', $amount)
                ->where(function ($builder) use ($amount) {
                    $builder->whereNull('vendor_channels.max_amount')
                        ->orWhere('vendor_channels.max_amount', '>=', $amount);
                });
        }

        return $query
            ->orderBy('payment_methods.sort_order')
            ->orderBy('payment_channels.sort_order')
            ->get();
    }

    public function resolveVendorChannel(VendorAccount $account, string $paymentChannelCode, int $amount): VendorChannel
    {
        $account->loadMissing('vendor');

        if (! $account->vendor || ! $account->vendor->is_active) {
            throw new BusinessException(
                'Parent vendor is inactive.',
                422,
                'VENDOR_INACTIVE'
            );
        }

        $paymentChannel = PaymentChannel::query()
            ->with('paymentMethod')
            ->where('code', $paymentChannelCode)
            ->first();

        if (! $paymentChannel) {
            throw new BusinessException(
                "Payment channel '{$paymentChannelCode}' not found.",
                404,
                'PAYMENT_CHANNEL_NOT_FOUND'
            );
        }

        if (! $paymentChannel->paymentMethod || ! $paymentChannel->paymentMethod->is_active) {
            throw new BusinessException(
                "Payment method for channel '{$paymentChannelCode}' is inactive.",
                422,
                'PAYMENT_METHOD_INACTIVE'
            );
        }

        if (! $paymentChannel->is_active) {
            throw new BusinessException(
                "Payment channel '{$paymentChannelCode}' is inactive.",
                422,
                'PAYMENT_CHANNEL_INACTIVE'
            );
        }

        $vendorChannel = VendorChannel::query()
            ->with(['vendor', 'paymentChannel.paymentMethod'])
            ->where('vendor_id', $account->vendor_id)
            ->where('payment_channel_id', $paymentChannel->id)
            ->first();

        if (! $vendorChannel) {
            throw new BusinessException(
                "Payment channel '{$paymentChannelCode}' is not mapped for this vendor.",
                422,
                'VENDOR_CHANNEL_NOT_MAPPED'
            );
        }

        if (! $vendorChannel->is_active) {
            throw new BusinessException(
                "Vendor channel for '{$paymentChannelCode}' is inactive.",
                422,
                'VENDOR_CHANNEL_INACTIVE'
            );
        }

        if ($amount < $vendorChannel->min_amount) {
            throw new BusinessException(
                "Amount {$amount} is below the minimum allowed ({$vendorChannel->min_amount}) for '{$paymentChannelCode}'.",
                422,
                'AMOUNT_BELOW_MINIMUM'
            );
        }

        if ($vendorChannel->max_amount !== null && $amount > $vendorChannel->max_amount) {
            throw new BusinessException(
                "Amount {$amount} exceeds the maximum allowed ({$vendorChannel->max_amount}) for '{$paymentChannelCode}'.",
                422,
                'AMOUNT_ABOVE_MAXIMUM'
            );
        }

        return $vendorChannel;
    }

    public function adapterFor(Vendor|VendorAccount|string $vendor): VendorAdapterInterface
    {
        if ($vendor instanceof VendorAccount) {
            $vendor->loadMissing('vendor');
            $vendorCode = $vendor->vendor?->code instanceof VendorCode
                ? $vendor->vendor->code->value
                : (string) $vendor->vendor?->code;
        } elseif ($vendor instanceof Vendor) {
            $vendorCode = $vendor->code instanceof VendorCode
                ? $vendor->code->value
                : (string) $vendor->code;
        } else {
            $vendorCode = $vendor;
        }

        return match ($vendorCode) {
            VendorCode::SIMULATOR->value => app(SimulatorAdapter::class),
            VendorCode::E2PAY_FIUU->value => app(E2PayFiuuAdapter::class),
            default => throw new BusinessException(
                "Unsupported vendor adapter '{$vendorCode}'.",
                422,
                'UNSUPPORTED_VENDOR_ADAPTER'
            ),
        };
    }
}
