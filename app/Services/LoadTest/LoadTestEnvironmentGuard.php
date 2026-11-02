<?php

namespace App\Services\LoadTest;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Execution gate for the 10,000-order load-test command.
 *
 * Preview is allowed in local and testing. Writes require APP_ENV=local,
 * MySQL on localhost, and the live database name dropshipping.
 */
final class LoadTestEnvironmentGuard
{
    public const SHARED_DATABASE = 'dropshipping';

    /** @var list<string> */
    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    public function assertPreviewAllowed(): void
    {
        $env = strtolower((string) config('app.env'));
        if (! in_array($env, ['local', 'testing'], true)) {
            throw new RuntimeException(
                'Refusing to preview: APP_ENV must be "local" or "testing" (current: '.config('app.env').').'
            );
        }
    }

    public function assertCanExecute(string $databaseFlag): void
    {
        if (trim($databaseFlag) !== self::SHARED_DATABASE) {
            throw new RuntimeException(
                'Refusing to write: pass --database='.self::SHARED_DATABASE.' to opt in to the shared development database.'
            );
        }

        $env = strtolower((string) config('app.env'));
        if ($env !== 'local') {
            throw new RuntimeException(
                'Refusing to write: APP_ENV must be "local" (current: '.config('app.env').').'
            );
        }

        $connection = (string) config('database.default');
        $configuredName = (string) config("database.connections.{$connection}.database");
        $driver = strtolower((string) config("database.connections.{$connection}.driver"));
        $host = strtolower((string) config("database.connections.{$connection}.host"));

        if ($driver !== 'mysql') {
            throw new RuntimeException(
                'Refusing to write: the selected connection driver is "'.$driver.'". Writes are allowed only on MySQL database "'.self::SHARED_DATABASE.'".'
            );
        }

        if (! in_array($host, self::LOCAL_HOSTS, true)) {
            throw new RuntimeException(
                'Refusing to write: database host "'.$host.'" is not a localhost address.'
            );
        }

        $liveName = (string) DB::connection()->getDatabaseName();
        if ($configuredName !== self::SHARED_DATABASE || $liveName !== self::SHARED_DATABASE) {
            throw new RuntimeException(
                'Refusing to write: selected database is "'.$liveName.'" (configured "'.$configuredName.'"). '
                .'The --database flag and the live connection must both be "'.self::SHARED_DATABASE.'".'
            );
        }
    }
}
