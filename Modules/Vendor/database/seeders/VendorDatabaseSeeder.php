<?php

namespace Modules\Vendor\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\PaymentMethod;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;

class VendorDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $vendors = [
            [
                'code' => VendorCode::SIMULATOR,
                'name' => 'SIG Pay Simulator',
                'is_active' => true,
            ],
            [
                'code' => VendorCode::E2PAY_FIUU,
                'name' => 'E2Pay / Fiuu',
                'is_active' => true,
            ],
        ];

        foreach ($vendors as $vendor) {
            Vendor::updateOrCreate(
                ['code' => $vendor['code']->value],
                [
                    'name' => $vendor['name'],
                    'is_active' => $vendor['is_active'],
                ],
            );
        }

        $simulatorVendor = Vendor::where('code', VendorCode::SIMULATOR->value)->firstOrFail();
        $e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $accounts = [
            [
                'code' => 'simulator_sandbox',
                'vendor_id' => $simulatorVendor->id,
                'name' => 'SIG Pay Simulator Default',
                'environment' => VendorEnvironment::SANDBOX->value,
            ],
            [
                'code' => 'e2pay_sandbox',
                'vendor_id' => $e2payVendor->id,
                'name' => 'E2Pay / Fiuu Sandbox',
                'environment' => VendorEnvironment::SANDBOX->value,
            ],
            [
                'code' => 'e2pay_production',
                'vendor_id' => $e2payVendor->id,
                'name' => 'E2Pay / Fiuu Production',
                'environment' => VendorEnvironment::PRODUCTION->value,
            ],
        ];

        foreach ($accounts as $account) {
            VendorAccount::updateOrCreate(
                ['code' => $account['code']],
                [
                    'vendor_id' => $account['vendor_id'],
                    'name' => $account['name'],
                    'environment' => $account['environment'],
                ],
            );
        }

        $paymentMethods = [
            ['code' => 'VA', 'name' => 'Virtual Account', 'sort_order' => 1],
            ['code' => 'QRIS', 'name' => 'QRIS', 'sort_order' => 2],
            ['code' => 'EWALLET', 'name' => 'E-Wallet', 'sort_order' => 3],
            ['code' => 'OTC', 'name' => 'Retail / Over The Counter', 'sort_order' => 4],
            ['code' => 'CARD', 'name' => 'Credit / Debit Card', 'sort_order' => 5],
            ['code' => 'IB', 'name' => 'Internet Banking', 'sort_order' => 6],
            ['code' => 'BNPL', 'name' => 'PayLater', 'sort_order' => 7],
        ];

        $seededMethods = [];

        foreach ($paymentMethods as $method) {
            $seededMethods[$method['code']] = PaymentMethod::updateOrCreate(
                ['code' => $method['code']],
                [
                    'name' => $method['name'],
                    'sort_order' => $method['sort_order'],
                    'is_active' => true,
                ],
            );
        }

        $paymentChannels = [
            ['method' => 'VA', 'code' => 'VA_BCA', 'name' => 'BCA Virtual Account', 'sort_order' => 1],
            ['method' => 'VA', 'code' => 'VA_MANDIRI', 'name' => 'Mandiri Virtual Account', 'sort_order' => 2],
            ['method' => 'VA', 'code' => 'VA_BRI', 'name' => 'BRI Virtual Account', 'sort_order' => 3],
            ['method' => 'VA', 'code' => 'VA_BNI', 'name' => 'BNI Virtual Account', 'sort_order' => 4],
            ['method' => 'VA', 'code' => 'VA_PERMATA', 'name' => 'Permata Virtual Account', 'sort_order' => 5],
            ['method' => 'VA', 'code' => 'VA_CIMB', 'name' => 'CIMB Niaga Virtual Account', 'sort_order' => 6],
            ['method' => 'VA', 'code' => 'VA_BSI', 'name' => 'BSI Virtual Account', 'sort_order' => 7],
            ['method' => 'QRIS', 'code' => 'QRIS', 'name' => 'QRIS', 'sort_order' => 1],
            ['method' => 'EWALLET', 'code' => 'EWALLET_OVO', 'name' => 'OVO', 'sort_order' => 1],
            ['method' => 'EWALLET', 'code' => 'EWALLET_GOPAY', 'name' => 'GoPay', 'sort_order' => 2],
            ['method' => 'EWALLET', 'code' => 'EWALLET_DANA', 'name' => 'DANA', 'sort_order' => 3],
            ['method' => 'EWALLET', 'code' => 'EWALLET_SHOPEEPAY', 'name' => 'ShopeePay', 'sort_order' => 4],
            ['method' => 'EWALLET', 'code' => 'EWALLET_LINKAJA', 'name' => 'LinkAja', 'sort_order' => 5],
            ['method' => 'OTC', 'code' => 'OTC_ALFAMART', 'name' => 'Alfamart', 'sort_order' => 1],
            ['method' => 'OTC', 'code' => 'OTC_INDOMARET', 'name' => 'Indomaret', 'sort_order' => 2],
            ['method' => 'CARD', 'code' => 'CREDIT_CARD', 'name' => 'Credit / Debit Card', 'sort_order' => 1],
            ['method' => 'IB', 'code' => 'IB_CIMB_OCTO', 'name' => 'OCTO Clicks (CIMB)', 'sort_order' => 1],
            ['method' => 'IB', 'code' => 'IB_DANAMON', 'name' => 'Danamon Online Banking', 'sort_order' => 2],
            ['method' => 'BNPL', 'code' => 'BNPL_KREDIVO', 'name' => 'Kredivo', 'sort_order' => 1],
            ['method' => 'BNPL', 'code' => 'BNPL_INDODANA', 'name' => 'Indodana', 'sort_order' => 2],
        ];

        $seededChannels = [];

        foreach ($paymentChannels as $channel) {
            $seededChannels[$channel['code']] = PaymentChannel::updateOrCreate(
                ['code' => $channel['code']],
                [
                    'payment_method_id' => $seededMethods[$channel['method']]->id,
                    'name' => $channel['name'],
                    'sort_order' => $channel['sort_order'],
                    'is_active' => true,
                ],
            );
        }

        $e2payVendor = Vendor::where('code', VendorCode::E2PAY_FIUU->value)->firstOrFail();

        $e2payChannelMap = [
            'VA_BCA' => ['code' => 'E2PAY_BCA_VA', 'min' => 10000, 'max' => null, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'VA_MANDIRI' => ['code' => 'E2PAY_MANDIRI_VA', 'min' => 10000, 'max' => null, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'VA_BRI' => ['code' => 'E2PAY_BRI_VA', 'min' => 10000, 'max' => null, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'VA_BNI' => ['code' => 'E2PAY_BNI_VA', 'min' => 10000, 'max' => null, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'VA_PERMATA' => ['code' => 'E2PAY_PERMATA_VA', 'min' => 10000, 'max' => null, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'VA_CIMB' => ['code' => 'E2PAY_CIMB_VA', 'min' => 10000, 'max' => null, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'VA_BSI' => ['code' => 'E2PAY_BSI_VA', 'min' => 10000, 'max' => null, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'QRIS' => ['code' => 'E2PAY_CIMB_QRIS', 'min' => 10000, 'max' => 10000000, 'expiry' => 15, 'cancel' => true, 'active' => true],
            'EWALLET_OVO' => ['code' => 'E2PAY_OVO', 'min' => 1000, 'max' => 10000000, 'expiry' => 15, 'cancel' => true, 'active' => true],
            'EWALLET_GOPAY' => ['code' => 'E2PAY_GOPAY', 'min' => 10000, 'max' => 10000000, 'expiry' => 15, 'cancel' => true, 'active' => true],
            'EWALLET_DANA' => ['code' => 'E2PAY_DANA', 'min' => 1000, 'max' => 10000000, 'expiry' => 15, 'cancel' => true, 'active' => true],
            'EWALLET_SHOPEEPAY' => ['code' => 'E2PAY_SHOPEEPAY_JUMPAPP', 'min' => 1000, 'max' => 10000000, 'expiry' => 15, 'cancel' => true, 'active' => true],
            'EWALLET_LINKAJA' => ['code' => 'E2PAY_LINKAJA_WCO', 'min' => 1000, 'max' => 10000000, 'expiry' => 15, 'cancel' => true, 'active' => true],
            'OTC_ALFAMART' => ['code' => 'E2PAY_ALFAMART', 'min' => 10000, 'max' => 5000000, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'OTC_INDOMARET' => ['code' => 'E2PAY_INDOMARET', 'min' => 10000, 'max' => 5000000, 'expiry' => 1440, 'cancel' => true, 'active' => true],
            'CREDIT_CARD' => ['code' => 'credit', 'min' => 10000, 'max' => null, 'expiry' => 60, 'cancel' => false, 'active' => false],
            'IB_CIMB_OCTO' => ['code' => 'E2PAY_CIMBOCTOCLICKS_IB', 'min' => 10000, 'max' => null, 'expiry' => 60, 'cancel' => true, 'active' => true],
            'IB_DANAMON' => ['code' => 'E2PAY_DBANKPRO_IB', 'min' => 10000, 'max' => null, 'expiry' => 60, 'cancel' => true, 'active' => true],
            'BNPL_KREDIVO' => ['code' => 'E2PAY_KREDIVO_FN', 'min' => 10000, 'max' => null, 'expiry' => 60, 'cancel' => true, 'active' => true],
            'BNPL_INDODANA' => ['code' => 'E2PAY_INDODANA_FN', 'min' => 10000, 'max' => null, 'expiry' => 60, 'cancel' => true, 'active' => true],
        ];

        foreach ($seededChannels as $channelCode => $paymentChannel) {
            $e2payConfig = $e2payChannelMap[$channelCode];

            VendorChannel::updateOrCreate(
                [
                    'vendor_id' => $simulatorVendor->id,
                    'payment_channel_id' => $paymentChannel->id,
                ],
                [
                    'vendor_channel_code' => $channelCode,
                    'min_amount' => $e2payConfig['min'],
                    'max_amount' => $e2payConfig['max'],
                    'default_expiry_minutes' => $e2payConfig['expiry'],
                    'supports_cancel' => true,
                    'is_active' => true,
                ],
            );

            VendorChannel::updateOrCreate(
                [
                    'vendor_id' => $e2payVendor->id,
                    'payment_channel_id' => $paymentChannel->id,
                ],
                [
                    'vendor_channel_code' => $e2payConfig['code'],
                    'min_amount' => $e2payConfig['min'],
                    'max_amount' => $e2payConfig['max'],
                    'default_expiry_minutes' => $e2payConfig['expiry'],
                    'supports_cancel' => $e2payConfig['cancel'],
                    'is_active' => $e2payConfig['active'],
                ],
            );
        }
    }
}
