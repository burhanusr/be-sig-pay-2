<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Nwidart\Modules\Facades\Module;
use Tests\TestCase;

class ModularMonolithSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_five_modules_are_enabled(): void
    {
        foreach (['Auth', 'Gateway', 'Tenant', 'Payment', 'Webhook'] as $moduleName) {
            $this->assertTrue(
                Module::has($moduleName) && Module::isEnabled($moduleName),
                "Module {$moduleName} must exist and be enabled."
            );
        }
    }

    public function test_sanctum_personal_access_tokens_table_migrates_cleanly(): void
    {
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
    }
}
