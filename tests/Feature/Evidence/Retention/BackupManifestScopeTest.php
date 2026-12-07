<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence\Retention;

use App\Domain\Evidence\Retention\BackupManifest;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The backup manifest describes the database it is connected to, and nothing beside it.
 *
 * On MySQL and MariaDB a schema listing with no schema named covers every database the account
 * can see; on SQLite it covers every attached database. A manifest built from that listing
 * counts each name on its own connection, so a table that lives only in a neighbouring database
 * breaks the count with "table doesn't exist". That is what made the restore-drill tests flaky
 * under `--parallel` on MySQL: another worker's database briefly held a probe table, the
 * listing picked it up, and the count ran against a database that had never had it. On a
 * shared-hosting account that holds a second application's database it would break every
 * manifest.
 *
 * Each case puts a table in a neighbouring database the same connection can see, then requires
 * the manifest neither to count it nor to report it.
 */
class BackupManifestScopeTest extends TestCase
{
    use RefreshDatabase;

    private const NEIGHBOUR_TABLE = 'neighbour_only_table';

    private const SIDE_CONNECTION = 'manifest_scope_side';

    public function test_the_manifest_ignores_tables_in_a_neighbouring_database(): void
    {
        [$manifests, $cleanup] = $this->manifestBesideANeighbouringDatabase();

        try {
            // Built first: before the fix this is where MySQL failed, with the same 1146 the CI
            // flake showed.
            $manifest = $manifests->build();

            $this->assertArrayNotHasKey(self::NEIGHBOUR_TABLE, $manifest['tables']);
            $this->assertNotContains(self::NEIGHBOUR_TABLE, $manifests->tableNames());
            $this->assertSame(
                array_values(array_unique($manifests->tableNames())),
                $manifests->tableNames(),
                'A table name listed twice means the listing reached beyond this database.',
            );
            $this->assertSame([], $manifests->differencesFrom($manifest));
        } finally {
            $cleanup();
        }
    }

    /**
     * @return array{BackupManifest, Closure(): void}
     */
    private function manifestBesideANeighbouringDatabase(): array
    {
        $default = DB::connection();

        return match ($default->getDriverName()) {
            'sqlite' => $this->besideAnAttachedSqliteDatabase(),
            'mysql', 'mariadb' => $this->besideASiblingMysqlDatabase($default),
            default => $this->fail('No neighbouring-database fixture for '.$default->getDriverName()),
        };
    }

    /**
     * SQLite cannot ATTACH inside the transaction RefreshDatabase holds open, so this case
     * uses a connection of its own: a private in-memory database with the one table the
     * manifest reads beyond the listing, and a second in-memory database attached beside it.
     *
     * @return array{BackupManifest, Closure(): void}
     */
    private function besideAnAttachedSqliteDatabase(): array
    {
        config(['database.connections.'.self::SIDE_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);

        $connection = DB::connection(self::SIDE_CONNECTION);

        $connection->getSchemaBuilder()->create('artifacts', static function (Blueprint $table): void {
            $table->id();
            $table->string('kind');
            $table->string('sha256');
            $table->unsignedBigInteger('bytes');
            $table->timestamp('published_at')->nullable();
        });

        $connection->statement("attach database ':memory:' as neighbour");
        $connection->statement('create table neighbour.'.self::NEIGHBOUR_TABLE.' (id integer primary key)');

        return [
            new BackupManifest($connection),
            static fn () => DB::purge(self::SIDE_CONNECTION),
        ];
    }

    /**
     * The manifest runs on the test's own connection, exactly as in the drill. A second
     * connection creates a sibling database on the same server and commits a table into it, so
     * the DDL never touches the RefreshDatabase transaction. Reachable only inside the CI
     * database job: SafeTestCase refuses any other MySQL or MariaDB connection.
     *
     * @return array{BackupManifest, Closure(): void}
     */
    private function besideASiblingMysqlDatabase(Connection $default): array
    {
        $sibling = $default->getDatabaseName().'_neighbour';

        $config = $default->getConfig();
        unset($config['name']);
        config(['database.connections.'.self::SIDE_CONNECTION => $config]);

        $side = DB::connection(self::SIDE_CONNECTION);
        $side->statement('set session lock_wait_timeout = 10');
        $side->statement("drop database if exists `{$sibling}`");
        $side->statement("create database `{$sibling}`");
        $side->statement("create table `{$sibling}`.`".self::NEIGHBOUR_TABLE.'` (id int primary key)');

        return [
            new BackupManifest($default),
            static function () use ($side, $sibling): void {
                $side->statement("drop database if exists `{$sibling}`");
                DB::purge(self::SIDE_CONNECTION);
            },
        ];
    }
}
