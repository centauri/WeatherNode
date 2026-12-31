<?php

declare(strict_types=1);

namespace Tests\Feature\Update;

use App\Services\Update\DeployerService;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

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
        // Not the maintenance mode of the project the tests run in.
        config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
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
        $this->assertSame([], app(DeployerService::class)->getReleases(), 'nothing to roll back to by mistake');
    }

    /** What an update that was stopped while unpacking leaves behind. */
    public function test_a_half_unpacked_update_is_not_a_release_and_is_cleaned_up(): void
    {
        File::ensureDirectoryExists($this->root.'/releases/v1/app');
        File::ensureDirectoryExists($this->root.'/releases/.unpack-v2/app');
        File::put($this->root.'/releases/.unpack-v2/app/half.php', '');
        $this->assertSame(['v1'], array_column(app(DeployerService::class)->getReleases(), 'version'));

        $release = $this->deployTo('v2', ['app/whole.php' => 'new']);

        $this->assertSame('new', File::get($release.'/app/whole.php'));
        $this->assertFileDoesNotExist($release.'/app/half.php');
        $this->assertSame([], glob($this->root.'/releases/.unpack-*'));
        $this->assertEqualsCanonicalizing(['v1', 'v2'], array_column(app(DeployerService::class)->getReleases(), 'version'));
    }

    public function test_a_zip_with_one_root_folder_ends_up_in_the_right_place(): void
    {
        $release = $this->deployTo('v3', ['weathernode/app/a.php' => 'a', 'weathernode/VERSION' => 'v3']);

        $this->assertSame('v3', File::get($release.'/VERSION'));
        $this->assertDirectoryDoesNotExist($release.'/weathernode');
        $this->assertSame([], glob($this->root.'/releases/.unpack-*'));
    }

    /** The files of the running release stay as they are until maintenance mode. */
    public function test_unpacking_the_running_version_again_does_not_touch_it_while_online(): void
    {
        File::ensureDirectoryExists($this->root.'/shared/database');
        File::put($this->root.'/shared/database/database.sqlite', 'live');
        File::ensureDirectoryExists($this->root.'/releases/v4');
        symlink($this->root.'/shared/database', $this->root.'/releases/v4/database');
        File::put($this->root.'/releases/v4/VERSION', 'old');

        $before = null;
        Event::listen(MaintenanceModeEnabled::class, function () use (&$before): void {
            $before = [File::get($this->root.'/releases/v4/VERSION'), File::get($this->root.'/releases/v4/database/database.sqlite')];
        });

        $release = $this->deployTo('v4', ['VERSION' => 'new', 'database/migrations/x.php' => '']);

        $this->assertSame(['old', 'live'], $before);
        $this->assertSame('new', File::get($release.'/VERSION'));
        $this->assertSame('live', File::get($release.'/database/database.sqlite'));
        $this->assertDirectoryDoesNotExist($this->root.'/shared/database/migrations');
    }

    private function deployTo(string $version, array $files): string
    {
        config(['updater.health_check_enabled' => false]);
        $zip = new ZipArchive;
        $zip->open($this->root.'/release.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        // Without this the updater runs its commands on this project instead.
        $folder = str_contains((string) array_key_first($files), 'weathernode/') ? 'weathernode/' : '';
        $files[$folder.'artisan'] = '<?php exit(0);';
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        $result = app(DeployerService::class)->deploy($this->root.'/release.zip', $version);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertFalse(app()->isDownForMaintenance());

        return $this->root.'/releases/'.$version;
    }
}
