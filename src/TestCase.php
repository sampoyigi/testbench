<?php

namespace SamPoyigi\Testbench;

use Closure;
use Igniter\Flame\Database\Model;
use Igniter\Flame\Exception\SystemException;
use Igniter\Main\Classes\ThemeManager;
use Igniter\System\Actions\SettingsModel;
use Igniter\System\Classes\ExtensionManager;
use Igniter\System\Database\Seeds\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\File;
use function Orchestra\Testbench\artisan;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    use DatabaseTransactions;

    protected $enablesPackageDiscoveries = true;

    /** Whether this process has made sure its parallel worker database exists. */
    protected static bool $parallelDatabaseEnsured = false;

    protected function setUp(): void
    {
        $this->resetStaticModelState();

        parent::setUp();
    }

    /**
     * Reset static state that would otherwise leak between tests. The application is flushed
     * after each test without being terminated, so core's terminating callbacks never run. A
     * model booted in an earlier test would not re-register its nicer events (beforeSave,
     * afterSave...) on the next test's event dispatcher, and settings models would keep
     * returning cached instances bound to the old application.
     */
    protected function resetStaticModelState(): void
    {
        Closure::bind(static fn(): array => Model::$eventsBooted = [], null, Model::class)();

        SettingsModel::clearInternalCache();
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.connections.mysql.strict', false);

        $this->useParallelWorkerDatabase($app);
    }

    /**
     * Point each parallel worker (pest --parallel) at its own database, `{database}_test_{TEST_TOKEN}`,
     * so that workers do not deadlock on a shared database. The database is created when missing
     * and migrated by igniter:up in defineDatabaseMigrations(), once per process.
     */
    protected function useParallelWorkerDatabase($app): void
    {
        $token = $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        if ($token === false || $token === null || $token === '') {
            return;
        }

        $config = $app['config'];
        $connection = $config->get('database.default');
        $key = sprintf('database.connections.%s.database', $connection);
        $database = $config->get($key);

        if (!is_string($database) || $database === '' || $database === ':memory:') {
            return;
        }

        $suffix = '_test_'.$token;
        if (!str_ends_with($database, $suffix)) {
            $database .= $suffix;
        }

        $config->set($key, $database);

        if (!static::$parallelDatabaseEnsured) {
            $this->createDatabaseIfMissing($config->get('database.connections.'.$connection), $database);
            static::$parallelDatabaseEnsured = true;
        }
    }

    protected function createDatabaseIfMissing(array $config, string $database): void
    {
        if (!in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            return;
        }

        $dsn = !empty($config['unix_socket'])
            ? sprintf('mysql:unix_socket=%s', $config['unix_socket'])
            : sprintf('mysql:host=%s;port=%s', $config['host'] ?? '127.0.0.1', $config['port'] ?? 3306);

        $pdo = new \PDO($dsn, $config['username'] ?? null, $config['password'] ?? null);
        $pdo->exec(sprintf(
            'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET %s COLLATE %s',
            str_replace('`', '``', $database),
            $config['charset'] ?? 'utf8mb4',
            $config['collation'] ?? 'utf8mb4_unicode_ci',
        ));
    }

    protected function getPackageProviders($app)
    {
        $app->afterResolving(ExtensionManager::class, function(ExtensionManager $manager) {
            $currentPath = realpath($_SERVER['PWD']);
            if (File::exists($currentPath.'/src/Extension.php')) {
                $manager->loadExtension($currentPath);
            }

            foreach (File::glob($_SERVER['PWD'].'/vendor/*/*/src/Extension.php') as $path) {
                try {
                    $manager->loadExtension(dirname($path, 2));
                } catch (SystemException) {
                    // Do nothing
                }
            }
        });

        $app->afterResolving(ThemeManager::class, function(ThemeManager $manager) {
            $currentPath = realpath($_SERVER['PWD']);
            if (File::exists($currentPath.'/theme.php')) {
                $manager->bootTheme($manager->loadTheme($currentPath));
            }

            foreach (File::glob($_SERVER['PWD'].'/vendor/*/*/theme.php') as $path) {
                rescue(fn() => $manager->bootTheme($manager->loadTheme(dirname($path))));
            }
        });

        return [
            \Igniter\Flame\ServiceProvider::class,
        ];
    }

    protected function defineDatabaseMigrations()
    {
        DatabaseSeeder::$seedDemo = true;

        if (!RefreshDatabaseState::$migrated) {
            artisan($this, 'igniter:up');

            $this->refreshApplication();

            $this->setUpParallelTestingCallbacks();

            RefreshDatabaseState::$migrated = true;
        }
    }
}
