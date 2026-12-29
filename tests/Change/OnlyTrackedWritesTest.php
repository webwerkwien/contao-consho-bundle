<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Change;

use PHPUnit\Framework\TestCase;

/**
 * Not a unit test — it reads the source instead of calling anything.
 *
 * A change written past TrackedWrites works, and whoever asks the log never
 * hears of it. No assertion about behaviour can catch that.
 */
final class OnlyTrackedWritesTest extends TestCase
{
    /**
     * Allowed for good, each with its reason. A new migration is not: it
     * writes tracked, or somebody misses what it changed.
     */
    private const ALLOWED = [
        'src/Change/TrackedWrites.php' => 'the tracked writes themselves',
        'src/Dev/CatalogSeedWriter.php' => 'test data, never on a live shop',
        'src/EventListener/DataContainer/AliasBatchListener.php' => 'manufacturers, types and groups; products go through the tracked writes',
        'src/EventListener/DataContainer/VariantDeleteListener.php' => 'variants and their rows; logs the main product itself',
        'src/Migration/AfterSalesPermissionMigration.php' => 'users and user groups',
        'src/Migration/ComplaintNumberMigration.php' => 'ran before the log existed',
        'src/Migration/ConfirmationBeforeMailMigration.php' => 'ran before the log existed',
        'src/Migration/DeliveryNotifiedMigration.php' => 'ran before the log existed',
        'src/Migration/OrderWithdrawalTermsMigration.php' => 'ran before the log existed',
        'src/Migration/RefundRowStateMigration.php' => 'ran before the log existed',
    ];

    /** Ids of rows in a table the log does not know. */
    private const OTHER_IDS = [
        'src/Payment/DbalPaymentAttemptRepository.php' => 'the attempt, which is no part of the order',
    ];

    public function testNothingElseWritesToATrackedTable(): void
    {
        $found = UntrackedWrites::in(\dirname(__DIR__, 2));
        $unknown = array_diff_key($found, self::ALLOWED);
        self::assertSame([], $unknown, 'These write to an order, a product or a stock without the change log. Use Change\TrackedWrites.');
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_keys($found))), 'These no longer do. Take them off the list.');
    }

    /** After a tracked insert the connection's lastInsertId() is the log's. */
    public function testWhoWritesTrackedDoesNotAskTheConnectionForTheId(): void
    {
        self::assertSame([], array_values(array_diff(UntrackedWrites::askingTheConnectionForTheId(\dirname(__DIR__, 2)), ['src/Change/TrackedWrites.php', ...array_keys(self::OTHER_IDS)])));
    }

    /**
     * @dataProvider snippets
     */
    public function testWhatCountsAsAWrite(string $code, bool $expected): void
    {
        self::assertSame($expected, [] !== UntrackedWrites::writes('<?php '.$code));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function snippets(): iterable
    {
        yield 'method' => ["\$this->connection->insert('tl_consho_payment', []);", true];
        yield 'SQL' => ["\$c->executeStatement('UPDATE tl_consho_order SET x = 1');", true];
        yield 'SQL over two lines' => ["\$c->executeStatement('DELETE\n FROM tl_consho_price WHERE 1');", true];
        yield 'joined delete' => ["\$c->executeStatement('DELETE i FROM tl_consho_order_item i');", true];
        yield 'variable table' => ['$connection->update($table, []);', true];
        yield 'constant table' => ['$connection->delete(self::TABLE, []);', true];
        yield 'table put into the SQL' => ["\$c->executeStatement(sprintf('UPDATE %s SET x = 1', \$t));", true];
        yield 'table appended to the SQL' => ["\$c->executeStatement('DELETE FROM '.\$t);", true];
        yield 'tracked' => ["\$this->writes->insert('tl_consho_payment', []);", false];
        yield 'tracked statement' => ["\$this->writes->statement('tl_consho_stock', f(\$id), 'UPDATE tl_consho_stock SET x = COALESCE(y, 0)');", false];
        yield 'statement naming another table' => ["\$this->writes->statement('tl_consho_order', \$id, 'UPDATE tl_consho_stock SET x = 1');", true];
        yield 'after a tracked statement' => ["\$this->writes->statement('tl_consho_stock', 1, 'UPDATE tl_consho_stock SET x = 1'); \$c->executeStatement('UPDATE tl_consho_stock SET x = 1');", true];
        yield 'another table' => ["\$this->connection->insert('tl_consho_cart', []);", false];
        yield 'a longer name' => ["\$c->executeStatement('UPDATE tl_consho_order_token SET x = 1');", false];
        yield 'reading' => ["\$c->fetchOne('SELECT 1 FROM tl_consho_order FOR UPDATE');", false];
        yield 'comment' => ["// UPDATE tl_consho_order SET x = 1\n", false];
    }
}
