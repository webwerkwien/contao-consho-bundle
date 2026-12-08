<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutCalculator;
use Webwerkwien\ContaoConshoBundle\Customer\ShopAddressMandatory;

/**
 * KK-6: in a shop, registration and "Persönliche Daten" ask for the address
 * the checkout needs.
 */
final class ShopAddressMandatoryTest extends TestCase
{
    private const SHOP_ROOT = 18;

    private const PLAIN_ROOT = 10;

    private Connection $connection;

    /** @var array<string, mixed>|null */
    private array|null $previous;

    protected function setUp(): void
    {
        $this->previous = $GLOBALS['TL_DCA']['tl_member'] ?? null;

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE tl_page (id INTEGER PRIMARY KEY, consho_shop INTEGER NOT NULL DEFAULT 0)');
        $this->connection->insert('tl_page', ['id' => self::SHOP_ROOT, 'consho_shop' => 1]);
        $this->connection->insert('tl_page', ['id' => self::PLAIN_ROOT, 'consho_shop' => 0]);

        // Contao's own: names and e-mail mandatory, the address not. "dateOfBirth" stands for a field the checkout does not need.
        $GLOBALS['TL_DCA']['tl_member']['fields'] = [
            'firstname' => ['eval' => ['mandatory' => true]],
            'lastname' => ['eval' => ['mandatory' => true]],
            'street' => ['eval' => []],
            'postal' => ['eval' => []],
            'city' => ['eval' => []],
            'country' => ['eval' => ['includeBlankOption' => true]],
            'email' => ['eval' => ['mandatory' => true, 'rgxp' => 'email']],
            'phone' => ['eval' => []],
            'dateOfBirth' => ['eval' => []],
        ];
    }

    protected function tearDown(): void
    {
        if (null === $this->previous) {
            unset($GLOBALS['TL_DCA']['tl_member']);
        } else {
            $GLOBALS['TL_DCA']['tl_member'] = $this->previous;
        }
    }

    public function testImShopSindDieFelderDerKassePflicht(): void
    {
        $this->load('tl_member', $this->frontend(self::SHOP_ROOT));

        foreach ([...CheckoutCalculator::REQUIRED_ADDRESS_FIELDS, 'email'] as $field) {
            self::assertTrue($GLOBALS['TL_DCA']['tl_member']['fields'][$field]['eval']['mandatory'] ?? false, $field);
        }

        // Nothing else changes.
        self::assertArrayNotHasKey('mandatory', $GLOBALS['TL_DCA']['tl_member']['fields']['phone']['eval']);
        self::assertArrayNotHasKey('mandatory', $GLOBALS['TL_DCA']['tl_member']['fields']['dateOfBirth']['eval']);
        self::assertTrue($GLOBALS['TL_DCA']['tl_member']['fields']['country']['eval']['includeBlankOption']);
    }

    public function testDerStartpunktSelbstZaehlt(): void
    {
        $request = $this->frontend(self::SHOP_ROOT);
        $request->attributes->set('pageModel', $this->page('root', 0, self::SHOP_ROOT));

        $this->load('tl_member', $request);

        self::assertTrue($GLOBALS['TL_DCA']['tl_member']['fields']['street']['eval']['mandatory'] ?? false);
    }

    public function testOhneShopBleibtContaosRegel(): void
    {
        $this->load('tl_member', $this->frontend(self::PLAIN_ROOT));

        self::assertArrayNotHasKey('mandatory', $GLOBALS['TL_DCA']['tl_member']['fields']['street']['eval']);
    }

    public function testImBackendBleibtContaosRegel(): void
    {
        $request = $this->frontend(self::SHOP_ROOT);
        $request->attributes->set('_scope', 'backend');

        $this->load('tl_member', $request);

        self::assertArrayNotHasKey('mandatory', $GLOBALS['TL_DCA']['tl_member']['fields']['street']['eval']);
    }

    public function testOhneAnfrageBleibtContaosRegel(): void
    {
        $this->load('tl_member', null);

        self::assertArrayNotHasKey('mandatory', $GLOBALS['TL_DCA']['tl_member']['fields']['street']['eval']);
    }

    public function testAndereTabellenBleibenUnberuehrt(): void
    {
        $this->load('tl_page', $this->frontend(self::SHOP_ROOT));

        self::assertArrayNotHasKey('mandatory', $GLOBALS['TL_DCA']['tl_member']['fields']['street']['eval']);
    }

    /**
     * A field another extension removed is not brought back as a bare
     * mandatory field without a widget.
     */
    public function testEinFehlendesFeldEntstehtNicht(): void
    {
        unset($GLOBALS['TL_DCA']['tl_member']['fields']['street']);

        $this->load('tl_member', $this->frontend(self::SHOP_ROOT));

        self::assertArrayNotHasKey('street', $GLOBALS['TL_DCA']['tl_member']['fields']);
    }

    private function load(string $table, Request|null $request): void
    {
        $requests = new RequestStack();

        if (null !== $request) {
            $requests->push($request);
        }

        $scope = static fn (string $name): RequestMatcherInterface => new class($name) implements RequestMatcherInterface {
            public function __construct(private readonly string $name)
            {
            }

            public function matches(Request $request): bool
            {
                return $this->name === $request->attributes->get('_scope');
            }
        };

        (new ShopAddressMandatory($this->connection, $requests, new ScopeMatcher($scope('backend'), $scope('frontend'), $requests)))($table);
    }

    private function frontend(int $rootId): Request
    {
        $request = Request::create('https://shop.example.com/registrieren');
        $request->attributes->set('_scope', 'frontend');
        $request->attributes->set('pageModel', $this->page('regular', $rootId));

        return $request;
    }

    private function page(string $type, int $rootId, int $id = 99): PageModel
    {
        $page = $this->createMock(PageModel::class);
        $page->method('__get')->willReturnMap([['id', $id], ['type', $type], ['rootId', $rootId]]);

        return $page;
    }
}
