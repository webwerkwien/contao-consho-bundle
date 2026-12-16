<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\Backend;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Webwerkwien\ContaoConshoBundle\Complaint\ComplaintDeliveryDates;
use Webwerkwien\ContaoConshoBundle\Complaint\ComplaintProcessing;
use Webwerkwien\ContaoConshoBundle\Complaint\ReplacementDelivery;
use Webwerkwien\ContaoConshoBundle\Controller\Backend\ComplaintBackendController;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryContents;
use Webwerkwien\ContaoConshoBundle\Pricing\MoneyFormatter;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * Who may open "Reklamation entscheiden" (block Reklamation, RK-4; block
 * Rechte, RM1): the right to edit the order AND the permission "After-sales".
 * The page itself is covered through ComplaintProcessing's tests.
 */
final class ComplaintBackendControllerTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE tl_consho_order (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE tl_consho_complaint (id INTEGER PRIMARY KEY, pid INTEGER NOT NULL)');
        $this->connection->insert('tl_consho_order', ['id' => 1]);
        $this->connection->insert('tl_consho_complaint', ['id' => 3, 'pid' => 1]);
    }

    public function testOhneAfterSalesRechtNichts(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(order: true, afterSales: false)($this->dc());
    }

    public function testOhneRechtAnDerBestellungNichts(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(order: false, afterSales: true)($this->dc());
    }

    private function controller(bool $order, bool $afterSales): ComplaintBackendController
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => match ($attribute) {
            ContaoCorePermissions::DC_PREFIX.'tl_consho_order' => $order,
            AfterSalesPermission::ATTRIBUTE => $afterSales,
            default => false,
        });

        $requests = new RequestStack();
        $requests->push(Request::create('/contao?do=consho_order&key=processComplaint&id=3'));

        // Not reached before the permission check: built without their
        // collaborators.
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new ComplaintBackendController(
            $this->connection,
            $security,
            $this->createStub(ContaoFramework::class),
            $requests,
            $this->createStub(ComplaintProcessing::class),
            new MoneyFormatter(),
            $this->createStub(Environment::class),
            $this->createStub(UrlGeneratorInterface::class),
            $bare(ReplacementDelivery::class),
            $bare(DeliveryContents::class),
            $bare(ComplaintDeliveryDates::class),
        );
    }

    private function dc(): DataContainer
    {
        $dc = $this->createStub(DataContainer::class);
        $dc->method('__get')->willReturnCallback(static fn (string $key): mixed => 'id' === $key ? 3 : null);

        return $dc;
    }
}
