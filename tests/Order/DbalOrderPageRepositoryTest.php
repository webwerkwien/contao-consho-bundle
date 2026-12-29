<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Order\DbalOrderPageRepository;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

final class DbalOrderPageRepositoryTest extends TestCase
{
    /** The first action confirms, every later one leaves the moment alone. */
    public function testTheAddressIsConfirmedOnce(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($connection, 'tl_consho_order');
        $connection->insert('tl_consho_order', ['id' => 7, 'orderNumber' => 'WEB-7']);
        $connection->insert('tl_consho_order', ['id' => 8, 'orderNumber' => 'WEB-8']);
        $orders = new DbalOrderPageRepository($connection, TrackedWritesFactory::create($connection));

        $orders->confirmEmail(7, 1000);
        $orders->confirmEmail(7, 2000);

        self::assertSame([1000, null], $connection->fetchFirstColumn('SELECT emailConfirmedAt FROM tl_consho_order ORDER BY id'));
        self::assertSame(['order 7 change'], TrackedWritesFactory::entries($connection));
    }
}
