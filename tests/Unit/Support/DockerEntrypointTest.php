<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use Tests\TestCase;

class DockerEntrypointTest extends TestCase
{
    private function entrypoint(): string
    {
        return file_get_contents(base_path('docker/entrypoint.sh'));
    }

    /**
     * The entrypoint used to end with "exec supervisord", so any command passed
     * to docker run was silently discarded and the container booted normally
     * instead. That makes one-off commands impossible and hides mistakes.
     */
    public function test_the_entrypoint_runs_a_command_passed_to_the_container(): void
    {
        $this->assertMatchesRegularExpression(
            '/exec\s+"\$@"/',
            $this->entrypoint(),
            'docker/entrypoint.sh must exec its arguments so `docker run <image> php artisan ...` works.'
        );
    }

    public function test_the_image_still_defaults_to_supervisord(): void
    {
        $this->assertMatchesRegularExpression(
            '/^CMD\s+\[.*supervisord/m',
            file_get_contents(base_path('Dockerfile')),
            'With the entrypoint exec-ing "$@", the default process has to come from CMD.'
        );
    }

    public function test_the_image_runs_artisan_as_www_data(): void
    {
        $docker = file_get_contents(base_path('Dockerfile'));
        $composer = strpos($docker, 'composer install');
        $wrap = strpos($docker, 'mv /usr/local/bin/php /usr/local/bin/php.real');

        $this->assertNotFalse($composer);
        $this->assertNotFalse($wrap);
        $this->assertGreaterThan($composer, $wrap, 'Composer has to run against the real php, before the wrapper replaces it.');
        $this->assertStringContainsString('docker/php-as-www-data.sh', $docker);
        $this->assertStringContainsString('command -v setpriv', $docker);
    }

    public function test_the_entrypoint_links_public_storage_itself(): void
    {
        $script = $this->entrypoint();

        $this->assertStringContainsString('ln -s ../storage/app/public "$APP_DIR/public/storage"', $script);
        $this->assertStringNotContainsString('storage:link', $script);
    }

    /**
     * Compiled views are kept on the storage volume. After an upgrade the old
     * ones could stay in use, because they were newer than the files in the
     * new image, and the dashboard kept showing the previous version.
     */
    public function test_every_start_clears_the_compiled_views_of_the_previous_image(): void
    {
        $script = $this->entrypoint();
        $clear = strpos($script, "\nphp artisan view:clear");

        $this->assertNotFalse($clear, 'It has to run on every start, so not inside an if block.');
        $this->assertLessThan(strpos($script, 'exec "$@"'), $clear);
        $this->assertMatchesRegularExpression(
            '/^php artisan view:clear[^\n]*\\\\\n\s+\|\| echo /m',
            $script,
            'The script runs with set -e, so a failed clear must not stop the container.'
        );
    }

    public function test_root_artisan_drops_to_www_data_and_keeps_the_environment(): void
    {
        [$dir, $cleanup] = $this->wrapperFakes();

        try {
            $env = $this->wrapperEnv($dir, '0');
            $this->runWrapper($env, ['artisan', 'migrate', '--force']);

            $setpriv = file_get_contents($dir.'/setpriv.args');
            $this->assertIsString($setpriv);
            $this->assertStringContainsString('--reuid=www-data', $setpriv);
            $this->assertStringContainsString('--regid=www-data', $setpriv);
            $this->assertStringContainsString('--init-groups', $setpriv);

            $ran = file_get_contents($dir.'/php.args');
            $this->assertIsString($ran);
            $this->assertStringContainsString('HOME=/tmp', $ran);
            $this->assertStringContainsString('USER=www-data', $ran);
            $this->assertStringContainsString('SENTINEL=kept', $ran);
            $this->assertStringContainsString('ARGS=artisan migrate --force', $ran);

            unlink($dir.'/setpriv.args');
            unlink($dir.'/php.args');
            $this->runWrapper($env, ['-r', 'echo hi']);
            $this->assertFileDoesNotExist($dir.'/setpriv.args');
            $ran = file_get_contents($dir.'/php.args');
            $this->assertIsString($ran);
            $this->assertStringContainsString('HOME=/root', $ran);
            $this->assertStringContainsString('USER=root', $ran);
            $this->assertStringContainsString('ARGS=-r echo hi', $ran);

            unlink($dir.'/php.args');
            $this->runWrapper($this->wrapperEnv($dir, '33'), ['/var/www/html/artisan', 'db:seed']);
            $this->assertFileDoesNotExist($dir.'/setpriv.args');
            $ran = file_get_contents($dir.'/php.args');
            $this->assertIsString($ran);
            $this->assertStringContainsString('ARGS=/var/www/html/artisan db:seed', $ran);
        } finally {
            $cleanup();
        }
    }

    /**
     * @return array{0: string, 1: \Closure(): void}
     */
    private function wrapperFakes(): array
    {
        $dir = sys_get_temp_dir().'/wn-php-wrap-'.bin2hex(random_bytes(4));
        mkdir($dir);

        file_put_contents($dir.'/id', <<<'SH'
#!/bin/sh
if [ "$1" = "-u" ]; then
    echo "${FAKE_UID:-0}"
    exit 0
fi
echo "id: unexpected" >&2
exit 1
SH);
        file_put_contents($dir.'/setpriv', <<<'SH'
#!/bin/sh
printf '%s\n' "$@" > "$SETPRIV_ARGS"
while [ $# -gt 0 ]; do
    if [ "$1" = "--" ]; then
        shift
        exec "$@"
    fi
    shift
done
echo "setpriv: no command" >&2
exit 1
SH);
        file_put_contents($dir.'/php.real', <<<'SH'
#!/bin/sh
{
    echo "HOME=$HOME"
    echo "USER=$USER"
    echo "SENTINEL=${SENTINEL-}"
    echo "ARGS=$*"
} > "$PHP_REAL_ARGS"
SH);
        chmod($dir.'/id', 0755);
        chmod($dir.'/setpriv', 0755);
        chmod($dir.'/php.real', 0755);

        return [$dir, function () use ($dir): void {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }];
    }

    /**
     * @return array<string, string>
     */
    private function wrapperEnv(string $dir, string $uid): array
    {
        return [
            'PATH' => $dir.':/usr/bin:/bin',
            'PHP_REAL' => $dir.'/php.real',
            'FAKE_UID' => $uid,
            'SETPRIV_ARGS' => $dir.'/setpriv.args',
            'PHP_REAL_ARGS' => $dir.'/php.args',
            'SENTINEL' => 'kept',
            'HOME' => '/root',
            'USER' => 'root',
        ];
    }

    /**
     * @param  array<string, string>  $env
     * @param  list<string>  $args
     */
    private function runWrapper(array $env, array $args): void
    {
        $command = array_merge(['sh', base_path('docker/php-as-www-data.sh')], $args);
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $this->assertSame(0, $code, $stdout."\n".$stderr);
    }
}
