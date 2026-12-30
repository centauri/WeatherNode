<?php

declare(strict_types=1);

namespace Tests\Feature\Update;

use App\Services\Update\DeployerService;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A host that stops PHP while an update is being unpacked must not leave the
 * site in maintenance mode, so unpacking comes first.
 */
class DeployMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/deploy-maintenance-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->root);
        config(['updater.deploy_root' => $this->root, 'updater.backup_enabled' => false]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_site_stays_online_when_unpacking_does_not_finish(): void
    {
        Event::fake([MaintenanceModeEnabled::class]);
        File::put($this->root.'/broken.zip', 'not a zip');

        $result = app(DeployerService::class)->deploy($this->root.'/broken.zip', 'v9999.01.0');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Failed to open ZIP file', $result['message']);
        Event::assertNotDispatched(MaintenanceModeEnabled::class);
    }
}
