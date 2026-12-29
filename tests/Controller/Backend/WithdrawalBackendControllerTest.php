<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\Backend;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\DataContainer;
use Contao\Message;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Webwerkwien\ContaoConshoBundle\Complaint\ComplaintDeliveryDates;
use Webwerkwien\ContaoConshoBundle\Controller\Backend\WithdrawalBackendController;
use Webwerkwien\ContaoConshoBundle\Document\DocumentArchiverInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuerInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPayloadBuilder;
use Webwerkwien\ContaoConshoBundle\Document\DocumentRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Notification\OrderEventMail;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\DeliveryStateCalculator;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReader;
use Webwerkwien\ContaoConshoBundle\Order\OrderStatusAdvancer;
use Webwerkwien\ContaoConshoBundle\Order\PaymentChangeRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Order\PaymentStateCalculator;
use Webwerkwien\ContaoConshoBundle\Pricing\MoneyFormatter;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalProcessing;
use Webwerkwien\ContaoConshoBundle\Withdrawal\ValueCompensation;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalAssignment;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalWindowReader;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalSignals;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethod;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodLookupInterface;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundPayout;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundResult;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Payment\FakeRefundingHandler;

/**
 * The page "Widerruf entscheiden" (decide withdrawal, D-3) — with the real
 * template (strict_variables) and the real service on SQLite.
 */
final class WithdrawalBackendControllerTest extends TestCase
{
    private bool $afterSales = true;

    private const RECEIVED = 1_790_000_000;

    private Connection $connection;

    /** @var list<array{string, string}> */
    private array $messages = [];

    /**
     * The messages as the redirect left them — read through a method, so
     * that static analysis does not pin them to the value set before the
     * request.
     *
     * @return list<array{string, string}>
     */
    private function messages(): array
    {
        return $this->messages;
    }

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        WithdrawalSchema::create($this->connection);
        DcaSchema::create($this->connection, 'tl_consho_shop');
        DcaSchema::create($this->connection, 'tl_consho_order');
        DcaSchema::create($this->connection, 'tl_consho_order_status');
        // From the DCA (WG-7), not a copy: a hand-written schema goes stale with the next column.
        DcaSchema::create($this->connection, 'tl_consho_payment');
        // From its DCA, with the production column names: a hand-written copy did not know stockBooked (Block G).
        DcaSchema::create($this->connection, 'tl_consho_order_item');
        DcaSchema::create($this->connection, 'tl_consho_delivery');
        DcaSchema::create($this->connection, 'tl_consho_delivery_item');
        DcaSchema::create($this->connection, 'tl_consho_document');
        // Read by the refund's payout on every proposal and refund.
        DcaSchema::create($this->connection, 'tl_consho_payment_attempt');
        DcaSchema::create($this->connection, 'tl_consho_provider_event');

        $this->connection->insert('tl_consho_shop', ['id' => 1]);
        // Currency and language as OrderFactory writes them; the DCA defaults
        // are empty (the hand-written table defaulted to EUR/de).
        $this->connection->insert('tl_consho_order', ['id' => 7, 'shop' => 1, 'orderNumber' => 'WEB-00077', 'grandTotal' => '22.8000', 'currency' => 'EUR', 'language' => 'de']);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => 7, 'productName' => 'Kräutersalz', 'quantity' => '2.0000', 'unitPrice' => '7.4167', 'taxRate' => '20.0000', 'taxAmount' => '2.9667', 'lineTotal' => '17.8000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 2, 'pid' => 7, 'productName' => 'Paket', 'quantity' => '1.0000', 'unitPrice' => '4.1667', 'taxRate' => '20.0000', 'taxAmount' => '0.8333', 'lineTotal' => '5.0000', 'lineType' => 'shipping']);
        $this->connection->insert('tl_consho_withdrawal', ['id' => 1, 'pid' => 7, 'number' => 'WEB-00077-W1', 'receivedAt' => self::RECEIVED, 'source' => 'orderPage', 'name' => 'Test <b>', 'email' => 'kundin@example.org', 'scope' => 'items', 'message' => 'passt nicht']);
        $this->connection->insert('tl_consho_withdrawal_item', ['pid' => 1, 'orderItem' => 1, 'quantity' => '1']);

        $GLOBALS['TL_LANG'] = [];
        require __DIR__.'/../../../contao/languages/de/tl_consho_withdrawal.php';
        $GLOBALS['TL_LANGUAGE'] = 'de';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANG'], $GLOBALS['TL_LANGUAGE']);
    }

    public function testDieSeiteZeigtErklaerungFristenUndDieVorbelegteMenge(): void
    {
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        // F12: header with the three symbols and the link to the order.
        self::assertStringContainsString('WEB-00077-W1', $html);
        self::assertStringContainsString('zur Bestellung <a href="/contao?do=consho_order&amp;act=edit&amp;id=7">WEB-00077</a>', $html);
        self::assertStringContainsString('consho-signal--undo', $html);
        // W2: the decision as tiles, like "Reklamation entscheiden"; rejecting stands apart.
        self::assertStringContainsString('<input type="radio" name="consho_choice" id="choice_accept" value="accept">', $html);
        self::assertStringContainsString('class="consho-remedy-choice__end consho-remedy-choice__reject"', $html);
        self::assertStringContainsString('name="saveNclose"', $html);
        // W1: the items with their delivery information — none shipped yet.
        self::assertStringContainsString('noch nicht versendet', $html);
        self::assertStringContainsString('href="/contao?do=consho_order&amp;table=tl_consho_delivery&amp;id=7"', $html);
        self::assertStringNotContainsString('tl_tip', $html, 'lange Hinweise werden nicht abgeschnitten');
        self::assertStringContainsString('Test &lt;b&gt;', $html, 'Kundeneingabe maskiert');
        self::assertStringContainsString('name="accepted[1]"', $html);
        self::assertMatchesRegularExpression('#name="accepted\[1\]"[^>]*value="1"#', $html);
        self::assertStringNotContainsString('accepted[2]', $html, 'keine Versandzeile');
        self::assertStringContainsString('Erstattung fällig bis', $html);
        self::assertStringContainsString('05.10.2026', $html, 'Eingang 21.09. + 14 Tage');
        self::assertStringNotContainsString('Erstattung buchen', $html, 'erst nach dem Annehmen');
    }

    public function testAnnehmenUndDanachDieErstattung(): void
    {
        $this->shipped();

        $location = $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'accept', 'accepted' => [1 => '1']]))($this->dc()));

        // Back to the same page (POST, redirect, GET).
        self::assertSame('http://localhost/contao?id=1&key=processWithdrawal', $location);
        self::assertSame([['addConfirmation', 'Widerruf WEB-00077-W1 angenommen.']], $this->messages);

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        self::assertStringContainsString('Erstattung buchen', $html);
        self::assertStringContainsString('noch nicht als zurückerhalten erfasst', $html);
        self::assertStringContainsString('name="returned[', $html);
        self::assertStringNotContainsString('name="accepted[', $html);
        // W3: the decision reported, nothing to choose any more.
        self::assertStringContainsString('<td class="tl_label">Entschieden</td><td>angenommen, ', $html);
        self::assertStringNotContainsString('consho_choice', $html);
        // W4: return and refund are separate forms.
        self::assertSame(2, substr_count($html, 'name="consho_action"'));
        self::assertSame(1, substr_count($html, 'data-turbo="false"'), 'only the refund answers without a redirect');
    }

    public function testOhneVersandKeineRuecksendung(): void
    {
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'accept', 'accepted' => [1 => '1']]))($this->dc()));
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        self::assertStringContainsString('Erstattung buchen', $html);
        self::assertStringNotContainsString('name="returned[', $html, 'nothing shipped, nothing comes back');
        self::assertStringNotContainsString('noch nicht als zurückerhalten erfasst', $html);
    }

    public function testDieKachelEntscheidetMitDenSpeicherknoepfen(): void
    {
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['save' => '', 'accepted' => [1 => '1']]))($this->dc()));

        self::assertSame([['addError', 'Bitte wählen Sie zuerst Annehmen oder Ablehnen.']], $this->messages);
        self::assertSame('received', $this->connection->fetchOne('SELECT state FROM tl_consho_withdrawal WHERE id = 1'));

        // "Speichern und schließen" goes back where the page was opened from.
        $this->messages = [];
        $location = $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['saveNclose' => '', 'consho_choice' => 'accept', 'accepted' => [1 => '1']]))($this->dc()));

        self::assertSame('/contao?do=consho_order', $location);
        self::assertSame([['addConfirmation', 'Widerruf WEB-00077-W1 angenommen.']], $this->messages);
        self::assertSame('accepted', $this->connection->fetchOne('SELECT state FROM tl_consho_withdrawal WHERE id = 1'));
    }

    public function testDieTabelleNenntDenVersandVorDemEingang(): void
    {
        $this->shipped();

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        self::assertStringContainsString('versendet 19.09.2026, 2 Tage vor Eingang', $html);
        self::assertStringNotContainsString('noch nicht versendet', $html);
    }

    public function testEineLeistungWirdFreigeschaltetNichtVersendet(): void
    {
        $this->connection->update('tl_consho_order_item', ['kind' => 'service'], ['id' => 1]);

        self::assertStringContainsString('noch nicht freigeschaltet', $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc()));

        $this->shipped();
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        self::assertStringContainsString('freigeschaltet 19.09.2026, 2 Tage vor Eingang', $html);
        self::assertStringNotContainsString('versendet', $html);
    }

    /**
     * Abo-8, P80: the mask names the order's subscription, shows the suggested
     * calculation of the compensation and takes the amount along with the
     * refund. The salt here is a service subscription, € 17.80 for 30 days,
     * 7 started days used: € 4.15.
     */
    public function testDieMaskeZeigtAboUndWertersatz(): void
    {
        $day = 86_400;
        $this->connection->update('tl_consho_order', ['digitalConsentAt' => self::RECEIVED - 10 * $day], ['id' => 7]);
        $this->connection->update('tl_consho_order_item', ['kind' => 'service', 'subscriptionRule' => 3], ['id' => 1]);
        $this->connection->update('tl_consho_withdrawal_item', ['quantity' => '2'], ['pid' => 1]);
        $this->connection->insert('tl_consho_subscription', ['subscriptionNumber' => 'WEB-00077-1', 'firstOrder' => 7, 'orderItem' => 1, 'state' => 'active', 'startedAt' => self::RECEIVED - 7 * $day, 'periodFrom' => self::RECEIVED - 7 * $day, 'periodUntil' => self::RECEIVED + 23 * $day]);
        $this->connection->insert('tl_consho_entitlement', ['pid' => 7, 'orderItem' => 1, 'validFrom' => self::RECEIVED - 6 * $day - 3600]);
        $this->connection->insert('tl_consho_delivery', ['id' => 5, 'pid' => 7, 'shippedAt' => self::RECEIVED - 6 * $day - 3600, 'reportedAt' => self::RECEIVED - 6 * $day - 3600]);
        $this->connection->insert('tl_consho_delivery_item', ['pid' => 5, 'orderItem' => 1, 'quantity' => '2']);

        self::assertStringContainsString('WEB-00077-1', $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc()));

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'accept', 'accepted' => [1 => '2']]))($this->dc()));
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        self::assertMatchesRegularExpression('#name="compensation"[^>]*value="4.15"#', $html);
        self::assertStringContainsString('Kräutersalz: 17,80 € × 7 / 30 Tage = 4,15 €', str_replace("\u{a0}", ' ', $html));
        // DL4 (Abo-8): a service does not come back.
        self::assertStringNotContainsString('noch nicht als zurückerhalten erfasst', $html);

        $this->messages = [];
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'refund', 'shipping' => '0', 'compensation' => '18']))($this->dc()));
        // Formatted in the backend's language, not the plain decimal "17.80".
        self::assertSame([['addError', "Der Wertersatz muss zwischen 0 und 17,80\u{a0}€ liegen."]], $this->messages);

        // Not a number: the message still names the most, rather than
        // sprintf() failing on its missing argument.
        $this->messages = [];
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'refund', 'shipping' => 'abc']))($this->dc()));
        $messages = $this->messages();
        self::assertSame(['addError'], array_column($messages, 0));
        self::assertMatchesRegularExpression('/^Der Versandanteil muss zwischen 0 und \d+,\d{2}\x{a0}€ liegen\.$/u', implode("\n", array_column($messages, 1)));
    }

    /**
     * WA, A4: a withdrawal without an order shows the explanation and only one
     * action — "Bestellung zuordnen" (assign order), prefilled with the typed
     * number. Afterwards it is the ordinary withdrawal of the order.
     */
    public function testNichtZugeordnetZuordnenUndDanachBearbeiten(): void
    {
        $this->unassignedWithdrawal('WEB-0077');

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        self::assertStringContainsString('W-00001', $html);
        self::assertStringContainsString('nicht zugeordnet', $html);
        self::assertMatchesRegularExpression('#name="orderNumber"[^>]*value="WEB-0077"#', $html);
        self::assertStringNotContainsString('name="accepted[', $html, 'Annehmen erst nach dem Zuordnen');

        // Mistyped — does not exist.
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'assign', 'orderNumber' => 'WEB-0077']))($this->dc()));
        self::assertSame([['addError', 'Zu dieser Bestellnummer gibt es in diesem Shop keine Bestellung, die Sie bearbeiten dürfen.']], $this->messages);

        $this->messages = [];
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'assign', 'orderNumber' => ' WEB-00077 ']))($this->dc()));
        self::assertSame([['addConfirmation', 'Widerruf W-00001 ist der Bestellung WEB-00077 zugeordnet und kann jetzt bearbeitet werden.']], $this->messages);

        $row = $this->connection->fetchAssociative('SELECT pid, number, orderReference, email FROM tl_consho_withdrawal WHERE id = 1');
        self::assertSame(['pid' => 7, 'number' => 'W-00001', 'orderReference' => 'WEB-0077', 'email' => 'fremd@example.net'], \is_array($row) ? ['pid' => (int) $row['pid']] + $row : null, 'nur die Bestellung ändert sich');

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());
        self::assertStringContainsString('name="accepted[', $html);
    }

    /**
     * A4: assigning is a change to the order — not without that right.
     * WA: with the same message as "does not exist", otherwise one would learn
     * that the number exists in the shop.
     */
    public function testZuordnenNurMitDemRechtAnDerBestellung(): void
    {
        $this->unassignedWithdrawal('WEB-00077');

        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturnCallback(self::withAfterSales(static fn (string $attribute): bool => ContaoCorePermissions::USER_CAN_ACCESS_MODULE === $attribute, $this->afterSales));

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'assign', 'orderNumber' => 'WEB-00077']), security: $security)($this->dc()));

        self::assertSame([['addError', 'Zu dieser Bestellnummer gibt es in diesem Shop keine Bestellung, die Sie bearbeiten dürfen.']], $this->messages);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT pid FROM tl_consho_withdrawal WHERE id = 1'));
    }

    /**
     * WA: "Ohne Bestellung abweisen" (dismiss without order) — with a reason,
     * without a mail; afterwards the page shows the decision instead of the
     * actions.
     */
    public function testOhneBestellungAbweisenUndDanachNurDieEntscheidung(): void
    {
        $this->unassignedWithdrawal('Quatsch');

        self::assertStringContainsString('value="dismiss"', $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc()));

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'dismiss', 'reason' => '']))($this->dc()));
        self::assertSame([['addError', 'Bitte geben Sie eine Begründung an — sie bleibt intern.']], $this->messages);

        $this->messages = [];
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'dismiss', 'reason' => 'Test <b>Eintrag</b>']))($this->dc()));
        self::assertSame([['addConfirmation', 'Widerruf W-00001 ohne Bestellung abgewiesen. Der Kunde wurde nicht benachrichtigt.']], $this->messages);

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());
        self::assertStringContainsString('Ohne Bestellung abgewiesen', $html);
        self::assertStringContainsString('Test &lt;b&gt;Eintrag&lt;/b&gt;', $html);
        self::assertStringNotContainsString('value="assign"', $html);
        self::assertStringNotContainsString('value="dismiss"', $html);
        self::assertStringNotContainsString('Ordnen Sie ihn der Bestellung zu', $html, 'kein Auftrag mehr, der nicht mehr geht');
    }

    /** Block Rechte, RM1: assigning or dismissing one without an order is after-sales work too. */
    public function testOhneAfterSalesRechtKeinZugangZumNichtZugeordneten(): void
    {
        $this->unassignedWithdrawal('X');
        $this->afterSales = false;

        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());
    }

    /** A4: whoever may not open the withdrawals does not see one without an order either. */
    public function testOhneModulrechtKeinZugangZumNichtZugeordneten(): void
    {
        $this->unassignedWithdrawal('X');

        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(Request::create('/contao?key=processWithdrawal&id=1'), false)($this->dc());
    }

    /** WA, B3: the late receipt as a notice on the page. */
    public function testNachFensterendeEingegangenAlsHinweis(): void
    {
        self::assertStringNotContainsString('Nach dem Ende des Widerrufsfensters', $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc()));

        $this->connection->update('tl_consho_withdrawal', ['afterWindow' => 1], ['id' => 1]);

        self::assertStringContainsString('Nach dem Ende des Widerrufsfensters eingegangen.', $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc()));
    }

    public function testAblehnenOhneBegruendungMeldetDenFehler(): void
    {
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'reject', 'reason' => '']))($this->dc()));

        self::assertSame([['addError', 'Bitte geben Sie eine Begründung an — sie geht an den Kunden.']], $this->messages);
    }

    /**
     * D-3: while undecided, the return symbol does not say "nicht erforderlich"
     * (not required); once rejected, no refund falls due any more.
     */
    public function testAbgelehntOhneFaelligkeitUnentschiedenOhneNichtErforderlich(): void
    {
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());
        self::assertStringContainsString('Rücksendung: erst nach der Entscheidung', $html);
        self::assertStringNotContainsString('Rücksendung: nicht erforderlich', $html);

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'reject', 'reason' => 'zu spät']))($this->dc()));
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());

        self::assertStringContainsString('zu spät', $html);
        self::assertStringNotContainsString('Erstattung fällig bis', $html);
        // The due date, not the decision's stamp: the rejection is stamped
        // with the server clock ("abgelehnt — 05.10.2026, 04:44"), and on a run
        // on 05.10.2026 itself a plain search for the date fails.
        self::assertDoesNotMatchRegularExpression('#05\.10\.2026(?!, \d\d:\d\d)#', $html);
    }

    /**
     * Block G (G9): an unticked checkbox is not sent. A decision is therefore
     * made only for the lines for which the form showed one.
     */
    public function testInsLagerNurFuerGezeigteZeilen(): void
    {
        self::assertSame([3 => true, 4 => false], WithdrawalBackendController::restock([3 => '1', 4 => '1'], [3 => '1', 9 => '1']));
        self::assertSame([], WithdrawalBackendController::restock([], [3 => '1']));
    }

    public function testEineVerschachtelteMengeWirdIgnoriert(): void
    {
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'accept', 'accepted' => [1 => ['x' => '1']]]))($this->dc()));

        self::assertSame('addError', $this->messages[0][0]);
        self::assertSame('received', $this->connection->fetchOne('SELECT state FROM tl_consho_withdrawal'));
    }

    public function testOhneRechtAnDerBestellungKeinZugang(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(Request::create('/contao?key=processWithdrawal&id=1'), false)($this->dc());
    }

    /**
     * R5: "Erstattung buchen" through the provider books nothing yet and
     * shows the amount, with the same inputs ready to send again.
     */
    public function testUeberDenZahlungsanbieterErstBestaetigen(): void
    {
        $card = new FakeRefundingHandler();
        $card->refund = RefundResult::done('re_1');
        $payouts = $this->payouts($card);

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'accept', 'accepted' => [1 => '1']]), payouts: $payouts)($this->dc()));

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'refund', 'shipping' => '0', 'throughProvider' => '1']), payouts: $payouts)($this->dc());

        self::assertMatchesRegularExpression('#8,90\s€ werden über „Visa&quot; an den Kunden zurückgezahlt\.#u', $html);
        self::assertStringContainsString('Jetzt zurückzahlen', $html);
        self::assertMatchesRegularExpression('#name="consho_confirmed" value="8\.90"#', $html);
        self::assertMatchesRegularExpression('#name="shipping" value="0"#', $html);
        self::assertStringNotContainsString('name="compensation"', $html, 'nur was das Formular geschickt hat');
        self::assertStringNotContainsString('Erstattung buchen', $html, 'die Bestätigung ersetzt das Formular');
        self::assertCount(1, $this->messages, 'nur die Meldung vom Annehmen');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment WHERE amount < 0'));
        self::assertSame([], $card->refunds);
    }

    /**
     * R5: "Jetzt zurückzahlen" sends the inputs again with the confirmed
     * amount; only then the refund is booked and paid out.
     */
    public function testBestaetigteErstattungWirdGebucht(): void
    {
        $this->shipped();
        $card = new FakeRefundingHandler();
        $card->refund = RefundResult::done('re_1');
        $payouts = $this->payouts($card);

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'accept', 'accepted' => [1 => '1']]), payouts: $payouts)($this->dc()));
        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'refund', 'shipping' => '0', 'throughProvider' => '1', 'consho_confirmed' => '8.90']), payouts: $payouts)($this->dc()));

        self::assertSame('addConfirmation', $this->messages[1][0] ?? null);
        self::assertCount(1, $card->refunds);
        self::assertSame('8.9000', $card->refunds[0]->amount);

        // W5: refunded, the return can still be recorded; the refund is done.
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'), payouts: $payouts)($this->dc());

        self::assertStringContainsString('name="returned[', $html);
        self::assertStringNotContainsString('Erstattung buchen', $html);
        self::assertStringContainsString('Erledigt — die Erstattung ist gebucht', $html);
    }

    /**
     * Geldflüsse T5: an open refund made at the provider is offered to tick,
     * the provider is then not preselected, and the ticked one goes through
     * the confirmation and is booked first.
     */
    public function testEineFremdeErstattungWirdAngebotenUndMitGebucht(): void
    {
        $card = new FakeRefundingHandler();
        $card->refund = RefundResult::done('re_1');
        $payouts = $this->payouts($card);
        $paymentId = (int) $this->connection->fetchOne("SELECT id FROM tl_consho_payment WHERE reference = 'tr_1'");
        $this->connection->insert('tl_consho_provider_event', ['id' => 9, 'pid' => 7, 'payment' => $paymentId, 'kind' => 'refund', 'reference' => 're_x', 'amount' => '2.0000', 'currency' => 'EUR', 'state' => 'open']);

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'accept', 'accepted' => [1 => '1']]), payouts: $payouts)($this->dc()));

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1'), payouts: $payouts)($this->dc());
        self::assertMatchesRegularExpression('#name="foreign\[\]" id="ctrl_foreign_9" class="tl_checkbox" value="9">\s*<label for="ctrl_foreign_9">2,00\s€ \(re_x\)</label>#u', $html);
        self::assertStringContainsString('name="throughProvider" id="ctrl_throughProvider" class="tl_checkbox" value="1">', $html, 'nicht vorgewählt');

        // Geldflüsse H1: coming from "Nachträge", that refund is ticked.
        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1&consho_foreign=9'), payouts: $payouts)($this->dc());
        self::assertStringContainsString('id="ctrl_foreign_9" class="tl_checkbox" value="9" checked>', $html);

        $html = $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'refund', 'shipping' => '0', 'throughProvider' => '1', 'foreign' => ['9']]), payouts: $payouts)($this->dc());
        self::assertMatchesRegularExpression('#2,00\s€ sind beim Zahlungsanbieter schon zurückgezahlt#u', $html);
        self::assertMatchesRegularExpression('#6,90\s€ werden über „Visa&quot;#u', $html);
        self::assertStringContainsString('<input type="hidden" name="foreign[]" value="9">', $html);

        $this->redirectOf(fn () => $this->controller(Request::create('/contao?key=processWithdrawal&id=1', 'POST', ['consho_action' => 'refund', 'shipping' => '0', 'throughProvider' => '1', 'foreign' => ['9'], 'consho_confirmed' => '6.90']), payouts: $payouts)($this->dc()));

        self::assertSame('assigned', $this->connection->fetchOne('SELECT state FROM tl_consho_provider_event WHERE id = 9'));
        self::assertCount(1, $card->refunds);
        self::assertSame('6.9000', $card->refunds[0]->amount);
    }

    /**
     * Block Zahlung Mollie: the order paid 22.80 through a provider that can
     * pay back (method 1, payment reference tr_1).
     */
    private function payouts(FakeRefundingHandler $card): RefundPayout
    {
        $this->connection->insert('tl_consho_payment_attempt', ['id' => 30, 'pid' => 7, 'tokenHash' => 'h30', 'method' => 1, 'methodType' => 'card']);
        $this->connection->insert('tl_consho_payment', ['pid' => 7, 'amount' => '22.8000', 'attempt' => 30, 'reference' => 'tr_1', 'receivedAt' => self::RECEIVED - 86400]);
        $card->connection = $this->connection;

        $orders = $this->createStub(PaymentChangeRepositoryInterface::class);
        $orders->method('lockOrder')->willReturn(['id' => '7']);

        $methods = new class implements PaymentMethodLookupInterface {
            public function byId(int $methodId): PaymentMethod|null
            {
                return 1 === $methodId ? new PaymentMethod(1, 'card', 'Visa', []) : null;
            }
        };

        return new RefundPayout($this->connection, TrackedWritesFactory::create($this->connection), $orders, $methods, new PaymentHandlers(new ServiceLocator(['card' => static fn (): PaymentHandlerInterface => $card])));
    }

    private function redirectOf(\Closure $action): string
    {
        try {
            $action();
        } catch (RedirectResponseException $e) {
            return (string) $e->getResponse()->headers->get('Location');
        }

        self::fail('Es wurde nicht zurückgeleitet.');
    }

    /** The salt as reported shipped two days before the declaration. */
    private function shipped(): void
    {
        $this->connection->insert('tl_consho_delivery', ['id' => 5, 'pid' => 7, 'shippedAt' => self::RECEIVED - 2 * 86_400, 'reportedAt' => self::RECEIVED - 2 * 86_400]);
        $this->connection->insert('tl_consho_delivery_item', ['pid' => 5, 'orderItem' => 1, 'quantity' => '2']);
    }

    /**
     * Withdrawal 1 as the form stores it when nothing matched (WA, A1): no
     * order, the shop it came in through, the number as typed.
     */
    private function unassignedWithdrawal(string $typed): void
    {
        $this->connection->delete('tl_consho_withdrawal_item', ['pid' => 1]);
        $this->connection->update('tl_consho_withdrawal', ['pid' => 0, 'shop' => 1, 'number' => 'W-00001', 'source' => 'form', 'scope' => 'all', 'orderReference' => $typed, 'email' => 'fremd@example.net'], ['id' => 1]);
    }

    private function controller(Request $request, bool $granted = true, Security|null $security = null, RefundPayout|null $payouts = null): WithdrawalBackendController
    {
        $requests = new RequestStack();
        $requests->push($request);

        if (null === $security) {
            $security = $this->createMock(Security::class);
            $security->method('isGranted')->willReturnCallback(self::withAfterSales(static fn (): bool => $granted, $this->afterSales));
        }

        $messages = &$this->messages;
        $message = $this->createMock(Adapter::class);
        $message->method('__call')->willReturnCallback(static function (string $name, array $args) use (&$messages): string {
            if ('generate' !== $name) {
                $messages[] = [$name, (string) $args[0]];
            }

            return '';
        });

        $system = $this->createMock(Adapter::class);
        $system->method('__call')->willReturn('/contao?do=consho_order');

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnCallback(
            static fn (string $class): Adapter => Message::class === $class ? $message : $system,
        );

        $balances = new OrderBalanceReader($this->connection, new PaymentStateCalculator(), new DeliveryStateCalculator());

        $orders = $this->createStub(PaymentChangeRepositoryInterface::class);
        $row = function (int $id): array|null {
            $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$id]);

            return false === $row ? null : array_map(static fn ($v): string => (string) $v, $row);
        };
        $orders->method('lockOrder')->willReturnCallback($row);
        $orders->method('order')->willReturnCallback($row);

        $processing = new WithdrawalProcessing(
            $this->connection,
            TrackedWritesFactory::create($this->connection),
            $orders,
            $this->createStub(DocumentRepositoryInterface::class),
            $this->createStub(DocumentIssuerInterface::class),
            $this->createStub(DocumentArchiverInterface::class),
            new DocumentPayloadBuilder(),
            $balances,
            $this->createStub(OrderStatusAdvancer::class),
            $this->createStub(OrderPageLink::class),
            $this->createStub(OrderEventMail::class),
            new MoneyFormatter(),
            $payouts ?? new RefundPayout($this->connection, TrackedWritesFactory::create($this->connection), $orders, new class implements PaymentMethodLookupInterface {
                public function byId(int $methodId): PaymentMethod|null
                {
                    return null;
                }
            }, new PaymentHandlers(new ServiceLocator([]))),
        );

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../../contao/templates', 'Contao');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addGlobal('contao', ['request_token' => 'tok']);
        // Contao's save buttons; without a catalogue the key stands for the text.
        $twig->addExtension(new TranslationExtension());

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name, array $p): string => '/contao?'.http_build_query($p));

        return new WithdrawalBackendController(
            $this->connection,
            $security,
            $framework,
            $requests,
            $processing,
            new WithdrawalWindowReader($this->connection, $balances),
            new MoneyFormatter(),
            $twig,
            new WithdrawalSignals($this->connection),
            $router,
            new ValueCompensation($this->connection),
            new WithdrawalAssignment($this->connection, TrackedWritesFactory::create($this->connection), new WithdrawalWindowReader($this->connection, $balances)),
            new ComplaintDeliveryDates($this->connection),
        );
    }

    private function dc(): DataContainer
    {
        $dc = $this->createMock(DataContainer::class);
        $dc->method('__get')->willReturnCallback(static fn (string $key): mixed => 'id' === $key ? 1 : null);

        return $dc;
    }

    /**
     * Block Rechte, RM1: deciding, assigning and refunding a withdrawal need
     * the permission "After-sales" besides the right to edit the order.
     */
    public function testOhneAfterSalesRechtNichts(): void
    {
        $this->afterSales = false;
        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(Request::create('/contao?key=processWithdrawal&id=1'))($this->dc());
    }

    /**
     * The permission "After-sales" (block Rechte) as $this->afterSales says;
     * every other attribute as the test's own callback decides.
     */
    private static function withAfterSales(\Closure $granted, bool $afterSales): \Closure
    {
        return static fn (mixed $attribute, mixed $subject = null): bool => AfterSalesPermission::ATTRIBUTE === $attribute ? $afterSales : $granted($attribute, $subject);
    }
}
