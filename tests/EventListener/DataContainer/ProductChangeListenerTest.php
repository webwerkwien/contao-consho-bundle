<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;
use Webwerkwien\ContaoConshoBundle\Change\ChangesUnderWay;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\ProductChangeListener;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * Products 5 and 9, variant 6 of 5, price 60 of the variant and 90 of 9 — no
 * number in two tables, so a mixed-up id shows.
 */
final class ProductChangeListenerTest extends TestCase
{
    private Connection $connection;

    private ChangesUnderWay $underWay;

    private ProductChangeListener $listener;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($this->connection, 'tl_consho_product');
        DcaSchema::create($this->connection, 'tl_consho_price');

        foreach ([[5, 0], [6, 5], [9, 0]] as [$id, $pid]) {
            $this->connection->insert('tl_consho_product', ['id' => $id, 'pid' => $pid, 'tstamp' => 1]);
        }

        $this->connection->insert('tl_consho_price', ['id' => 60, 'pid' => 6]);
        $this->connection->insert('tl_consho_price', ['id' => 90, 'pid' => 9]);

        $owner = new ChangeOwner($this->connection);
        $log = TrackedWritesFactory::log($this->connection);
        $this->underWay = new ChangesUnderWay($owner, $log);
        $this->listener = new ProductChangeListener($this->connection, $owner, $log, $this->underWay);
    }

    public function testASavedVariantCountsAsItsMainProduct(): void
    {
        $this->listener->onSubmitProduct($this->dc(6));
        $this->listener->onSubmitProduct($this->dc(9));

        $this->assertLogged(['product 5 change', 'product 9 change']);
    }

    public function testAPriceCountsAsItsProduct(): void
    {
        $this->listener->onSubmitPrice($this->dc(60));
        $this->listener->onSubmitPrice($this->dc(90));

        $this->assertLogged(['product 5 change', 'product 9 change']);
    }

    /** The one it left has changed as well: a variant less. */
    public function testAVariantMovedToAnotherProductChangesBoth(): void
    {
        $this->move(6, 9);

        $this->assertLogged(['product 5 change', 'product 9 change', 'product 5 change']);
    }

    public function testAMainProductMadeAVariantIsLoggedItselfAndItsNewParent(): void
    {
        $this->move(9, 5);

        $this->assertLogged(['product 9 change', 'product 5 change', 'product 9 change']);
    }

    /** Otherwise somebody would hear of a product that never was one. */
    public function testANewVariantIsOnlyItsMainProductsChange(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 12, 'pid' => 0, 'tstamp' => 0]);

        $this->move(12, 5);

        $this->assertLogged(['product 5 change']);
    }

    public function testTheSameParentIsNoMove(): void
    {
        self::assertSame(5, $this->listener->onSaveParent(5, $this->dc(6)));
        self::assertSame('', $this->listener->onSaveParent('', $this->dc(9)));
        $this->underWay->flush();

        $this->assertLogged([]);
    }

    public function testOnlyTheCopyIsLogged(): void
    {
        $this->connection->insert('tl_consho_product', ['id' => 12, 'pid' => 0]);
        $this->connection->insert('tl_consho_price', ['id' => 120, 'pid' => 12]);

        $this->listener->onCopyPrice(120, $this->dc(90));
        $this->listener->onCopyProduct(12, $this->dc(9));

        $this->assertLogged(['product 12 change', 'product 12 change']);
    }

    public function testADeletedProductAndADeletedPrice(): void
    {
        $this->listener->onDeleteProduct($this->dc(9), 1);
        $this->listener->onDeletePrice($this->dc(60), 2);
        $this->connection->delete('tl_consho_product', ['id' => 9]);
        $this->connection->delete('tl_consho_price', ['id' => 60]);
        $this->underWay->flush();

        $entries = TrackedWritesFactory::entries($this->connection);
        self::assertContains('product 9 delete', $entries);
        self::assertSame('product 5 change', $entries[1]);
        self::assertNotContains('product 5 delete', $entries);
    }

    public function testUndoAndARestoredVersion(): void
    {
        $this->listener->onUndo('tl_consho_product', ['id' => 6, 'pid' => 5], $this->dc(1));
        $this->listener->onUndo('tl_consho_price', ['id' => 90, 'pid' => 9], $this->dc(1));
        // Contao takes id and pid out of the data before it calls this.
        $this->listener->onRestoreVersion('tl_consho_price', 60, 2, ['net' => '1.0000']);

        $this->assertLogged(['product 5 change', 'product 9 change', 'product 5 change']);
    }

    /** Whatever Contao writes itself, on both tables, and after the callbacks that still write. */
    public function testEveryWayAMaskWritesIsCoveredAndComesLast(): void
    {
        $covered = [];
        $first = [];

        foreach ((new \ReflectionClass(ProductChangeListener::class))->getMethods() as $method) {
            foreach ($method->getAttributes(AsCallback::class) as $attribute) {
                $arguments = $attribute->getArguments();

                if (32 === ($arguments['priority'] ?? 0)) {
                    $first[] = [$arguments['table'], $arguments['target']];

                    continue;
                }

                $covered[$arguments['table']][] = $arguments['target'];
                self::assertSame(-32, $arguments['priority'] ?? 0, $method->getName());
            }
        }

        // A saved row stays saved where a later callback throws.
        self::assertSame([['tl_consho_product', 'config.onsubmit'], ['tl_consho_price', 'config.onsubmit']], $first);

        foreach (['tl_consho_product', 'tl_consho_price'] as $table) {
            foreach (['onsubmit', 'oncopy', 'ondelete', 'onundo', 'onrestore_version'] as $target) {
                self::assertContains('config.'.$target, $covered[$table], $table);
            }
        }

        // Elsewhere a new parent is written as a move, without onsubmit.
        self::assertContains('config.oncut', $covered['tl_consho_product']);
        self::assertContains('fields.pid.save', $covered['tl_consho_product']);
    }

    private function move(int $id, int $to): void
    {
        self::assertSame($to, $this->listener->onSaveParent($to, $this->dc($id)));
        $this->connection->update('tl_consho_product', ['pid' => $to], ['id' => $id]);
        $this->listener->onSubmitProduct($this->dc($id));
        $this->underWay->flush();
    }

    /**
     * @param list<string> $expected
     */
    private function assertLogged(array $expected): void
    {
        self::assertSame($expected, TrackedWritesFactory::entries($this->connection));
    }

    private function dc(int $id): DataContainer
    {
        $dc = $this->createMock(DataContainer::class);
        $dc->method('__get')->willReturnCallback(static fn (string $key): mixed => 'id' === $key ? $id : null);

        return $dc;
    }
}
