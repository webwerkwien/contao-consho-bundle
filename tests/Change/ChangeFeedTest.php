<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Change;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Change\Change;
use Webwerkwien\ContaoConshoBundle\Change\ChangedObject;
use Webwerkwien\ContaoConshoBundle\Change\ChangeFeed;
use Webwerkwien\ContaoConshoBundle\Change\ChangePage;
use Webwerkwien\ContaoConshoBundle\Change\UnknownChangeNumber;
use Webwerkwien\ContaoConshoBundle\Cron\ChangeLogCron;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * What SQLite can show. That two transactions at the same time lose nothing
 * needs MySQL or MariaDB; here a late entry is played by its low id.
 */
final class ChangeFeedTest extends TestCase
{
    private Connection $connection;
    private ChangeFeed $feed;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($this->connection, 'tl_consho_change');
        DcaSchema::create($this->connection, 'tl_consho_projection_state');
        $this->feed = new ChangeFeed($this->connection);
    }

    public function testEachObjectComesOnceByItsLatestEntry(): void
    {
        $this->entry('order', 1);
        $this->entry('product', 1);
        $this->entry('order', 2);
        $this->entry('order', 1, action: 'delete', tstamp: 50);

        $page = $this->since(0);

        self::assertSame(['product 1 change', 'order 2 change', 'order 1 delete'], $this->told($page));
        self::assertSame(50, $page->changes[2]->changedAt);
        self::assertFalse($page->more);
    }

    public function testOnlyTheObjectsAskedForButTheNumberMovesOn(): void
    {
        $this->entry('stock', 1);
        $this->entry('order', 1);

        $page = $this->feed->since(0, [ChangedObject::Stock], 10);

        self::assertSame(['stock 1 change'], $this->told($page));
        self::assertSame($this->feed->current(), $page->next);
    }

    public function testNothingNewAnswersWithTheSameNumber(): void
    {
        $this->entry('order', 1);
        $next = $this->since(0)->next;

        self::assertSame([], $this->since($next)->changes);
        self::assertSame($next, $this->since($next)->next);
    }

    /** The trap the numbers exist for: id 11 is committed after 12 was read. */
    public function testAnEntryThatShowsLateIsNotMissed(): void
    {
        $this->entry('order', 1, id: 12);
        $next = $this->since(0)->next;
        $this->entry('order', 2, id: 11);

        self::assertSame(['order 2 change'], $this->told($this->since($next)));
    }

    public function testNumbersNeverRepeatOrFallBack(): void
    {
        foreach ([[500, 501, 700], [3, 4], [702], [650, 900]] as $ids) {
            $before = $this->feed->current();

            foreach ($ids as $id) {
                $this->entry('order', $id, id: $id);
            }

            self::assertSame(\count($ids), $this->feed->assignNumbers());

            $numbers = array_map('intval', $this->connection->fetchFirstColumn('SELECT number FROM tl_consho_change WHERE id IN ('.implode(',', $ids).') ORDER BY id'));
            self::assertGreaterThan($before, $numbers[0]);
            self::assertSame($numbers, array_unique($numbers));
        }

        self::assertSame(0, $this->feed->assignNumbers());
    }

    public function testMoreEntriesThanOneBatch(): void
    {
        $this->connection->transactional(function (): void {
            for ($i = 1; $i <= 2300; ++$i) {
                $this->entry('order', $i % 7 + 1);
            }
        });

        self::assertSame(2300, $this->feed->assignNumbers());
        self::assertSame(2293, $this->feed->compact());
        self::assertCount(7, $this->since(0)->changes);
    }

    public function testPagesLeaveNothingOut(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->entry('order', $i % 10 + 1);
        }

        $number = 0;
        $seen = [];

        do {
            $page = $this->since($number, 3);
            $seen = [...$seen, ...$this->told($page)];
            $number = $page->next;
        } while ($page->more);

        self::assertCount(10, $seen);
        self::assertCount(10, array_unique($seen));
        self::assertSame($this->feed->current(), $number);
    }

    public function testAnObjectChangingBetweenTwoPagesComesAgain(): void
    {
        $this->entry('order', 1);
        $this->entry('order', 2);
        $first = $this->since(0, 1);
        $this->entry('order', 1);

        self::assertSame(['order 2 change', 'order 1 change'], $this->told($this->since($first->next)));
    }

    public function testOnesOwnChangesAreLeftOut(): void
    {
        $this->entry('order', 1, 'api:4');
        $page = $this->since(0, except: 'api:4');

        self::assertSame([], $page->changes);
        self::assertSame($this->feed->current(), $page->next);
        self::assertSame(['order 1 change'], $this->told($this->since(0, except: 'api:5')));
    }

    /** @dataProvider beforeAndAfterCompacting */
    public function testSomebodyElsesChangeIsNotLostBehindOnesOwn(bool $compact): void
    {
        $this->entry('order', 1, 'backend');
        $this->entry('order', 1, 'api:4');
        $this->entry('order', 1, 'api:4');

        if ($compact) {
            self::assertSame(1, $this->feed->compact());
        }

        self::assertSame(['order 1 change'], $this->told($this->since(0, except: 'api:4')));
    }

    /**
     * Somebody else's change, and one's own behind the end of the page: told
     * by the later number, it would be looked for after the page that has it.
     */
    public function testSomebodyElsesChangeIsNotLostBetweenTwoPages(): void
    {
        $this->entry('order', 1, 'backend');
        $this->entry('order', 2, 'backend');
        $this->entry('order', 3, 'backend');
        $this->entry('order', 1, 'api:4', 'delete');

        $told = [];
        $number = 0;

        do {
            $page = $this->since($number, 1, 'api:4');
            $told = [...$told, ...$this->told($page)];
            $number = $page->next;
        } while ($page->more);

        self::assertSame(['order 1 delete', 'order 2 change', 'order 3 change'], $told);
    }

    /** The marker is gone or old, the numbers in the log are not. */
    public function testALostCounterGoesOnBehindTheHighestNumber(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->entry('order', $i);
        }

        $next = $this->since(0)->next;
        $this->connection->delete('tl_consho_projection_state', ['name' => 'change_number']);
        $this->entry('order', 9);

        self::assertSame(['order 9 change'], $this->told($this->since($next)));
    }

    /** After a restored backup: what this number stood for no longer exists here. */
    public function testANumberTheLogHasNotReachedIsRefused(): void
    {
        $this->entry('order', 1);
        $next = $this->since(0)->next;

        $this->expectException(UnknownChangeNumber::class);
        $this->since($next + 1);
    }

    /** Known already: the change from the back end is before the number asked with. */
    public function testAnOldChangeOfSomebodyElseDoesNotCount(): void
    {
        $this->entry('order', 1, 'backend');
        $next = $this->since(0)->next;
        $this->entry('order', 1, 'api:4');

        self::assertSame([], $this->since($next, except: 'api:4')->changes);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function beforeAndAfterCompacting(): iterable
    {
        yield 'before' => [false];
        yield 'after' => [true];
    }

    public function testCompactingChangesNoAnswer(): void
    {
        foreach (['shop', 'backend', 'api:4'] as $origin) {
            for ($i = 1; $i <= 30; ++$i) {
                $this->entry(['order', 'product'][$i % 2], $i % 4 + 1, $origin);
            }
        }

        $answers = fn (): array => array_map(
            fn (int $number): array => [$this->told($this->since($number)), $this->told($this->since($number, except: 'api:4'))],
            [0, 20, 45, 70, 85, 90],
        );
        $this->feed->assignNumbers();
        $before = $answers();
        (new ChangeLogCron($this->feed))();

        self::assertSame($before, $answers());
        self::assertSame(12, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_change'));
        self::assertSame(0, $this->feed->compact());
    }

    public function testNumberingInsideATransactionIsRefused(): void
    {
        $this->connection->beginTransaction();
        $this->expectException(\LogicException::class);
        $this->feed->assignNumbers();
    }

    private function entry(string $object, int $objectId, string $origin = 'shop', string $action = 'change', int $tstamp = 1, int|null $id = null): void
    {
        $this->connection->insert('tl_consho_change', [
            ...(null === $id ? [] : ['id' => $id]),
            'object' => $object, 'objectId' => $objectId, 'origin' => $origin, 'action' => $action, 'tstamp' => $tstamp,
        ]);
    }

    private function since(int $number, int $limit = 100, string $except = ''): ChangePage
    {
        return $this->feed->since($number, ChangedObject::cases(), $limit, $except);
    }

    /**
     * @return list<string>
     */
    private function told(ChangePage $page): array
    {
        return array_map(static fn (Change $change): string => $change->object->value.' '.$change->id.' '.$change->action->value, $page->changes);
    }
}
