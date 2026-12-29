<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Change;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\Change\ChangeLog;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOrigin;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;
use Webwerkwien\ContaoConshoBundle\Change\TrackedWrites;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

final class TrackedWritesTest extends TestCase
{
    private Connection $connection;
    private TrackedWrites $writes;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (ChangeOwner::tables() as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->writes = TrackedWritesFactory::create($this->connection);

        // Order 7 with delivery 70, withdrawal 71 and complaint 72; product 5
        // with variant 6; stock 60 of the variant.
        $this->connection->insert('tl_consho_order', ['id' => 7]);
        $this->connection->insert('tl_consho_delivery', ['id' => 70, 'pid' => 7]);
        $this->connection->insert('tl_consho_withdrawal', ['id' => 71, 'pid' => 7]);
        $this->connection->insert('tl_consho_complaint', ['id' => 72, 'pid' => 7]);
        $this->connection->insert('tl_consho_product', ['id' => 5]);
        $this->connection->insert('tl_consho_product', ['id' => 6, 'pid' => 5]);
        $this->connection->insert('tl_consho_stock', ['id' => 60, 'main' => 5, 'article' => 6]);
    }

    /**
     * Every table: insert, update and delete of a row reach its object.
     *
     * @dataProvider rows
     *
     * @param array<string, mixed> $row
     */
    public function testEveryTableReachesItsObject(string $table, array $row, string $object): void
    {
        self::assertSame(1, $this->writes->insert($table, $row));
        $id = $this->writes->lastInsertId();
        self::assertSame(1, $this->writes->update($table, ['tstamp' => 5], ['id' => $id]));
        self::assertSame(1, $this->writes->delete($table, ['id' => $id]));

        self::assertSame([$object.' change', $object.' change', $object.' change'], TrackedWritesFactory::entries($this->connection));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function rows(): iterable
    {
        foreach (['order_item', 'payment', 'delivery', 'document'] as $table) {
            yield $table => ['tl_consho_'.$table, ['pid' => 7], 'order 7'];
        }

        yield 'withdrawal' => ['tl_consho_withdrawal', ['pid' => 7, 'number' => 2], 'order 7'];
        yield 'complaint' => ['tl_consho_complaint', ['pid' => 7, 'number' => 2], 'order 7'];

        yield 'delivery_item' => ['tl_consho_delivery_item', ['pid' => 70], 'order 7'];
        yield 'withdrawal_item' => ['tl_consho_withdrawal_item', ['pid' => 71], 'order 7'];
        yield 'complaint_item' => ['tl_consho_complaint_item', ['pid' => 72], 'order 7'];
        yield 'variant' => ['tl_consho_product', ['pid' => 5], 'product 5'];
        yield 'translation' => ['tl_consho_translation', ['pid' => 6, 'ptable' => 'tl_consho_product', 'language' => 'de'], 'product 5'];
        yield 'stock_movement' => ['tl_consho_stock_movement', ['pid' => 60], 'stock 6'];

        foreach (['price', 'product_shop', 'product_property', 'product_option'] as $table) {
            yield $table.' of a product' => ['tl_consho_'.$table, ['pid' => 5], 'product 5'];
            yield $table.' of a variant' => ['tl_consho_'.$table, ['pid' => 6], 'product 5'];
        }
    }

    public function testTheProviderNamesEveryTableWithARule(): void
    {
        $covered = array_unique(array_column(iterator_to_array(self::rows()), 0));

        // These three are objects themselves, see below.
        self::assertEqualsCanonicalizing(ChangeOwner::tables(), array_unique([...$covered, 'tl_consho_order', 'tl_consho_product', 'tl_consho_stock']));
    }

    public function testAnObjectThatIsGoneIsReportedAsDeleted(): void
    {
        $this->writes->insert('tl_consho_order', ['orderNumber' => 'A-1']);
        $order = $this->writes->lastInsertId();
        $this->writes->delete('tl_consho_order', ['id' => $order]);
        $this->writes->delete('tl_consho_product', ['id' => 6]);
        $this->writes->delete('tl_consho_product', ['id' => 5]);
        $this->writes->delete('tl_consho_stock', ['id' => 60]);

        self::assertSame(
            ["order $order change", "order $order delete", 'product 5 change', 'product 5 delete', 'stock 6 delete'],
            TrackedWritesFactory::entries($this->connection),
        );
    }

    public function testNoRowHitMeansNoEntry(): void
    {
        self::assertSame(0, $this->writes->update('tl_consho_payment', ['tstamp' => 1], ['pid' => 7]));
        self::assertSame(0, $this->writes->delete('tl_consho_payment', ['pid' => 7]));
        self::assertSame(0, $this->writes->statement('tl_consho_order', 7, 'UPDATE tl_consho_order SET tstamp = 1 WHERE id = ? AND cancelledAt IS NOT NULL', [7]));

        self::assertSame([], TrackedWritesFactory::entries($this->connection));
    }

    public function testAStatementReportsTheObjectsOfTheRowsNamed(): void
    {
        self::assertSame(1, $this->writes->statement('tl_consho_order', 7, 'UPDATE tl_consho_order SET cancelledAt = ? WHERE id = ? AND cancelledAt IS NULL', [99, 7]));
        // The stock is row 60 and known by its article 6.
        self::assertSame(1, $this->writes->statement('tl_consho_stock', [60, 60, 0], 'UPDATE tl_consho_stock SET quantity = quantity - 1 WHERE id = 60'));

        self::assertSame(['order 7 change', 'stock 6 change'], TrackedWritesFactory::entries($this->connection));
    }

    /** It would run, and nobody would hear of it. */
    public function testAStatementAboutNoRowIsRefusedBeforeItRuns(): void
    {
        try {
            $this->writes->statement('tl_consho_order', [], 'UPDATE tl_consho_order SET cancelledAt = 99');
            self::fail('Rows must be named.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order WHERE cancelledAt = 99'));
    }

    public function testAStatementThatDeletesTellsWhatIsGone(): void
    {
        $this->writes->statement('tl_consho_stock', 60, 'DELETE FROM tl_consho_stock WHERE id = 60', deletes: true);
        $this->writes->statement('tl_consho_product', 6, 'DELETE FROM tl_consho_product WHERE id = 6', deletes: true);
        $this->writes->statement('tl_consho_product', 5, 'DELETE FROM tl_consho_product WHERE id = 5', deletes: true);

        self::assertSame(['stock 6 delete', 'product 5 change', 'product 5 delete'], TrackedWritesFactory::entries($this->connection));
    }

    public function testACallersRollbackTakesTheEntryAlong(): void
    {
        $this->connection->beginTransaction();
        $this->writes->insert('tl_consho_payment', ['pid' => 7]);
        self::assertCount(1, TrackedWritesFactory::entries($this->connection));
        $this->connection->rollBack();

        self::assertSame([], TrackedWritesFactory::entries($this->connection));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment'));
    }

    /** Without the entry the change must not stay either. */
    public function testAFailingLogTakesTheWriteAlong(): void
    {
        $this->connection->executeStatement('DROP TABLE tl_consho_change');

        try {
            $this->writes->insert('tl_consho_payment', ['pid' => 7]);
            self::fail('The write went through without the log.');
        } catch (\Doctrine\DBAL\Exception) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment'));
    }

    /** A savepoint would hide a deadlock from the caller, see TrackedWrites. */
    public function testInsideACallersTransactionThereIsNoSavepoint(): void
    {
        $levels = [];
        $log = new ChangeLog($this->connection, new ChangeOrigin(new RequestStack()), function () use (&$levels): int {
            $levels[] = $this->connection->getTransactionNestingLevel();

            return 1;
        });
        $writes = new TrackedWrites($this->connection, new ChangeOwner($this->connection), $log);

        $writes->update('tl_consho_order', ['tstamp' => 1], ['id' => 7]);
        $this->connection->transactional(static fn (): int => $writes->update('tl_consho_order', ['tstamp' => 2], ['id' => 7]));

        self::assertSame([1, 1], $levels);
    }

    /** Callers retry on it, or answer that somebody was faster. */
    public function testTheExceptionOfAWriteReachesTheCallerUnchanged(): void
    {
        $this->connection->beginTransaction();

        try {
            $this->writes->insert('tl_consho_order', ['id' => 7]);
            self::fail('Expected the duplicate id to be refused.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame(1, $this->connection->getTransactionNestingLevel());
        $this->connection->commit();
        self::assertSame([], TrackedWritesFactory::entries($this->connection));
    }

    public function testTheNewIdIsTheRowsAndNotTheLogs(): void
    {
        $this->writes->insert('tl_consho_payment', ['pid' => 7]);
        $id = $this->writes->lastInsertId();

        self::assertSame(7, (int) $this->connection->fetchOne('SELECT pid FROM tl_consho_payment WHERE id = ?', [$id]));
        self::assertNotSame($id, (int) $this->connection->lastInsertId());
    }

    /** The case of the withdrawal that comes in without an order. */
    public function testARowWithoutAnOwnerIsReportedOnceItHasOne(): void
    {
        $this->writes->insert('tl_consho_withdrawal', ['pid' => 0, 'number' => 2]);
        self::assertSame([], TrackedWritesFactory::entries($this->connection));

        $this->writes->update('tl_consho_withdrawal', ['pid' => 7], ['id' => $this->writes->lastInsertId(), 'pid' => 0]);
        self::assertSame(['order 7 change'], TrackedWritesFactory::entries($this->connection));
    }

    public function testMovingARowReportsBothOwners(): void
    {
        $this->connection->insert('tl_consho_order', ['id' => 8, 'orderNumber' => 'A-8']);
        $this->writes->update('tl_consho_withdrawal', ['pid' => 8], ['id' => 71]);

        self::assertSame(['order 7 change', 'order 8 change'], TrackedWritesFactory::entries($this->connection));
    }

    /** Afterwards no row carries the old state any more — and others carried the new one before. */
    public function testTheOwnerIsFoundThoughTheCriteriaChange(): void
    {
        $this->connection->insert('tl_consho_payment', ['pid' => 8, 'payoutState' => 'done']);
        $this->connection->insert('tl_consho_payment', ['pid' => 7, 'payoutState' => 'requested']);
        self::assertSame(1, $this->writes->update('tl_consho_payment', ['payoutState' => 'done'], ['payoutState' => 'requested']));

        self::assertSame(['order 7 change'], TrackedWritesFactory::entries($this->connection));
    }

    public function testNullInTheCriteriaMeansIsNull(): void
    {
        $this->connection->insert('tl_consho_payment', ['pid' => 7, 'lockedAt' => null]);
        self::assertSame(1, $this->writes->update('tl_consho_payment', ['tstamp' => 3], ['lockedAt' => null]));

        self::assertSame(['order 7 change'], TrackedWritesFactory::entries($this->connection));
    }

    public function testATranslationOfAnotherTableIsNoProduct(): void
    {
        $this->writes->insert('tl_consho_translation', ['pid' => 5, 'ptable' => 'tl_consho_manufacturer', 'language' => 'de']);
        $this->writes->update('tl_consho_translation', ['tstamp' => 3], ['id' => $this->writes->lastInsertId()]);

        self::assertSame([], TrackedWritesFactory::entries($this->connection));
    }

    /** @dataProvider writesToAnUnknownTable */
    public function testATableWithoutARuleThrowsBeforeAnythingIsWritten(\Closure $write): void
    {
        DcaSchema::create($this->connection, 'tl_consho_cart');
        $this->connection->insert('tl_consho_cart', ['id' => 1, 'tstamp' => 1]);

        try {
            $write($this->writes);
            self::fail('Expected the table to be refused.');
        } catch (\LogicException) {
        }

        self::assertSame([1], array_map('intval', $this->connection->fetchFirstColumn('SELECT tstamp FROM tl_consho_cart')));
    }

    /**
     * @return iterable<string, array{\Closure(TrackedWrites): int}>
     */
    public static function writesToAnUnknownTable(): iterable
    {
        yield 'insert' => [static fn (TrackedWrites $writes): int => $writes->insert('tl_consho_cart', ['tstamp' => 2])];
        yield 'update' => [static fn (TrackedWrites $writes): int => $writes->update('tl_consho_cart', ['tstamp' => 2], ['id' => 1])];
        yield 'delete' => [static fn (TrackedWrites $writes): int => $writes->delete('tl_consho_cart', ['id' => 1])];
    }
}
