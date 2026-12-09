<?php

namespace Modules\Gateway\Services;

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Modules\Gateway\Adapters\E2PayAdapter;
use Modules\Gateway\Contracts\PaymentGatewayAdapterInterface;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Enums\GatewayDriver;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;

class GatewayService
{
    /**
     * @return list<string>
     */
    public function configuredEnvironments(PaymentGateway $gateway): array
    {
        $configured = [];

        foreach (Environment::cases() as $environment) {
            if ($this->isEnvironmentConfigured($gateway, $environment)) {
                $configured[] = $environment->value;
            }
        }

        return $configured;
    }

    public function isEnvironmentConfigured(PaymentGateway $gateway, Environment $environment): bool
    {
        $gatewayConfig = config("gateway.gateways.{$gateway->code}");

        if (!is_array($gatewayConfig)) {
            return false;
        }

        $envConfig = $gatewayConfig[$environment->value] ?? null;

        if (!is_array($envConfig)) {
            return false;
        }

        $requiredKeys = $this->adapterFor($gateway)->requiredCredentials();

        if ($requiredKeys === []) {
            return false;
        }

        foreach ($requiredKeys as $key) {
            $value = $envConfig[$key] ?? null;

            if (!is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    public function assertGatewayReadyForEnvironment(PaymentGateway $gateway, Environment $environment): void
    {
        if (!$gateway->is_active) {
            throw new BusinessException(
                'Payment gateway is currently inactive.',
                422,
                'GATEWAY_INACTIVE'
            );
        }

        if (!$this->isEnvironmentConfigured($gateway, $environment)) {
            throw new BusinessException(
                "Payment gateway '{$gateway->code}' is not configured for environment '{$environment->value}'.",
                422,
                'GATEWAY_ENVIRONMENT_NOT_CONFIGURED'
            );
        }
    }

    /**
     * @return Collection<int, PaymentChannel>
     */
    public function getActiveChannels(PaymentGateway $gateway): Collection
    {
        return PaymentChannel::query()
            ->where('payment_gateway_id', $gateway->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();
    }

    public function getAvailableChannels(PaymentGateway $gateway, int $amount): Collection
    {
        return PaymentChannel::query()
            ->where('payment_gateway_id', $gateway->id)
            ->where('is_active', true)
            ->where('min_amount', '<=', $amount)
            ->where(function ($query) use ($amount) {
                $query->whereNull('max_amount')
                    ->orWhere('max_amount', '>=', $amount);
            })
            ->orderBy('sort_order')
            ->get();
    }

    public function resolveActiveChannel(PaymentGateway $gateway, string $channelCode, int $amount): PaymentChannel
    {
        $channel = PaymentChannel::query()
            ->where('payment_gateway_id', $gateway->id)
            ->where('code', $channelCode)
            ->first();

        if ($channel === null) {
            throw new BusinessException(
                'Payment channel not found for this payment gateway.',
                404,
                'PAYMENT_CHANNEL_NOT_FOUND'
            );
        }

        if (!$channel->is_active) {
            throw new BusinessException(
                'Payment channel is currently inactive.',
                422,
                'PAYMENT_CHANNEL_INACTIVE'
            );
        }

        if ($amount < $channel->min_amount || ($channel->max_amount !== null && $amount > $channel->max_amount)) {
            throw new BusinessException(
                'Payment amount is outside the allowed range for this payment channel.',
                422,
                'AMOUNT_OUT_OF_RANGE'
            );
        }

        return $channel;
    }

    public function adapterFor(PaymentGateway $gateway): PaymentGatewayAdapterInterface
    {
        return match ($gateway->driver) {
            GatewayDriver::E2PAY => app(E2PayAdapter::class),
        };
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginateGateways(array $dto): LengthAwarePaginator
    {
        $query = PaymentGateway::query()->withCount('channels');

        if (!empty($dto['search'])) {
            $search = $dto['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if (isset($dto['driver']) && $dto['driver'] !== null) {
            $query->where('driver', $dto['driver']);
        }

        if (isset($dto['isActive']) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortMap = [
            'name' => 'name',
            'code' => 'code',
            'driver' => 'driver',
            'isActive' => 'is_active',
            'createdAt' => 'created_at',
        ];

        $sortColumn = $sortMap[$dto['sortField'] ?? 'name'] ?? 'name';
        $sortDirection = ($dto['sortDirection'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        return $query->orderBy($sortColumn, $sortDirection)
            ->paginate((int) ($dto['perPage'] ?? 15), ['*'], 'page', (int) ($dto['page'] ?? 1));
    }

    public function findGatewayOrFail(string $id): PaymentGateway
    {
        $gateway = PaymentGateway::query()
            ->withCount('channels')
            ->with('channels')
            ->find($id);

        if ($gateway === null) {
            throw new BusinessException('Payment gateway not found.', 404, 'PAYMENT_GATEWAY_NOT_FOUND');
        }

        return $gateway;
    }

    public function updateGatewayStatus(string $id, bool $isActive): PaymentGateway
    {
        $gateway = $this->findGatewayOrFail($id);
        $gateway->update(['is_active' => $isActive]);

        return $gateway->refresh()->loadCount('channels')->load('channels');
    }

    /**
     * @param  array<string, mixed>  $dto
     */
    public function paginatePaymentChannels(array $dto): LengthAwarePaginator
    {
        $query = PaymentChannel::query()
            ->whereNotNull('payment_gateway_id')
            ->with('paymentGateway');

        if (!empty($dto['search'])) {
            $search = $dto['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if (!empty($dto['paymentGatewayId'])) {
            $query->where('payment_gateway_id', $dto['paymentGatewayId']);
        }

        if (!empty($dto['category'])) {
            $query->where('category', $dto['category']);
        }

        if (isset($dto['isActive']) && $dto['isActive'] !== null) {
            $query->where('is_active', (bool) $dto['isActive']);
        }

        $sortMap = [
            'sortOrder' => 'sort_order',
            'name' => 'name',
            'code' => 'code',
            'category' => 'category',
            'minAmount' => 'min_amount',
            'isActive' => 'is_active',
            'createdAt' => 'created_at',
        ];

        $sortColumn = $sortMap[$dto['sortField'] ?? 'sortOrder'] ?? 'sort_order';
        $sortDirection = ($dto['sortDirection'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        return $query->orderBy($sortColumn, $sortDirection)
            ->paginate((int) ($dto['perPage'] ?? 15), ['*'], 'page', (int) ($dto['page'] ?? 1));
    }

    public function updatePaymentChannelStatus(string $id, bool $isActive): PaymentChannel
    {
        $channel = PaymentChannel::query()
            ->whereNotNull('payment_gateway_id')
            ->find($id);

        if ($channel === null) {
            throw new BusinessException('Payment channel not found.', 404, 'PAYMENT_CHANNEL_NOT_FOUND');
        }

        $channel->update(['is_active' => $isActive]);

        return $channel->refresh()->load('paymentGateway');
    }
}
