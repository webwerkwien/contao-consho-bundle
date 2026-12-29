<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\ContentElement;

use Contao\ContentModel;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\SqliteWithoutRowLocks;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Webwerkwien\ContaoConshoBundle\Controller\ContentElement\WithdrawalController;
use Webwerkwien\ContaoConshoBundle\Model\ShopModel;
use Webwerkwien\ContaoConshoBundle\Notification\OrderEventMail;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Withdrawal\DbalWithdrawalRepository;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalRecorder;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalWindowReader;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * The element "Vertrag widerrufen" (withdraw from contract; D-2, W1, W2,
 * E4, E6). Real services on SQLite, only the mail is a double.
 */
final class WithdrawalControllerTest extends TestCase
{
    private const SHOP = 1;
    private const OTHER_SHOP = 2;
    private const ROOT_PAGE = 5;
    private const PAGE = 11;
    private const URL = 'https://shop.example/widerruf.html';

    private Connection $connection;

    private RateLimiterFactory $limiter;

    /** @var list<int> the order of each confirmation that went out */
    private array $confirmed = [];

    /** @var list<array{int, string, string}> shop, address and language of each unassigned confirmation */
    private array $unassigned = [];

    private bool $mailWorks = true;

    protected function setUp(): void
    {
        $this->connection = SqliteWithoutRowLocks::connection(); // the withdrawal locks its order (K2)
        DcaSchema::create($this->connection, 'tl_consho_shop');
        DcaSchema::create($this->connection, 'tl_consho_order');
        DcaSchema::create($this->connection, 'tl_consho_order_status');
        // From the DCA (WG-7), not a copy: a hand-written schema goes stale with the next column.
        DcaSchema::create($this->connection, 'tl_consho_payment');
        DcaSchema::create($this->connection, 'tl_consho_order_item');
        DcaSchema::create($this->connection, 'tl_consho_delivery');
        DcaSchema::create($this->connection, 'tl_consho_delivery_item');
        WithdrawalSchema::create($this->connection);

        $this->connection->insert('tl_consho_shop', ['id' => self::SHOP, 'operatorAddress' => 'office@shop.example']);
        $this->connection->insert('tl_consho_shop', ['id' => self::OTHER_SHOP]);
        $this->connection->insert('tl_consho_order', ['id' => 7, 'shop' => self::SHOP, 'orderNumber' => 'WEB-00073', 'email' => 'Kundin@Example.org', 'grandTotal' => '10']);
        $this->connection->insert('tl_consho_order', ['id' => 8, 'shop' => self::OTHER_SHOP, 'orderNumber' => 'WEB-00080', 'email' => 'kundin@example.org', 'grandTotal' => '10']);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => 7, 'productName' => 'Wanderstock', 'quantity' => '1']);

        $this->limiter = new RateLimiterFactory(['id' => 'test', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '15 minutes'], new InMemoryStorage());
    }

    public function testZuerstNurVertragWiderrufen(): void
    {
        $data = $this->render();

        self::assertFalse($data['form']);
        self::assertNull($data['done']);
    }

    public function testGefundenWirdGespeichertUndAnDieAdresseDerBestellungBestaetigt(): void
    {
        $redirect = $this->post(['consho_withdrawal_orderNumber' => ' WEB-00073 ', 'consho_withdrawal_email' => 'kundin@example.org', 'consho_withdrawal_name' => 'Erika Muster', 'consho_withdrawal_part' => 'nur der Stock']);

        self::assertInstanceOf(RedirectResponseException::class, $redirect);
        self::assertSame(self::URL.'?consho_withdrawal=done', $redirect->getResponse()->headers->get('Location'), 'ohne Nummer (WA)');

        $row = $this->connection->fetchAssociative('SELECT source, scope, part, email FROM tl_consho_withdrawal');

        self::assertSame(['source' => 'form', 'scope' => 'part', 'part' => 'nur der Stock', 'email' => 'Kundin@Example.org'], $row, 'die Adresse der Bestellung, nicht die eingegebene');
        self::assertSame([7], $this->confirmed);
    }

    /**
     * WA, A1: if number and address do not match — the number does not exist,
     * the address does not match, the order belongs to another shop — the
     * withdrawal is stored anyway, without an order, and confirmed to the
     * address entered. Before that: "not found", nothing stored (W2).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function mismatches(): iterable
    {
        yield 'Nummer gibt es nicht' => ['WEB-99999', 'kundin@example.org'];
        yield 'Adresse passt nicht' => ['WEB-00073', 'jemand@example.org'];
        yield 'anderer Shop' => ['WEB-00080', 'kundin@example.org'];
    }

    /**
     * @dataProvider mismatches
     */
    public function testNichtGefundenWirdNichtZugeordnetGespeichert(string $number, string $email): void
    {
        $redirect = $this->post(['consho_withdrawal_orderNumber' => $number, 'consho_withdrawal_email' => $email, 'consho_withdrawal_name' => 'E', 'consho_withdrawal_message' => 'bitte']);

        self::assertInstanceOf(RedirectResponseException::class, $redirect);
        self::assertSame(self::URL.'?consho_withdrawal=done', $redirect->getResponse()->headers->get('Location'), 'dieselbe Antwort wie bei einem Treffer');

        $row = $this->connection->fetchAssociative('SELECT pid, shop, orderReference, email, message FROM tl_consho_withdrawal');

        self::assertSame(
            ['pid' => 0, 'shop' => self::SHOP, 'orderReference' => $number, 'email' => $email, 'message' => 'bitte'],
            \is_array($row) ? ['pid' => (int) $row['pid'], 'shop' => (int) $row['shop'], 'orderReference' => $row['orderReference'], 'email' => $row['email'], 'message' => $row['message']] : null,
        );
        self::assertSame([], $this->confirmed, 'keine Mail über eine Bestellung');
        self::assertSame([[self::SHOP, $email, 'de']], $this->unassigned);
    }

    /**
     * The field no person sees: filled in, the declaration is stored and the
     * answer is the same, but no confirmation goes to the address typed.
     */
    public function testEinAusgefuelltesFallenfeldSpeichertOhneMailAnDieEingegebeneAdresse(): void
    {
        $redirect = $this->post([
            'consho_withdrawal_orderNumber' => 'X',
            'consho_withdrawal_email' => 'fremd@example.net',
            'consho_withdrawal_name' => 'E',
            'consho_withdrawal_message' => 'Werbung',
            WithdrawalController::TRAP_FIELD => 'https://example.net',
        ]);

        self::assertInstanceOf(RedirectResponseException::class, $redirect);
        self::assertSame(self::URL.'?consho_withdrawal=done', $redirect->getResponse()->headers->get('Location'));
        self::assertSame('Werbung', $this->connection->fetchOne('SELECT message FROM tl_consho_withdrawal'));
        self::assertSame([], $this->unassigned);
        self::assertSame([], $this->confirmed);
    }

    /**
     * The template writes the field's name out; renamed on one side only, the
     * trap would never be posted and every declaration would be mailed.
     */
    public function testDasTemplateFuehrtDasFallenfeldUnterDemNamenDesControllers(): void
    {
        $template = (string) file_get_contents(\dirname(__DIR__, 3).'/contao/templates/content_element/consho_withdrawal.html.twig');

        self::assertStringContainsString('name="'.WithdrawalController::TRAP_FIELD.'"', $template);
    }

    /** E4: 5 attempts per IP in 15 minutes — every one counts, the stored ones too. */
    public function testDerSechsteVersuchWirdAbgewiesen(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            self::assertInstanceOf(RedirectResponseException::class, $this->post(['consho_withdrawal_orderNumber' => 'X', 'consho_withdrawal_email' => 'a@example.net', 'consho_withdrawal_name' => 'E']));
        }

        $data = $this->submit(['consho_withdrawal_orderNumber' => 'WEB-00073', 'consho_withdrawal_email' => 'kundin@example.org', 'consho_withdrawal_name' => 'E']);

        self::assertSame('tooMany', $data['error']);
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal'));
    }

    public function testFehlendeAngaben(): void
    {
        $data = $this->submit(['consho_withdrawal_orderNumber' => 'WEB-00073', 'consho_withdrawal_email' => '', 'consho_withdrawal_name' => 'E']);

        self::assertSame('missing', $data['error']);
        // Only the empty field is marked, with Contao's message and its label.
        self::assertSame(['email' => ['message' => 'ERR.mandatory', 'label' => 'CONSHO.withdrawal.orderEmail']], $data['field_errors']);
    }

    public function testFeldfehlerJeFehlerart(): void
    {
        $input = ['orderNumber' => '', 'email' => 'x', 'name' => '', 'part' => 'Teil }}', 'message' => ''];

        self::assertSame(['orderNumber', 'name'], array_keys(WithdrawalController::fieldErrors('missing', $input)));
        self::assertSame(['email' => ['message' => 'ERR.email', 'label' => null]], WithdrawalController::fieldErrors('emailInvalid', $input));
        self::assertSame(['part' => ['message' => 'CONSHO.withdrawal.insertTag', 'label' => null]], WithdrawalController::fieldErrors('insertTag', $input));
        self::assertSame([], WithdrawalController::fieldErrors('tooMany', $input));
        self::assertSame([], WithdrawalController::fieldErrors(null, $input));
    }

    /**
     * Refused in every field, the message included, and the form keeps what
     * was typed so it can be corrected (InsertTagGuard).
     */
    public function testEinInsertTagWirdAbgelehntUndNichtsGespeichert(): void
    {
        $found = ['consho_withdrawal_orderNumber' => 'WEB-00073', 'consho_withdrawal_email' => 'kunde@example.org', 'consho_withdrawal_name' => 'Erika Muster'];

        foreach (['consho_withdrawal_name' => 'Test {{env::host}}', 'consho_withdrawal_message' => '{{date}}', 'consho_withdrawal_part' => 'Teil }}'] as $field => $value) {
            $data = $this->submit([$field => $value] + $found);

            self::assertSame('insertTag', $data['error'], $field);
            self::assertSame($value, $data['input'][substr($field, \strlen('consho_withdrawal_'))], $field);
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal'));
    }

    /** The confirmation now goes to the address entered — it has to be one. */
    public function testUngueltigeAdresse(): void
    {
        $data = $this->submit(['consho_withdrawal_orderNumber' => 'WEB-00073', 'consho_withdrawal_email' => 'keine-adresse', 'consho_withdrawal_name' => 'E']);

        self::assertSame('emailInvalid', $data['error']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal'));
    }

    /**
     * WA: what does not fit into the column must not end as a 500 on MySQL —
     * a long name is shortened. The address does not need that:
     * FILTER_VALIDATE_EMAIL accepts at most 254 characters.
     */
    public function testLangerNameWirdGekuerzt(): void
    {
        // Built valid (labels at most 63 characters) so that only the length
        // decides (WA): 254 passes, 255 does not.
        $address = static fn (int $last): string => str_repeat('a', 64).'@'.implode('.', [str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', $last)]).'.at';
        self::assertSame(254, \strlen($address(58)));
        self::assertNotFalse(filter_var($address(58), \FILTER_VALIDATE_EMAIL));
        self::assertSame('emailInvalid', $this->submit(['consho_withdrawal_orderNumber' => 'X', 'consho_withdrawal_email' => $address(59), 'consho_withdrawal_name' => 'E'])['error'], 'über 254 Zeichen keine Adresse');

        self::assertInstanceOf(RedirectResponseException::class, $this->post(['consho_withdrawal_orderNumber' => 'X', 'consho_withdrawal_email' => 'e@example.org', 'consho_withdrawal_name' => str_repeat('ä', 300)]));

        self::assertSame(255, mb_strlen((string) $this->connection->fetchOne('SELECT name FROM tl_consho_withdrawal')));
    }

    /**
     * WA, B1: after the window the withdrawal is stored and marked, no longer
     * rejected — the answer to the customer is the same as within the window.
     */
    public function testNachFensterendeGespeichertWieImFenster(): void
    {
        $shipped = time() - 40 * 86400;
        $this->connection->insert('tl_consho_delivery', ['id' => 1, 'pid' => 7, 'shippedAt' => $shipped, 'reportedAt' => $shipped]);
        $this->connection->insert('tl_consho_delivery_item', ['pid' => 1, 'orderItem' => 1, 'quantity' => '1']);

        $redirect = $this->post(['consho_withdrawal_orderNumber' => 'WEB-00073', 'consho_withdrawal_email' => 'kundin@example.org', 'consho_withdrawal_name' => 'E']);

        self::assertInstanceOf(RedirectResponseException::class, $redirect);
        self::assertSame(self::URL.'?consho_withdrawal=done', $redirect->getResponse()->headers->get('Location'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT afterWindow FROM tl_consho_withdrawal'));
    }

    /**
     * WA: if the order rejects — here deadline 0 — the form no longer answers
     * "nicht mehr möglich" (no longer possible): that told a stranger that the
     * order exists. It stores unassigned, as without a match; the operator
     * assigns and rejects with a reason.
     */
    public function testLehntDieBestellungAbGleicheAntwortWieOhneTreffer(): void
    {
        $this->connection->update('tl_consho_shop', ['withdrawalDays' => 0], ['id' => self::SHOP]);

        $redirect = $this->post(['consho_withdrawal_orderNumber' => 'WEB-00073', 'consho_withdrawal_email' => 'kundin@example.org', 'consho_withdrawal_name' => 'E']);

        self::assertInstanceOf(RedirectResponseException::class, $redirect);
        self::assertSame(self::URL.'?consho_withdrawal=done', $redirect->getResponse()->headers->get('Location'));
        self::assertSame(['0', 'WEB-00073'], array_map('strval', $this->connection->fetchNumeric('SELECT pid, orderReference FROM tl_consho_withdrawal') ?: []));
        self::assertSame([], $this->confirmed, 'keine Mail mit Bestelldaten');
        self::assertSame([[self::SHOP, 'kundin@example.org', 'de']], $this->unassigned);
    }

    /**
     * WA: only the path without an order has a mail limit. If it then said
     * "not confirmed", a few attempts would reveal which pairs match — so the
     * same answer whether the mail went out or not (it is admitted in the log
     * and in the back end).
     */
    public function testOhneMailDieselbeAntwortWieMitMail(): void
    {
        $this->mailWorks = false;

        foreach ([['WEB-00073', 'kundin@example.org'], ['WEB-99999', 'jemand@example.org']] as [$number, $email]) {
            $redirect = $this->post(['consho_withdrawal_orderNumber' => $number, 'consho_withdrawal_email' => $email, 'consho_withdrawal_name' => 'E']);

            self::assertInstanceOf(RedirectResponseException::class, $redirect);
            self::assertSame(self::URL.'?consho_withdrawal=done', $redirect->getResponse()->headers->get('Location'), $number);
        }

        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_withdrawal WHERE confirmationSentAt IS NULL'), 'gespeichert, als unbestätigt erkennbar');
        self::assertNull($this->render('?consho_withdrawal=doneUnconfirmed')['done'], 'die alte Meldung gibt es nicht mehr');
    }

    public function testDieBestaetigungNachDemUmleiten(): void
    {
        $data = $this->render('?consho_withdrawal=done');

        self::assertSame('done', $data['done']);
        self::assertArrayNotHasKey('number', $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function render(string $query = ''): array
    {
        $template = $this->template();
        $this->controller()->respond($template, $this->model(), $this->request('GET', [], $query));

        return $template->getData();
    }

    /**
     * @param array<string, string> $post
     *
     * @return array<string, mixed>
     */
    private function submit(array $post): array
    {
        $template = $this->template();
        $this->controller()->respond($template, $this->model(), $this->request('POST', ['consho_withdrawal_action' => 'confirm'] + $post));

        return $template->getData();
    }

    /**
     * @param array<string, string> $post
     */
    private function post(array $post): \Throwable|null
    {
        try {
            $this->submit($post);
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    private function template(): FragmentTemplate
    {
        return new FragmentTemplate('content_element/consho_withdrawal', static fn (): Response => new Response());
    }

    /**
     * @param array<string, string> $post
     */
    private function request(string $method, array $post, string $query = ''): Request
    {
        $request = Request::create(self::URL.$query, $method, $post, [], [], ['REMOTE_ADDR' => '203.0.113.7']);
        $request->attributes->set('pageModel', $this->pageModel(self::PAGE));

        return $request;
    }

    private function model(): ContentModel
    {
        $model = $this->createMock(ContentModel::class);
        $model->method('row')->willReturn(['id' => 43]);

        return $model;
    }

    private function controller(): WithdrawalController&TestableWithdrawalElement
    {
        $windows = new WithdrawalWindowReader($this->connection, new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator()));

        $mail = $this->createStub(OrderEventMail::class);
        $mail->method('withdrawalReceived')->willReturnCallback(function (int $orderId): bool {
            $this->confirmed[] = $orderId;

            return $this->mailWorks;
        });
        $mail->method('withdrawalReceivedUnassigned')->willReturnCallback(function (int $shopId, string $email, string $language): bool {
            $this->unassigned[] = [$shopId, $email, $language];

            return $this->mailWorks;
        });

        $links = $this->createStub(OrderPageLink::class);
        $links->method('forMail')->willReturn(null);

        return new class(
            new ShopResolver($this->framework()),
            $this->connection,
            new WithdrawalRecorder($this->connection, TrackedWritesFactory::create($this->connection), $windows, new DbalWithdrawalRepository($this->connection), $mail, $links),
            $this->limiter,
        ) extends WithdrawalController implements TestableWithdrawalElement {
            public function respond(FragmentTemplate $template, ContentModel $model, Request $request): Response
            {
                return $this->getResponse($template, $model, $request);
            }
        };
    }

    private function framework(): ContaoFramework
    {
        $pages = [self::ROOT_PAGE => $this->pageModel(self::ROOT_PAGE, ['consho_shop' => self::SHOP, 'consho_currency' => 'EUR'])];

        $pageAdapter = $this->createMock(Adapter::class);
        $pageAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $parameters): PageModel|null => $pages[(int) ($parameters[0] ?? 0)] ?? null,
        );

        $shop = $this->createMock(ShopModel::class);
        $shop->method('__get')->willReturnMap([['id', self::SHOP], ['currency', 'EUR'], ['country', 'AT']]);

        $shopAdapter = $this->createMock(Adapter::class);
        $shopAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $parameters): ShopModel|null => self::SHOP === (int) ($parameters[0] ?? 0) ? $shop : null,
        );

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnMap([
            [PageModel::class, $pageAdapter],
            [ShopModel::class, $shopAdapter],
        ]);

        return $framework;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function pageModel(int $id, array $row = []): PageModel
    {
        $page = $this->createMock(PageModel::class);
        $page->method('__get')->willReturnMap([
            ['id', $id],
            ['type', self::ROOT_PAGE === $id ? 'root' : 'regular'],
            ['rootId', self::ROOT_PAGE],
            ['language', 'de'],
        ]);
        $page->method('row')->willReturn($row + ['id' => $id]);

        return $page;
    }
}

interface TestableWithdrawalElement
{
    public function respond(FragmentTemplate $template, ContentModel $model, Request $request): Response;
}
