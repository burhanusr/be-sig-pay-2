<?php

namespace Modules\Vendor\Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Vendor\Adapters\SimulatorAdapter;
use Modules\Vendor\Contracts\VendorAdapterInterface;
use Modules\Vendor\Database\Seeders\VendorDatabaseSeeder;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\PaymentChannel;
use Modules\Vendor\Models\PaymentMethod;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;
use Modules\Vendor\Services\VendorService;
use Tests\TestCase;

class VendorServiceTest extends TestCase
{
    use RefreshDatabase;

    private VendorService $vendorService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(VendorDatabaseSeeder::class);
        $this->vendorService = app(VendorService::class);
    }

    public function test_find_active_account_returns_account_when_active_and_environment_matches(): void
    {
        $seededAccount = VendorAccount::firstOrFail();

        $resolvedAccount = $this->vendorService->findActiveAccount(
            $seededAccount->id,
            VendorEnvironment::SANDBOX
        );

        $this->assertSame($seededAccount->id, $resolvedAccount->id);
        $this->assertTrue($resolvedAccount->relationLoaded('vendor'));
    }

    public function test_find_active_account_throws_not_found_for_unknown_account(): void
    {
        try {
            $this->vendorService->findActiveAccount(
                '00000000-0000-0000-0000-000000000000',
                VendorEnvironment::SANDBOX
            );
            $this->fail('Expected BusinessException was not thrown.');
        } catch (BusinessException $e) {
            $this->assertSame(404, $e->status);
            $this->assertSame('VENDOR_ACCOUNT_NOT_FOUND', $e->errorCode);
        }
    }

    public function test_find_active_account_throws_environment_mismatch_when_environment_differs(): void
    {
        $seededAccount = VendorAccount::firstOrFail();

        try {
            $this->vendorService->findActiveAccount(
                $seededAccount->id,
                VendorEnvironment::PRODUCTION
            );
            $this->fail('Expected BusinessException was not thrown.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('VENDOR_ACCOUNT_ENVIRONMENT_MISMATCH', $e->errorCode);
        }
    }

    public function test_find_active_account_throws_when_account_is_inactive(): void
    {
        $seededAccount = VendorAccount::firstOrFail();
        $seededAccount->update(['is_active' => false]);

        try {
            $this->vendorService->findActiveAccount(
                $seededAccount->id,
                VendorEnvironment::SANDBOX
            );
            $this->fail('Expected BusinessException was not thrown.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('VENDOR_ACCOUNT_INACTIVE', $e->errorCode);
        }
    }

    public function test_find_active_account_throws_when_parent_vendor_is_inactive(): void
    {
        $seededAccount = VendorAccount::with('vendor')->firstOrFail();
        $seededAccount->vendor->update(['is_active' => false]);

        try {
            $this->vendorService->findActiveAccount(
                $seededAccount->id,
                VendorEnvironment::SANDBOX
            );
            $this->fail('Expected BusinessException was not thrown.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('VENDOR_INACTIVE', $e->errorCode);
        }
    }

    public function test_get_available_channels_for_account_returns_ordered_active_channels_and_enforces_amount_bounds(): void
    {
        $simulatorAccount = VendorAccount::with('vendor')->firstOrFail();

        $allChannels = $this->vendorService->getAvailableChannelsForAccount($simulatorAccount);
        $this->assertCount(20, $allChannels);
        $this->assertSame('VA_BCA', $allChannels->first()->paymentChannel->code);
        $this->assertSame('BNPL_INDODANA', $allChannels->last()->paymentChannel->code);

        // Amount 5000 is below 10000 (VA/QRIS/GOPAY/OTC/CARD/IB/BNPL) and within 1000..10000000 (4 EWALLET channels)
        $smallAmountChannels = $this->vendorService->getAvailableChannelsForAccount($simulatorAccount, 5000);
        $this->assertCount(4, $smallAmountChannels);
        $this->assertSame(
            ['EWALLET_OVO', 'EWALLET_DANA', 'EWALLET_SHOPEEPAY', 'EWALLET_LINKAJA'],
            $smallAmountChannels->map(fn (VendorChannel $vc): string => $vc->paymentChannel->code)->values()->all()
        );

        // Amount 20000000 exceeds max_amount of QRIS/EWALLET (10M) and OTC (5M), leaving 7 VA + 1 CARD + 2 IB + 2 BNPL = 12
        $largeAmountChannels = $this->vendorService->getAvailableChannelsForAccount($simulatorAccount, 20000000);
        $this->assertCount(12, $largeAmountChannels);
    }

    public function test_get_available_channels_for_account_enforces_all_five_active_levels(): void
    {
        $simulatorAccount = VendorAccount::with('vendor')->firstOrFail();

        // Level 5: VendorChannel inactive
        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();
        $vaBcaMapping = VendorChannel::where('vendor_id', $simulatorAccount->vendor_id)
            ->where('payment_channel_id', $vaBca->id)
            ->firstOrFail();
        $vaBcaMapping->update(['is_active' => false]);
        $this->assertCount(19, $this->vendorService->getAvailableChannelsForAccount($simulatorAccount));
        $vaBcaMapping->update(['is_active' => true]);

        // Level 4: PaymentChannel inactive
        $vaBca->update(['is_active' => false]);
        $this->assertCount(19, $this->vendorService->getAvailableChannelsForAccount($simulatorAccount));
        $vaBca->update(['is_active' => true]);

        // Level 3: PaymentMethod inactive (VA has 7 channels)
        $vaMethod = PaymentMethod::where('code', 'VA')->firstOrFail();
        $vaMethod->update(['is_active' => false]);
        $this->assertCount(13, $this->vendorService->getAvailableChannelsForAccount($simulatorAccount));
        $vaMethod->update(['is_active' => true]);

        // Level 2: VendorAccount inactive
        $simulatorAccount->update(['is_active' => false]);
        $this->assertCount(0, $this->vendorService->getAvailableChannelsForAccount($simulatorAccount->refresh()));
        $simulatorAccount->update(['is_active' => true]);

        // Level 1: Vendor inactive
        $simulatorAccount->vendor->update(['is_active' => false]);
        $this->assertCount(0, $this->vendorService->getAvailableChannelsForAccount($simulatorAccount->refresh()));
    }

    public function test_resolve_vendor_channel_returns_active_mapping_when_all_levels_and_amount_are_valid(): void
    {
        $simulatorAccount = VendorAccount::with('vendor')->firstOrFail();

        $resolved = $this->vendorService->resolveVendorChannel($simulatorAccount, 'VA_BCA', 50000);

        $this->assertSame('VA_BCA', $resolved->vendor_channel_code);
        $this->assertTrue($resolved->relationLoaded('vendor'));
        $this->assertTrue($resolved->relationLoaded('paymentChannel'));
    }

    public function test_resolve_vendor_channel_throws_specific_business_exceptions_for_each_failure(): void
    {
        $simulatorAccount = VendorAccount::with('vendor')->firstOrFail();

        // Unknown channel code
        $this->assertResolveThrows($simulatorAccount, 'UNKNOWN_CHANNEL', 50000, 404, 'PAYMENT_CHANNEL_NOT_FOUND');

        // Amount below min_amount
        $this->assertResolveThrows($simulatorAccount, 'VA_BCA', 5000, 422, 'AMOUNT_BELOW_MINIMUM');

        // Amount above max_amount
        $this->assertResolveThrows($simulatorAccount, 'QRIS', 20000000, 422, 'AMOUNT_ABOVE_MAXIMUM');

        // Unmapped channel for vendor
        $vaBca = PaymentChannel::where('code', 'VA_BCA')->firstOrFail();
        $vaBcaMapping = VendorChannel::where('vendor_id', $simulatorAccount->vendor_id)
            ->where('payment_channel_id', $vaBca->id)
            ->firstOrFail();

        // Level 5: VendorChannel inactive
        $vaBcaMapping->update(['is_active' => false]);
        $this->assertResolveThrows($simulatorAccount, 'VA_BCA', 50000, 422, 'VENDOR_CHANNEL_INACTIVE');
        $vaBcaMapping->update(['is_active' => true]);

        // Unmapped
        $vaBcaMapping->delete();
        $this->assertResolveThrows($simulatorAccount, 'VA_BCA', 50000, 422, 'VENDOR_CHANNEL_NOT_MAPPED');

        // Level 4: PaymentChannel inactive
        $qris = PaymentChannel::where('code', 'QRIS')->firstOrFail();
        $qris->update(['is_active' => false]);
        $this->assertResolveThrows($simulatorAccount, 'QRIS', 50000, 422, 'PAYMENT_CHANNEL_INACTIVE');
        $qris->update(['is_active' => true]);

        // Level 3: PaymentMethod inactive
        $qrisMethod = PaymentMethod::where('code', 'QRIS')->firstOrFail();
        $qrisMethod->update(['is_active' => false]);
        $this->assertResolveThrows($simulatorAccount, 'QRIS', 50000, 422, 'PAYMENT_METHOD_INACTIVE');
        $qrisMethod->update(['is_active' => true]);

        // Level 2: VendorAccount inactive
        $simulatorAccount->update(['is_active' => false]);
        $this->assertResolveThrows($simulatorAccount->refresh(), 'QRIS', 50000, 422, 'VENDOR_ACCOUNT_INACTIVE');
        $simulatorAccount->update(['is_active' => true]);

        // Level 1: Vendor inactive
        $simulatorAccount->vendor->update(['is_active' => false]);
        $this->assertResolveThrows($simulatorAccount->refresh(), 'QRIS', 50000, 422, 'VENDOR_INACTIVE');
    }

    public function test_adapter_for_resolves_simulator_adapter_from_vendor_account_and_string(): void
    {
        $simulatorVendor = Vendor::where('code', VendorCode::SIMULATOR)->firstOrFail();
        $simulatorAccount = VendorAccount::where('vendor_id', $simulatorVendor->id)->firstOrFail();

        $fromVendor = $this->vendorService->adapterFor($simulatorVendor);
        $fromAccount = $this->vendorService->adapterFor($simulatorAccount);
        $fromString = $this->vendorService->adapterFor('simulator');

        $this->assertInstanceOf(VendorAdapterInterface::class, $fromVendor);
        $this->assertInstanceOf(SimulatorAdapter::class, $fromVendor);
        $this->assertInstanceOf(SimulatorAdapter::class, $fromAccount);
        $this->assertInstanceOf(SimulatorAdapter::class, $fromString);
        $this->assertSame('simulator', $fromVendor->vendorCode());
    }

    public function test_adapter_for_throws_business_exception_for_unsupported_vendor_code(): void
    {
        try {
            $this->vendorService->adapterFor('unknown_vendor');
            $this->fail('Expected BusinessException was not thrown.');
        } catch (BusinessException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('UNSUPPORTED_VENDOR_ADAPTER', $e->errorCode);
        }
    }

    private function assertResolveThrows(
        VendorAccount $account,
        string $channelCode,
        int $amount,
        int $expectedStatus,
        string $expectedErrorCode
    ): void {
        try {
            $this->vendorService->resolveVendorChannel($account, $channelCode, $amount);
            $this->fail("Expected BusinessException {$expectedErrorCode} was not thrown.");
        } catch (BusinessException $e) {
            $this->assertSame($expectedStatus, $e->status);
            $this->assertSame($expectedErrorCode, $e->errorCode);
        }
    }
}
