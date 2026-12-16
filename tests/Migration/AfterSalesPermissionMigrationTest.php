<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Migration\AfterSalesPermissionMigration;

/**
 * Block Rechte, RM2: whoever could do the after-sales work before gets the
 * new permission, nobody else, and the migration runs exactly once.
 */
final class AfterSalesPermissionMigrationTest extends TestCase
{
    public function testGruppenMitBisherigemRechtBekommenEs(): void
    {
        $connection = $this->connection();
        $this->group($connection, 1, ['consho_order'], ['tl_consho_order::create', 'tl_consho_order::update']);
        $this->group($connection, 2, ['consho_order'], ['tl_consho_order::create']);
        $this->group($connection, 3, ['consho_subscription'], []);
        $this->group($connection, 4, ['consho_withdrawal'], []);
        $this->group($connection, 5, ['consho_complaint'], []);
        $this->group($connection, 6, ['consho_voucher'], []);
        $this->group($connection, 7, ['consho_product', 'consho_customer'], ['tl_consho_order::update']);
        $this->group($connection, 8, [], []);

        $migration = new AfterSalesPermissionMigration($connection);
        self::assertTrue($migration->shouldRun());
        self::assertStringContainsString('tl_user_group: 5', (string) $migration->run()->getMessage());

        self::assertSame([1, 3, 4, 5, 6], $this->granted($connection, 'tl_user_group'), 'Bestellung bearbeiten oder eines der vier Module; nur ansehen (2) und ohne Bestellmodul (7) nicht');
        self::assertFalse($migration->shouldRun(), 'danach nie wieder');
    }

    public function testBenutzerNurMitEigenenRechtenUndOhneAdmin(): void
    {
        $connection = $this->connection();
        $this->user($connection, 1, 'extend', '', ['consho_voucher']);
        $this->user($connection, 2, 'custom', '', ['consho_subscription']);
        $this->user($connection, 3, 'group', '', ['consho_voucher']);
        $this->user($connection, 4, 'custom', '1', ['consho_voucher']);
        $this->user($connection, 5, 'custom', '', ['consho_product']);

        (new AfterSalesPermissionMigration($connection))->run();

        self::assertSame([1, 2], $this->granted($connection, 'tl_user'), 'group erbt nur, Admin darf ohnehin alles');
    }

    public function testEntzogenesRechtKommtNichtZurueck(): void
    {
        $connection = $this->connection();
        $this->group($connection, 1, ['consho_voucher'], []);
        (new AfterSalesPermissionMigration($connection))->run();
        $connection->update('tl_user_group', ['consho_permissions' => null], ['id' => 1]);

        $migration = new AfterSalesPermissionMigration($connection);
        self::assertFalse($migration->shouldRun());
        self::assertSame([], $this->granted($connection, 'tl_user_group'));
    }

    /**
     * The schema update added the column to one table before the migration
     * ran: that table is granted like a new one, a filled one is left alone.
     */
    public function testSpalteNurInEinerTabelleVorhanden(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('ALTER TABLE tl_user_group ADD consho_permissions BLOB NULL');
        $this->group($connection, 1, ['consho_voucher'], []);
        $this->user($connection, 1, 'custom', '', ['consho_voucher']);

        $migration = new AfterSalesPermissionMigration($connection);
        self::assertTrue($migration->shouldRun());
        $migration->run();

        self::assertSame([1], $this->granted($connection, 'tl_user_group'), 'leere Spalte: wie neu');
        self::assertSame([1], $this->granted($connection, 'tl_user'));

        $filled = $this->connection();
        $filled->executeStatement('ALTER TABLE tl_user_group ADD consho_permissions BLOB NULL');
        $this->group($filled, 1, ['consho_voucher'], []);
        $this->group($filled, 2, ['consho_voucher'], []);
        $filled->update('tl_user_group', ['consho_permissions' => serialize([])], ['id' => 2]);

        (new AfterSalesPermissionMigration($filled))->run();
        self::assertSame([], $this->granted($filled, 'tl_user_group'), 'schon befüllt: bleibt, wie es ist');
    }

    public function testOhneTabellenLaeuftSieNicht(): void
    {
        self::assertFalse((new AfterSalesPermissionMigration(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])))->shouldRun());
    }

    private function connection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement("CREATE TABLE tl_user_group (id INTEGER PRIMARY KEY, modules BLOB NULL, cud BLOB NULL)");
        $connection->executeStatement("CREATE TABLE tl_user (id INTEGER PRIMARY KEY, inherit TEXT NOT NULL DEFAULT 'group', admin TEXT NOT NULL DEFAULT '', modules BLOB NULL, cud BLOB NULL)");

        return $connection;
    }

    /**
     * @param list<string> $modules
     * @param list<string> $cud
     */
    private function group(Connection $connection, int $id, array $modules, array $cud): void
    {
        $connection->insert('tl_user_group', ['id' => $id, 'modules' => serialize($modules), 'cud' => serialize($cud)]);
    }

    /**
     * @param list<string> $modules
     */
    private function user(Connection $connection, int $id, string $inherit, string $admin, array $modules): void
    {
        $connection->insert('tl_user', ['id' => $id, 'inherit' => $inherit, 'admin' => $admin, 'modules' => serialize($modules), 'cud' => serialize([])]);
    }

    /**
     * @return list<int>
     */
    private function granted(Connection $connection, string $table): array
    {
        $ids = [];

        foreach ($connection->fetchAllAssociative("SELECT id, consho_permissions FROM $table ORDER BY id") as $row) {
            if (null !== $row['consho_permissions'] && ['aftersales'] === unserialize((string) $row['consho_permissions'])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }
}
