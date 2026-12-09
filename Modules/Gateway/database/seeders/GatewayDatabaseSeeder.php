<?php

namespace Modules\Gateway\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Gateway\Enums\GatewayDriver;
use Modules\Gateway\Enums\PaymentChannelCategory;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;

class GatewayDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $configuredGateways = config('gateway.gateways', []);

        foreach ($configuredGateways as $code => $gatewayConfig) {
            if (!is_array($gatewayConfig)) {
                continue;
            }

            $driverValue = $gatewayConfig['driver'] ?? null;
            $driver = is_string($driverValue) ? GatewayDriver::tryFrom($driverValue) : null;

            if ($driver === null) {
                continue;
            }

            $gateway = PaymentGateway::query()->where('code', $code)->first();

            if ($gateway === null) {
                $gateway = PaymentGateway::create([
                    'code' => $code,
                    'driver' => $driver,
                    'name' => (string) ($gatewayConfig['name'] ?? strtoupper($code)),
                    'is_active' => true,
                ]);
            } else {
                $gateway->update([
                    'driver' => $driver,
                    'name' => (string) ($gatewayConfig['name'] ?? $gateway->name),
                ]);
            }

            $this->seedChannelsForDriver($gateway, $driver);
        }
    }

    private function seedChannelsForDriver(PaymentGateway $gateway, GatewayDriver $driver): void
    {
        $channels = match ($driver) {
            GatewayDriver::E2PAY => $this->e2payChannels(),
        };

        foreach ($channels as $index => $channelData) {
            $existing = PaymentChannel::query()
                ->where('payment_gateway_id', $gateway->id)
                ->where('code', $channelData['code'])
                ->first();

            $attributes = [
                'category' => $channelData['category'],
                'name' => $channelData['name'],
                'icon' => $channelData['icon'],
                'min_amount' => $channelData['min_amount'],
                'max_amount' => $channelData['max_amount'],
                'default_expiry_minutes' => $channelData['default_expiry_minutes'],
                'supports_cancel' => $channelData['supports_cancel'],
                'sort_order' => $index + 1,
            ];

            if ($existing === null) {
                PaymentChannel::create(array_merge($attributes, [
                    'payment_gateway_id' => $gateway->id,
                    'code' => $channelData['code'],
                    'is_active' => $channelData['default_is_active'] ?? true,
                ]));
            } else {
                // Preserve admin's operational is_active toggle on re-seed.
                $existing->update($attributes);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function e2payChannels(): array
    {
        return [
            [
                'category' => PaymentChannelCategory::VA,
                'code' => 'E2PAY_BCA_VA',
                'name' => 'BCA Virtual Account',
                'icon' => 'bca',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::VA,
                'code' => 'E2PAY_MANDIRI_VA',
                'name' => 'Mandiri Virtual Account',
                'icon' => 'mandiri',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::VA,
                'code' => 'E2PAY_BRI_VA',
                'name' => 'BRI Virtual Account',
                'icon' => 'bri',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::VA,
                'code' => 'E2PAY_BNI_VA',
                'name' => 'BNI Virtual Account',
                'icon' => 'bni',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::VA,
                'code' => 'E2PAY_PERMATA_VA',
                'name' => 'Permata Virtual Account',
                'icon' => 'permata',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::VA,
                'code' => 'E2PAY_CIMB_VA',
                'name' => 'CIMB Niaga Virtual Account',
                'icon' => 'cimb',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::VA,
                'code' => 'E2PAY_BSI_VA',
                'name' => 'BSI Virtual Account',
                'icon' => 'bsi',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::QRIS,
                'code' => 'E2PAY_CIMB_QRIS',
                'name' => 'QRIS',
                'icon' => 'qris',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 30,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::EWALLET,
                'code' => 'E2PAY_OVO',
                'name' => 'OVO',
                'icon' => 'ovo',
                'min_amount' => 1000,
                'max_amount' => null,
                'default_expiry_minutes' => 15,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::EWALLET,
                'code' => 'E2PAY_GOPAY',
                'name' => 'GoPay',
                'icon' => 'gopay',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 15,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::EWALLET,
                'code' => 'E2PAY_DANA',
                'name' => 'DANA',
                'icon' => 'dana',
                'min_amount' => 1000,
                'max_amount' => null,
                'default_expiry_minutes' => 15,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::EWALLET,
                'code' => 'E2PAY_SHOPEEPAY_JUMPAPP',
                'name' => 'ShopeePay',
                'icon' => 'shopeepay',
                'min_amount' => 1000,
                'max_amount' => null,
                'default_expiry_minutes' => 15,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::EWALLET,
                'code' => 'E2PAY_LINKAJA_WCO',
                'name' => 'LinkAja',
                'icon' => 'linkaja',
                'min_amount' => 1000,
                'max_amount' => null,
                'default_expiry_minutes' => 15,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::OTC,
                'code' => 'E2PAY_ALFAMART',
                'name' => 'Alfamart',
                'icon' => 'alfamart',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::OTC,
                'code' => 'E2PAY_INDOMARET',
                'name' => 'Indomaret',
                'icon' => 'indomaret',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 1440,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::CARD,
                'code' => 'credit',
                'name' => 'Credit Card (Visa / Mastercard)',
                'icon' => 'credit-card',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 30,
                'supports_cancel' => false,
                'default_is_active' => false,
            ],
            [
                'category' => PaymentChannelCategory::IB,
                'code' => 'E2PAY_CIMBOCTOCLICKS_IB',
                'name' => 'CIMB OCTO Clicks',
                'icon' => 'cimb',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 60,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::IB,
                'code' => 'E2PAY_DBANKPRO_IB',
                'name' => 'Danamon Online Banking',
                'icon' => 'danamon',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 60,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::BNPL,
                'code' => 'E2PAY_KREDIVO_FN',
                'name' => 'Kredivo',
                'icon' => 'kredivo',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 60,
                'supports_cancel' => true,
            ],
            [
                'category' => PaymentChannelCategory::BNPL,
                'code' => 'E2PAY_INDODANA_FN',
                'name' => 'Indodana',
                'icon' => 'indodana',
                'min_amount' => 10000,
                'max_amount' => null,
                'default_expiry_minutes' => 60,
                'supports_cancel' => true,
            ],
        ];
    }
}
