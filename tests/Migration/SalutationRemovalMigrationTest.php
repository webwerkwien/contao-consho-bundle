<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Migration\SalutationRemovalMigration;

/**
 * Nachlese KK-7: both salutation columns go, the rest of the row stays, and
 * the migration runs exactly while one of them exists.
 */
final class SalutationRemovalMigrationTest extends TestCase
{
    public function testLoeschtBeideSpaltenUndBehaeltDenRest(): void
    {
        $connection = $this->connection();
        $connection->executeStatement("CREATE TABLE tl_consho_order (id INTEGER PRIMARY KEY, salutation TEXT NOT NULL DEFAULT '', lastname TEXT NOT NULL DEFAULT '')");
        $connection->executeStatement("CREATE TABLE tl_member (id INTEGER PRIMARY KEY, gender TEXT NOT NULL DEFAULT '', consho_shippingSalutation TEXT NOT NULL DEFAULT '')");
        $connection->insert('tl_consho_order', ['id' => 1, 'salutation' => 'Frau', 'lastname' => 'Muster']);
        $connection->insert('tl_member', ['id' => 1, 'gender' => 'female', 'consho_shippingSalutation' => 'Herr']);

        $migration = new SalutationRemovalMigration($connection);

        self::assertTrue($migration->shouldRun());
        $migration->run();

        self::assertSame(['id', 'lastname'], $this->columns($connection, 'tl_consho_order'));
        self::assertSame(['gender', 'id'], $this->columns($connection, 'tl_member'), 'Contaos gender bleibt');
        self::assertSame('Muster', $connection->fetchOne('SELECT lastname FROM tl_consho_order WHERE id = 1'));
        self::assertFalse($migration->shouldRun(), 'danach nie wieder');
    }

    public function testNurEineSpalteVorhanden(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('CREATE TABLE tl_consho_order (id INTEGER PRIMARY KEY)');
        $connection->executeStatement("CREATE TABLE tl_member (id INTEGER PRIMARY KEY, consho_shippingSalutation TEXT NOT NULL DEFAULT '')");

        $migration = new SalutationRemovalMigration($connection);

        self::assertTrue($migration->shouldRun());
        self::assertStringEndsWith('tl_member.consho_shippingSalutation.', (string) $migration->run()->getMessage());
        self::assertSame(['id'], $this->columns($connection, 'tl_member'));
    }

    public function testOhneTabellenUndOhneSpaltenLaeuftSieNicht(): void
    {
        self::assertFalse((new SalutationRemovalMigration($this->connection()))->shouldRun());

        $connection = $this->connection();
        $connection->executeStatement('CREATE TABLE tl_consho_order (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE tl_member (id INTEGER PRIMARY KEY)');

        self::assertFalse((new SalutationRemovalMigration($connection))->shouldRun());
    }

    private function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    /**
     * @return list<string>
     */
    private function columns(Connection $connection, string $table): array
    {
        $names = array_map(static fn ($column): string => $column->getName(), $connection->createSchemaManager()->listTableColumns($table));
        sort($names);

        return $names;
    }
}
