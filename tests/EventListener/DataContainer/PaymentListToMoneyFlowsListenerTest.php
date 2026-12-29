<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\PaymentListToMoneyFlowsListener;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

class PaymentListToMoneyFlowsListenerTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($this->connection, 'tl_consho_payment');
        $this->connection->insert('tl_consho_payment', ['id' => 65, 'pid' => 91, 'tstamp' => 1]);
        $this->connection->insert('tl_consho_payment', ['id' => 66, 'pid' => 91, 'tstamp' => 0]);
        $this->connection->insert('tl_consho_payment', ['id' => 67, 'pid' => 92, 'tstamp' => 0]);
    }

    public function testDieListeFuehrtZuDenGeldfluessen(): void
    {
        $redirect = $this->redirect($this->listener('/contao?do=consho_order&table=tl_consho_payment&id=91'));

        self::assertSame('/contao?do=consho_order&key=moneyFlows&id=91', $redirect);
    }

    /**
     * "Zurück" from a new payment not saved: the draft goes, as the list
     * itself would have deleted it.
     */
    public function testEinVerlassenerEntwurfWirdEntfernt(): void
    {
        $this->redirect($this->listener('/contao?do=consho_order&table=tl_consho_payment&id=91&revise=tl_consho_payment.66'));

        self::assertSame([65, 67], $this->left());
        self::assertSame(['order 91 change'], TrackedWritesFactory::entries($this->connection));
    }

    /** Only a draft, and only one of this order. */
    public function testEineGespeicherteOderFremdeZahlungBleibt(): void
    {
        foreach ([65, 67] as $id) {
            $this->redirect($this->listener('/contao?do=consho_order&table=tl_consho_payment&id=91&revise=tl_consho_payment.'.$id));
        }

        self::assertSame([65, 66, 67], $this->left());
        self::assertSame([], TrackedWritesFactory::entries($this->connection));
    }

    public function testEinFremderReviseBleibtUnberuehrt(): void
    {
        $this->redirect($this->listener('/contao?do=consho_order&table=tl_consho_payment&id=91&revise=tl_consho_order.66'));

        self::assertSame([65, 66, 67], $this->left());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notTheList(): iterable
    {
        yield 'editing' => ['/contao?do=consho_order&table=tl_consho_payment&act=edit&id=5', 'GET'];
        yield 'an operation' => ['/contao?do=consho_order&table=tl_consho_payment&key=refundPayment&id=5', 'GET'];
        yield 'a popup' => ['/contao?do=consho_order&table=tl_consho_payment&id=91&popup=1', 'GET'];
        yield 'a post' => ['/contao?do=consho_order&table=tl_consho_payment&id=91', 'POST'];
        yield 'no order' => ['/contao?do=consho_order&table=tl_consho_payment', 'GET'];
    }

    /**
     * @dataProvider notTheList
     */
    public function testNurDieListeEinerBestellung(string $uri, string $method): void
    {
        // No redirect: returns.
        $this->listener($uri, $method)();
        self::assertSame([65, 66, 67], $this->left());
    }

    private function listener(string $uri, string $method = 'GET'): PaymentListToMoneyFlowsListener
    {
        $requests = new RequestStack();
        $requests->push(Request::create($uri, $method));

        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $route, array $query): string => '/contao?'.http_build_query($query));

        return new PaymentListToMoneyFlowsListener($requests, TrackedWritesFactory::create($this->connection), $router);
    }

    /**
     * @return list<int>
     */
    private function left(): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_payment ORDER BY id'));
    }

    private function redirect(PaymentListToMoneyFlowsListener $listener): string
    {
        try {
            $listener();
        } catch (RedirectResponseException $e) {
            return (string) $e->getResponse()->headers->get('Location');
        }

        self::fail('no redirect');
    }
}
