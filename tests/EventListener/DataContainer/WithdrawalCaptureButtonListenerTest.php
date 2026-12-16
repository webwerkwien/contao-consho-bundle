<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\WithdrawalCaptureButtonListener;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * "Widerruf erfassen" above an order's withdrawals: only for whoever may edit
 * the order and holds the permission "After-sales" (block Rechte, RM3), not
 * on an anonymised order.
 */
final class WithdrawalCaptureButtonListenerTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE tl_consho_order (id INTEGER PRIMARY KEY, anonymizedAt INTEGER NULL)');
        $this->connection->insert('tl_consho_order', ['id' => 7, 'anonymizedAt' => null]);
        $this->connection->insert('tl_consho_order', ['id' => 8, 'anonymizedAt' => 100]);
    }

    public function testMitBeidenRechtenFuehrtErZurErfassung(): void
    {
        $operation = $this->offer(7, order: true, afterSales: true);

        self::assertSame('/contao?capture', $operation->getUrl());
        self::assertNull($operation->getHtml(), 'shown');
    }

    public function testOhneAfterSalesRechtVerborgen(): void
    {
        self::assertSame('', $this->offer(7, order: true, afterSales: false)->getHtml());
    }

    public function testOhneRechtAnDerBestellungVerborgen(): void
    {
        self::assertSame('', $this->offer(7, order: false, afterSales: true)->getHtml());
    }

    public function testAnonymisiertVerborgen(): void
    {
        self::assertSame('', $this->offer(8, order: true, afterSales: true)->getHtml());
    }

    private function offer(int $orderId, bool $order, bool $afterSales): DataContainerOperation
    {
        $requests = new RequestStack();
        $requests->push(new Request(['do' => 'consho_order', 'table' => 'tl_consho_withdrawal', 'id' => (string) $orderId]));

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/contao?capture');

        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            ContaoCorePermissions::DC_PREFIX.'tl_consho_order' => $order,
            AfterSalesPermission::ATTRIBUTE => $afterSales,
            default => false,
        });

        $operation = new DataContainerOperation('capture', ['href' => 'key=captureWithdrawal', 'icon' => 'new.svg', 'label' => ['capture', '%s']], null, $this->createStub(DataContainer::class));
        (new WithdrawalCaptureButtonListener($requests, $router, $this->connection, $security))($operation);

        return $operation;
    }
}
