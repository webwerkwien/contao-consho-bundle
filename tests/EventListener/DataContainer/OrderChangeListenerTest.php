<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;
use Webwerkwien\ContaoConshoBundle\Change\ChangesUnderWay;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\OrderChangeListener;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * Order 7 with line 70, payment 600, delivery 700 and its item 7000,
 * complaint 800 and its item 8000 — no number in two tables, so a mixed-up id shows.
 */
final class OrderChangeListenerTest extends TestCase
{
    private Connection $connection;

    private ChangesUnderWay $underWay;

    private OrderChangeListener $listener;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_order', 'tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery', 'tl_consho_delivery_item', 'tl_consho_complaint', 'tl_consho_complaint_item'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_order', ['id' => 7, 'orderNumber' => 'WEB-7']);
        $this->connection->insert('tl_consho_order_item', ['id' => 70, 'pid' => 7]);
        $this->connection->insert('tl_consho_payment', ['id' => 600, 'pid' => 7]);
        $this->connection->insert('tl_consho_delivery', ['id' => 700, 'pid' => 7]);
        $this->connection->insert('tl_consho_delivery_item', ['id' => 7000, 'pid' => 700, 'orderItem' => 70]);
        $this->connection->insert('tl_consho_complaint', ['id' => 800, 'pid' => 7]);
        $this->connection->insert('tl_consho_complaint_item', ['id' => 8000, 'pid' => 800, 'orderItem' => 70]);

        $owner = new ChangeOwner($this->connection);
        $log = TrackedWritesFactory::log($this->connection);
        $this->underWay = new ChangesUnderWay($owner, $log);
        $this->listener = new OrderChangeListener($owner, $log, $this->underWay);
    }

    public function testWhateverIsSavedCountsAsItsOrder(): void
    {
        $this->listener->onSubmit($this->dc('tl_consho_order', 7));
        $this->assertLogged(1);

        $this->listener->onSubmit($this->dc('tl_consho_order_item', 70));
        $this->assertLogged(2);

        $this->listener->onSubmit($this->dc('tl_consho_delivery', 700));
        $this->assertLogged(3);

        $this->listener->onSubmit($this->dc('tl_consho_delivery_item', 7000));
        $this->assertLogged(4);

        $this->listener->onSubmit($this->dc('tl_consho_complaint', 800));
        $this->assertLogged(5);

        $this->listener->onSubmit($this->dc('tl_consho_complaint_item', 8000));
        $this->assertLogged(6);

        $this->listener->onSubmit($this->dc('tl_consho_payment', 600));
        $this->assertLogged(7);
    }

    public function testADeletedAndRestoredPaymentChangesItsOrder(): void
    {
        $this->listener->onDelete($this->dc('tl_consho_payment', 600), 1);
        $this->connection->delete('tl_consho_payment', ['id' => 600]);
        $this->underWay->flush();
        $this->assertLogged(2);

        $this->connection->insert('tl_consho_payment', ['id' => 600, 'pid' => 7]);
        $this->listener->onUndo('tl_consho_payment', ['id' => 600], $this->dc('tl_undo', 1));
        $this->assertLogged(3);
    }

    public function testADeletedAndRestoredComplaintChangesItsOrder(): void
    {
        $this->listener->onDelete($this->dc('tl_consho_complaint_item', 8000), 1);
        $this->connection->delete('tl_consho_complaint_item', ['id' => 8000]);
        $this->listener->onDelete($this->dc('tl_consho_complaint', 800), 1);
        $this->connection->delete('tl_consho_complaint', ['id' => 800]);
        $this->underWay->flush();
        self::assertSame(['order 7 change'], array_values(array_unique(TrackedWritesFactory::entries($this->connection))));
        $before = \count(TrackedWritesFactory::entries($this->connection));

        $this->connection->insert('tl_consho_complaint', ['id' => 800, 'pid' => 7]);
        $this->listener->onUndo('tl_consho_complaint', ['id' => 800], $this->dc('tl_undo', 1));
        $this->assertLogged($before + 1);
    }

    /** At once, and again when the row is gone: the order stays. */
    public function testADeletedDeliveryChangesItsOrder(): void
    {
        $this->listener->onDelete($this->dc('tl_consho_delivery', 700), 1);
        $this->assertLogged(1);

        $this->connection->delete('tl_consho_delivery', ['id' => 700]);
        $this->underWay->flush();
        $this->assertLogged(2);
    }

    public function testADeletedDeliveryItemChangesItsOrder(): void
    {
        $this->listener->onDelete($this->dc('tl_consho_delivery_item', 7000), 1);
        $this->connection->delete('tl_consho_delivery_item', ['id' => 7000]);
        $this->underWay->flush();

        $this->assertLogged(2);
    }

    public function testARestoredDeliveryChangesItsOrder(): void
    {
        $this->listener->onUndo('tl_consho_delivery', ['id' => 700], $this->dc('tl_undo', 1));
        $this->assertLogged(1);

        $this->listener->onUndo('tl_consho_delivery_item', ['id' => 7000], $this->dc('tl_undo', 1));
        $this->assertLogged(2);
    }

    /** Whatever the masks can write is covered, and they allow nothing else. */
    public function testEveryWayTheMasksCanWriteIsCovered(): void
    {
        $covered = [];

        foreach ((new \ReflectionClass(OrderChangeListener::class))->getMethods() as $method) {
            foreach ($method->getAttributes(AsCallback::class) as $attribute) {
                $arguments = $attribute->getArguments();
                $covered[$arguments['table']][$arguments['target']][] = $arguments['priority'] ?? 0;
            }
        }

        // Before the callbacks that may throw, and after those that write.
        $saved = ['config.onsubmit' => [32, -32]];
        $deletable = [...$saved, 'config.ondelete' => [-32], 'config.onundo' => [-32]];
        self::assertSame([
            'tl_consho_order' => $saved,
            'tl_consho_order_item' => $saved,
            'tl_consho_payment' => $deletable,
            'tl_consho_delivery' => $deletable,
            'tl_consho_delivery_item' => $deletable,
            'tl_consho_complaint' => $deletable,
            'tl_consho_complaint_item' => $deletable,
        ], $covered);

        foreach (array_keys($covered) as $table) {
            include __DIR__.'/../../../contao/dca/'.$table.'.php';
        }

        foreach (['tl_consho_order', 'tl_consho_order_item'] as $table) {
            self::assertTrue($GLOBALS['TL_DCA'][$table]['config']['notDeletable'] ?? false, $table);
            self::assertTrue($GLOBALS['TL_DCA'][$table]['config']['notCreatable'] ?? false, $table);
        }

        // Neither can a document be written there; notEditable refuses a new one too.
        include __DIR__.'/../../../contao/dca/tl_consho_document.php';

        foreach (['notEditable', 'notCopyable', 'notSortable', 'notDeletable'] as $lock) {
            self::assertTrue($GLOBALS['TL_DCA']['tl_consho_document']['config'][$lock] ?? false, 'tl_consho_document '.$lock);
        }

        // A withdrawal is only read there.
        foreach (['tl_consho_withdrawal', 'tl_consho_withdrawal_item'] as $table) {
            include __DIR__.'/../../../contao/dca/'.$table.'.php';

            foreach (['closed', 'notEditable', 'notCopyable', 'notSortable', 'notDeletable'] as $lock) {
                self::assertTrue($GLOBALS['TL_DCA'][$table]['config'][$lock] ?? false, $table.' '.$lock);
            }
        }

        foreach (['tl_consho_order', 'tl_consho_payment', 'tl_consho_delivery', 'tl_consho_delivery_item', 'tl_consho_complaint', 'tl_consho_complaint_item'] as $table) {
            self::assertTrue($GLOBALS['TL_DCA'][$table]['config']['notCopyable'] ?? false, $table);
        }

        foreach (['tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery', 'tl_consho_delivery_item', 'tl_consho_complaint', 'tl_consho_complaint_item'] as $table) {
            self::assertTrue($GLOBALS['TL_DCA'][$table]['config']['notSortable'] ?? false, $table);
        }
    }

    private function assertLogged(int $times): void
    {
        self::assertSame(array_fill(0, $times, 'order 7 change'), TrackedWritesFactory::entries($this->connection));
    }

    private function dc(string $table, int $id): DataContainer
    {
        $dc = $this->createMock(DataContainer::class);
        $dc->method('__get')->willReturnCallback(static fn (string $key): mixed => ['table' => $table, 'id' => $id][$key] ?? null);

        return $dc;
    }
}
