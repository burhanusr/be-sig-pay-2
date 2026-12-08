<?php

namespace Modules\Vendor\Contracts;

use Modules\Vendor\Data\ParsedVendorCallback;
use Modules\Vendor\Data\VendorCallbackInput;
use Modules\Vendor\Data\VendorCancelRequest;
use Modules\Vendor\Data\VendorCancelResult;
use Modules\Vendor\Data\VendorChargeRequest;
use Modules\Vendor\Data\VendorChargeResult;
use Modules\Vendor\Data\VendorStatusRequest;
use Modules\Vendor\Data\VendorStatusResult;
use Modules\Vendor\Models\VendorAccount;
use Modules\Vendor\Models\VendorChannel;

interface VendorAdapterInterface
{
    public function vendorCode(): string;

    public function charge(VendorAccount $account, VendorChannel $channel, VendorChargeRequest $request): VendorChargeResult;

    public function checkStatus(VendorAccount $account, VendorStatusRequest $request): VendorStatusResult;

    public function cancel(VendorAccount $account, VendorCancelRequest $request): VendorCancelResult;

    public function extractCallbackReference(VendorCallbackInput $input): ?string;

    public function verifyAndParseCallback(VendorAccount $account, VendorCallbackInput $input): ParsedVendorCallback;

    public function acknowledgeCallback(VendorAccount $account, VendorCallbackInput $input): void;
}
