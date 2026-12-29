<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Change;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Webwerkwien\ContaoConshoBundle\Change\ChangedObject;
use Webwerkwien\ContaoConshoBundle\Change\ChangeFeed;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;
use Webwerkwien\ContaoConshoBundle\Change\ChangesUnderWay;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

final class ChangesUnderWayTest extends TestCase
{
    private Connection $connection;

    private ChangesUnderWay $underWay;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($this->connection, 'tl_consho_product');
        DcaSchema::create($this->connection, 'tl_consho_price');
        $this->underWay = new ChangesUnderWay(new ChangeOwner($this->connection), TrackedWritesFactory::log($this->connection));

        $this->connection->insert('tl_consho_product', ['id' => 5, 'pid' => 0]);
        $this->connection->insert('tl_consho_product', ['id' => 6, 'pid' => 5]);
        $this->connection->insert('tl_consho_price', ['id' => 60, 'pid' => 6]);
    }

    public function testADeletedProductIsGoneInTheEnd(): void
    {
        $this->underWay->about('tl_consho_product', 5);
        self::assertSame(['product 5 change'], TrackedWritesFactory::entries($this->connection), 'logged at once, should the request die');

        $this->connection->delete('tl_consho_product', ['id' => 5]);
        $this->underWay->flush();

        self::assertSame(['product 5 change', 'product 5 delete'], TrackedWritesFactory::entries($this->connection));
    }

    /** The owner is known only as long as the row is there. */
    public function testADeletedVariantOrPriceChangesTheMainProduct(): void
    {
        $this->underWay->about('tl_consho_price', 60);
        $this->connection->delete('tl_consho_price', ['id' => 60]);
        $this->underWay->about('tl_consho_product', 6);
        $this->connection->delete('tl_consho_product', ['id' => 6]);
        $this->underWay->flush();

        self::assertSame(['product 5 change'], array_values(array_unique(TrackedWritesFactory::entries($this->connection))));
    }

    /** What the second entry is for. */
    public function testWhoAsksBetweenTheCallbackAndTheDeletionHearsOfItAgain(): void
    {
        $feed = new ChangeFeed($this->connection);
        $this->underWay->about('tl_consho_price', 60);

        $feed->assignNumbers();
        $asked = $feed->current();
        $this->connection->delete('tl_consho_price', ['id' => 60]);
        $this->underWay->flush();
        $feed->assignNumbers();

        self::assertCount(1, $feed->since($asked, [ChangedObject::Product], 10)->changes);
    }

    public function testNothingIsLoggedTwiceOrCarriedIntoTheNextRequest(): void
    {
        $this->underWay->about('tl_consho_product', 5);
        $this->underWay->flush();
        $this->underWay->flush();
        self::assertSame(['product 5 change', 'product 5 change'], TrackedWritesFactory::entries($this->connection));

        $this->underWay->about('tl_consho_product', 5);
        $this->underWay->reset();
        $this->underWay->flush();
        self::assertSame(array_fill(0, 3, 'product 5 change'), TrackedWritesFactory::entries($this->connection));
    }

    public function testRunsAtTheEndOfARequestAndOfACommand(): void
    {
        $events = array_map(
            static fn (\ReflectionAttribute $attribute): string => $attribute->getArguments()['event'],
            (new \ReflectionMethod(ChangesUnderWay::class, 'flush'))->getAttributes(AsEventListener::class),
        );

        self::assertSame([KernelEvents::RESPONSE, ConsoleEvents::TERMINATE], $events);
    }
}
