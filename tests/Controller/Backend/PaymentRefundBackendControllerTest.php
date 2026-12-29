<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\Backend;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\CreateAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DataContainer;
use Contao\Message;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Webwerkwien\ContaoConshoBundle\Controller\Backend\PaymentRefundBackendController;
use Webwerkwien\ContaoConshoBundle\Document\DocumentArchiverInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuerInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPayloadBuilder;
use Webwerkwien\ContaoConshoBundle\Document\DocumentRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentType;
use Webwerkwien\ContaoConshoBundle\Order\PaymentChangeRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Order\Refund\CreditLines;
use Webwerkwien\ContaoConshoBundle\Order\Refund\PriceReduction;
use Webwerkwien\ContaoConshoBundle\Order\PaymentRecorded;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethod;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodLookupInterface;
use Webwerkwien\ContaoConshoBundle\Payment\ProviderEvent;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundPayout;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundResult;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Payment\FakeRefundingHandler;

/**
 * Block Zahlung Mollie, 4.4: "Erstatten", "Erneut auszahlen", "Von Hand
 * erledigt" — real template, real RefundPayout.
 */
final class PaymentRefundBackendControllerTest extends TestCase
{
    private Connection $connection;

    private FakeRefundingHandler $card;

    /** @var list<array{string, string}> */
    private array $messages = [];

    /** @var list<int> */
    private array $recorded = [];

    /** @var list<mixed> what the permission checks were asked about */
    private array $subjects = [];

    private bool $afterSales = true;

    /** @var (\Closure(): void)|null what another operator does while the order is locked */
    private \Closure|null $onLock = null;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        foreach (['tl_consho_order', 'tl_consho_payment', 'tl_consho_payment_attempt', 'tl_consho_provider_event'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->card = new FakeRefundingHandler();

        $this->connection->insert('tl_consho_order', ['id' => 1, 'orderNumber' => 'WEB-1', 'currency' => 'EUR', 'language' => 'de']);
        $this->connection->insert('tl_consho_payment_attempt', ['id' => 10, 'pid' => 1, 'tokenHash' => 'h10', 'method' => 1, 'methodType' => 'card']);
        $this->connection->insert('tl_consho_payment', ['id' => 5, 'pid' => 1, 'amount' => '30.0000', 'receivedAt' => 100, 'attempt' => 10, 'reference' => 'tr_1', 'method' => 'Karte']);
        // Typed by hand: no provider.
        $this->connection->insert('tl_consho_payment', ['id' => 6, 'pid' => 1, 'amount' => '15.0000', 'receivedAt' => 200, 'reference' => 'Bar', 'method' => 'Bar']);

        require __DIR__.'/../../../contao/languages/de/tl_consho_payment.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANG']);
    }

    public function testDasFormularIstMitDemNochOffenenBetragVorbelegt(): void
    {
        $this->connection->insert('tl_consho_payment', ['pid' => 1, 'amount' => '-10.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'done']);

        $html = $this->controller($this->get('refundPayment'))->refund($this->dc(5));

        self::assertStringContainsString('name="consho_amount" id="ctrl_consho_amount" class="tl_text" inputmode="decimal" value="20,00"', $html, 'with the separator of the back end language');
        self::assertStringContainsString('value="Erstattung WEB-1"', $html);
        self::assertStringContainsString('WEB-1 — Visa, 30,00', $html);
        self::assertStringContainsString('name="REQUEST_TOKEN" value="tok"', $html);
    }

    public function testErstErstNachDerBestaetigungWirdZurueckgezahlt(): void
    {
        $this->card->refund = RefundResult::done('re_1');

        $html = $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '12,50', 'consho_reference' => 'Kulanz', 'consho_payout' => '1']))->refund($this->dc(5));

        self::assertStringContainsString('12,50', $html);
        self::assertStringContainsString('über „Visa&quot; an den Kunden', $html);
        self::assertStringContainsString('name="consho_confirmed" value="1"', $html);
        self::assertStringContainsString('name="consho_way_provider" value="12.5000"', $html);
        self::assertStringContainsString('es entsteht kein Beleg', $html, 'eine Überzahlung braucht keinen');
        self::assertSame([], $this->card->refunds, 'noch nichts ausgelöst');

        $this->redirected(fn () => $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '12.5000', 'consho_reference' => 'Kulanz', 'consho_payout' => '1'] + self::split('0', '12.5', '0') + ['consho_confirmed' => '1']))->refund($this->dc(5)));

        self::assertCount(1, $this->card->refunds);
        self::assertSame('12.5000', $this->card->refunds[0]->amount);
        self::assertSame('tr_1', $this->card->refunds[0]->paymentReference);
        self::assertSame(['addConfirmation', 'Der Zahlungsanbieter hat die Erstattung ausgeführt.'], $this->messages[0]);
        self::assertSame([1], $this->recorded, 'Folgen wie bei einer Zahlung von Hand');
        self::assertSame(['Kulanz', 'done'], array_values($this->connection->fetchAssociative('SELECT reference, payoutState FROM tl_consho_payment WHERE refundOf = 5') ?: []));
    }

    public function testZuVielOderNichtsWirdAbgelehnt(): void
    {
        foreach (['30,01', '0', '-5', 'abc', '1,005'] as $typed) {
            $html = $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => $typed, 'consho_reference' => '']))->refund($this->dc(5));
            self::assertStringNotContainsString('consho_confirmed', $html, $typed);
        }

        self::assertSame(['addError', "Bitte einen Betrag über 0 und höchstens 30,00\u{a0}€ eingeben."], $this->messages[0]);
        self::assertSame([], $this->card->refunds);
    }

    /**
     * Geldflüsse T4: a payment no provider can pay back is refunded by hand,
     * through the same form — a row tied to it, `manual`.
     */
    public function testEineZahlungOhneAnbieterWirdVonHandErstattet(): void
    {
        $html = $this->controller($this->get('refundPayment'))->refund($this->dc(6));
        self::assertStringContainsString('zurückzahlen müssen Sie von Hand', $html);
        self::assertStringNotContainsString('consho_payout', $html);

        $html = $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '5', 'consho_reference' => 'Kulanz', 'consho_payout' => '1']))->refund($this->dc(6));
        self::assertStringContainsString("5,00\u{a0}€ zahlen Sie von Hand zurück.", $html);

        $this->redirected(fn () => $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '5', 'consho_reference' => 'Kulanz'] + self::split('0', '0', '5') + ['consho_confirmed' => '1']))->refund($this->dc(6)));

        self::assertSame(['manual', 6], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, array_values($this->connection->fetchAssociative('SELECT payoutState, refundOf FROM tl_consho_payment WHERE amount < 0') ?: [])));
        self::assertSame([], $this->card->refunds);
        self::assertSame([1], $this->recorded);
    }

    public function testNichtsUebrigHatKeinFormular(): void
    {
        $this->connection->insert('tl_consho_payment', ['pid' => 1, 'amount' => '-15.0000', 'method' => 'refund', 'refundOf' => 6, 'payoutState' => 'manual']);

        $html = $this->controller($this->get('refundPayment'))->refund($this->dc(6));

        self::assertStringNotContainsString('<form', $html);
        self::assertStringContainsString('nichts mehr zurückzuzahlen', $html);
    }

    /**
     * A refund made at the provider, ticked, is booked first; the provider
     * pays only the rest — and is not preselected while one is open.
     */
    public function testEineFremdeErstattungWirdAngekreuztUndNichtNochmalAusgezahlt(): void
    {
        $this->connection->insert('tl_consho_provider_event', ['id' => 40, 'pid' => 1, 'payment' => 5, 'kind' => 'refund', 'reference' => 're_x', 'amount' => '20.0000', 'currency' => 'EUR', 'state' => 'open']);
        $this->card->refund = RefundResult::done('re_1');

        $html = $this->controller($this->get('refundPayment'))->refund($this->dc(5));
        self::assertStringContainsString('value="10,00"', $html, 'what is not out yet');
        self::assertStringContainsString('name="consho_foreign[]" id="ctrl_consho_foreign_40" class="tl_checkbox" value="40">', $html);
        self::assertStringContainsString('name="consho_payout" id="ctrl_consho_payout" class="tl_checkbox" value="1">', $html, 'not preselected');

        $html = $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '30', 'consho_reference' => 'Widerruf', 'consho_payout' => '1', 'consho_foreign' => ['40']]))->refund($this->dc(5));
        self::assertStringContainsString("20,00\u{a0}€ sind beim Zahlungsanbieter schon zurückgezahlt (re_x)", $html);
        self::assertStringContainsString("10,00\u{a0}€ werden über „Visa&quot;", $html);

        $this->redirected(fn () => $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '30', 'consho_reference' => 'Widerruf', 'consho_payout' => '1', 'consho_foreign' => ['40']] + self::split('20', '10', '0') + ['consho_confirmed' => '1']))->refund($this->dc(5)));

        self::assertSame('assigned', $this->connection->fetchOne('SELECT state FROM tl_consho_provider_event WHERE id = 40'));
        self::assertCount(1, $this->card->refunds);
        self::assertSame('10.0000', $this->card->refunds[0]->amount);
    }

    /**
     * The split changed between confirmation and booking: nothing is booked
     * rather than a split the operator never saw.
     */
    public function testEinAndererSplitAlsBestaetigtBuchtNichts(): void
    {
        $this->redirected(fn () => $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '10', 'consho_reference' => 'x', 'consho_payout' => '1'] + self::split('0', '0', '10') + ['consho_confirmed' => '1']))->refund($this->dc(5)));

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment WHERE amount < 0'));
        self::assertSame('addError', $this->messages[0][0]);
    }

    /**
     * @return array<string, string>
     */
    private static function split(string $foreign, string $provider, string $hand): array
    {
        return ['consho_way_foreign' => $foreign, 'consho_way_provider' => $provider, 'consho_way_hand' => $hand];
    }

    /**
     * The occasion decides the document; none is preselected, and the whole
     * order going back is no refund here.
     */
    public function testOhneAnlassOderGanzeBestellungWirdNichtsGebucht(): void
    {
        $html = $this->controller($this->get('refundPayment'))->refund($this->dc(6));
        self::assertStringContainsString('name="consho_occasion"', $html);
        self::assertStringNotContainsString('checked> <label for="ctrl_consho_occasion', $html, 'nichts vorgewählt');

        $html = $this->controller($this->post('refundPayment', ['consho_amount' => '5', 'consho_reference' => 'x']))->refund($this->dc(6));
        self::assertStringNotContainsString('consho_confirmed', $html);
        self::assertSame(['addError', 'Bitte den Anlass wählen.'], $this->messages[0]);

        $html = $this->controller($this->post('refundPayment', ['consho_occasion' => 'whole', 'consho_amount' => '5', 'consho_reference' => 'x']))->refund($this->dc(6));
        self::assertStringNotContainsString('consho_confirmed', $html);
        self::assertStringStartsWith('Geht die ganze Bestellung zurück', $this->messages[1][1]);
        self::assertFalse($this->connection->fetchOne('SELECT id FROM tl_consho_payment WHERE refundOf = 6'));
    }

    public function testOhneRechnungKeinPreisnachlass(): void
    {
        $this->reductionTables();

        $html = $this->controller($this->get('refundPayment'), reduction: $this->reduction(false))->refund($this->dc(6));
        self::assertStringContainsString('value="reduction" disabled', $html);

        $this->controller($this->post('refundPayment', ['consho_occasion' => 'reduction', 'consho_amount' => '5', 'consho_reference' => 'x']), reduction: $this->reduction(false))->refund($this->dc(6));
        self::assertSame(['addError', 'Zu dieser Bestellung gibt es noch keine Rechnung; ein Preisnachlass kann nichts korrigieren.'], $this->messages[0]);
    }

    /**
     * A price reduction: the confirmation names the invoice correction, the
     * refund and the correction are booked together, the document archived.
     */
    public function testPreisnachlassStelltDieRechnungskorrekturAus(): void
    {
        $this->reductionTables();
        $archived = [];
        $archiver = $this->createStub(DocumentArchiverInterface::class);
        $archiver->method('archive')->willReturnCallback(static function (int $id) use (&$archived): void {
            $archived[] = $id;
        });

        $html = $this->controller($this->post('refundPayment', ['consho_occasion' => 'reduction', 'consho_amount' => '10', 'consho_reference' => 'Kulanz']), reduction: $this->reduction(true))->refund($this->dc(6));
        self::assertStringContainsString("Rechnungskorrektur über 10,00\u{a0}€", $html);
        self::assertStringNotContainsString('kein Beleg', $html, 'kein Widerspruch zur Rechnungskorrektur');
        self::assertStringNotContainsString('keine Mail', $html);
        self::assertStringContainsString('name="consho_occasion" value="reduction"', $html);

        $this->redirected(fn () => $this->controller($this->post('refundPayment', ['consho_occasion' => 'reduction', 'consho_amount' => '10.0000', 'consho_reference' => 'Kulanz'] + self::split('0', '0', '10') + ['consho_confirmed' => '1']), reduction: $this->reduction(true), archiver: $archiver)->refund($this->dc(6)));

        $row = (int) $this->connection->fetchOne('SELECT id FROM tl_consho_payment WHERE refundOf = 6');
        self::assertGreaterThan(0, $row);
        self::assertSame([[10, '10.00', $row, 77]], array_map(static fn (array $r): array => [(int) $r['orderItem'], number_format((float) $r['amount'], 2, '.', ''), (int) $r['payment'], (int) $r['document']], $this->connection->fetchAllAssociative('SELECT * FROM tl_consho_price_reduction')));
        self::assertSame([77], $archived);
        self::assertContains(['addInfo', 'Die Rechnungskorrektur ist ausgestellt; die Mail an den Kunden ging nicht hinaus. Sie liegt an der Bestellung unter den Belegen.'], $this->messages);
    }

    private function reductionTables(): void
    {
        foreach (['tl_consho_order_item', 'tl_consho_withdrawal', 'tl_consho_withdrawal_item', 'tl_consho_complaint', 'tl_consho_complaint_item', 'tl_consho_price_reduction'] as $table) {
            DcaSchema::create($this->connection, $table);
        }

        $this->connection->insert('tl_consho_order_item', ['id' => 10, 'pid' => 1, 'productName' => 'Hiking pole', 'quantity' => '1.0000', 'unitPrice' => '25.0000', 'taxRate' => '20.0000', 'taxAmount' => '5.0000', 'lineTotal' => '30.0000']);
    }

    private function reduction(bool $invoiced): PriceReduction
    {
        $rows = $this->createStub(DocumentRepositoryInterface::class);
        $rows->method('findIdByOrderAndType')->willReturnCallback(static fn (int $orderId, DocumentType $type): int|null => $invoiced && DocumentType::Invoice === $type ? 50 : null);
        $documents = $this->createStub(DocumentIssuerInterface::class);
        $documents->method('correct')->willReturn(77);

        return new PriceReduction($this->connection, new CreditLines($this->connection, new DocumentPayloadBuilder()), $rows, $documents);
    }

    public function testErstattenBrauchtDasRechtZahlungenAnzulegen(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->controller($this->get('refundPayment'), false)->refund($this->dc(5));
    }

    /**
     * Refunding creates a payment row of this order; retry and manual change
     * the refund row itself — each checked against that record.
     */
    public function testDieRechteWerdenAmRichtigenDatensatzGeprueft(): void
    {
        $this->controller($this->get('refundPayment'))->refund($this->dc(5));
        self::assertInstanceOf(CreateAction::class, $this->subjects[0]);
        self::assertSame(1, $this->subjects[0]->getNew()['pid'] ?? null);

        $this->connection->insert('tl_consho_payment', ['id' => 7, 'pid' => 1, 'amount' => '-10.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'failed']);

        foreach (['retry', 'manual'] as $operation) {
            $this->subjects = [];
            $this->controller($this->get('refund'.ucfirst($operation)))->{$operation}($this->dc(7));

            $subject = $this->firstSubject();
            self::assertInstanceOf(UpdateAction::class, $subject, $operation);
            self::assertSame(7, (int) $subject->getCurrentId(), $operation);
            self::assertNull($subject->getNew(), $operation.': keine neuen Werte, die Zeile ist gesperrt');
        }
    }

    /**
     * Read through a method: PHPStan would keep the array empty after the
     * reset above, not knowing the controller fills it.
     */
    private function firstSubject(): mixed
    {
        return $this->subjects[0] ?? null;
    }

    /**
     * Block Rechte, RM1: every way of paying back also needs the permission
     * "After-sales" — the right to change payments alone no longer does.
     */
    public function testOhneAfterSalesRechtWirdNichtsErstattetOderKorrigiert(): void
    {
        $this->afterSales = false;
        $this->connection->insert('tl_consho_payment', ['id' => 7, 'pid' => 1, 'amount' => '-10.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'failed']);
        $rows = $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment');

        foreach (['refund' => [5, 'refundPayment'], 'correct' => [5, 'correctPayment'], 'retry' => [7, 'refundRetry'], 'manual' => [7, 'refundManual']] as $method => [$id, $key]) {
            try {
                $this->controller($this->post($key, []))->{$method}($this->dc($id));
                self::fail($method.': verweigert erwartet');
            } catch (AccessDeniedHttpException) {
            }
        }

        self::assertSame('failed', $this->connection->fetchOne('SELECT payoutState FROM tl_consho_payment WHERE id = 7'));
        self::assertSame([], $this->card->refunds);
        self::assertSame($rows, $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment'), 'keine neue Zeile');
    }

    public function testErneutAuszahlenUndVonHandErledigtBrauchenDasRecht(): void
    {
        $this->connection->insert('tl_consho_payment', ['id' => 7, 'pid' => 1, 'amount' => '-10.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'failed']);

        foreach (['retry', 'manual'] as $operation) {
            try {
                $this->controller($this->post('refund'.ucfirst($operation), []), false)->{$operation}($this->dc(7));
                self::fail($operation.': verweigert erwartet');
            } catch (AccessDeniedHttpException) {
            }
        }

        self::assertSame('failed', $this->connection->fetchOne('SELECT payoutState FROM tl_consho_payment WHERE id = 7'));
        self::assertSame([], $this->card->refunds);
    }

    /**
     * "Erstatten" at THIS payment, even when a newer one could take it.
     */
    public function testErstattetWirdDieZahlungAnDerManKlickt(): void
    {
        $this->connection->insert('tl_consho_payment_attempt', ['id' => 11, 'pid' => 1, 'tokenHash' => 'h11', 'method' => 1, 'methodType' => 'card']);
        $this->connection->insert('tl_consho_payment', ['id' => 8, 'pid' => 1, 'amount' => '40.0000', 'receivedAt' => 300, 'attempt' => 11, 'reference' => 'tr_2', 'method' => 'Karte']);
        $this->card->refund = RefundResult::done('re_1');

        $this->redirected(fn () => $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '10', 'consho_reference' => 'Kulanz', 'consho_payout' => '1'] + self::split('0', '10', '0') + ['consho_confirmed' => '1']))->refund($this->dc(5)));

        self::assertSame('tr_1', $this->card->refunds[0]->paymentReference);
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT refundOf FROM tl_consho_payment WHERE amount < 0'));
    }

    /**
     * A colleague refunded the same payment between the form and the
     * confirmation: nothing is booked, and the operator is told.
     */
    public function testInzwischenErstattetBuchtNichts(): void
    {
        $this->onLock = function (): void {
            $this->connection->insert('tl_consho_payment', ['pid' => 1, 'amount' => '-30.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'done']);
        };

        $this->redirected(fn () => $this->controller($this->post('refundPayment', ['consho_occasion' => 'overpaid', 'consho_amount' => '30', 'consho_reference' => 'Kulanz', 'consho_payout' => '1'] + self::split('0', '30', '0') + ['consho_confirmed' => '1']))->refund($this->dc(5)));

        self::assertSame([], $this->card->refunds);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment WHERE amount < 0'));
        self::assertSame(['addError', 'Die Erstattung hat sich inzwischen geändert. Bitte die Liste neu ansehen.'], $this->messages[0]);
        self::assertSame([], $this->recorded);
    }

    public function testErneutAuszahlenUndVonHandErledigt(): void
    {
        $this->connection->insert('tl_consho_payment', ['id' => 7, 'pid' => 1, 'amount' => '-10.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'failed']);
        $this->card->refund = RefundResult::failed('Guthaben zu niedrig');

        $html = $this->controller($this->get('refundRetry'))->retry($this->dc(7));
        self::assertStringContainsString("Die Erstattung über 10,00\u{a0}€ wird noch einmal bei „Visa&quot; angefordert", $html);

        $this->redirected(fn () => $this->controller($this->post('refundRetry', []))->retry($this->dc(7)));
        self::assertCount(1, $this->card->refunds);
        self::assertSame('addError', $this->messages[0][0]);

        $this->redirected(fn () => $this->controller($this->post('refundManual', []))->manual($this->dc(7)));
        self::assertSame('manual', $this->connection->fetchOne('SELECT payoutState FROM tl_consho_payment WHERE id = 7'));
        self::assertSame(['addConfirmation', 'Die Erstattung ist als erledigt vermerkt.'], $this->messages[1]);

        // Once more: nothing left to do.
        $this->redirected(fn () => $this->controller($this->post('refundRetry', []))->retry($this->dc(7)));
        self::assertSame(['addError', 'Die Erstattung hat sich inzwischen geändert. Bitte die Liste neu ansehen.'], $this->messages[2]);
        self::assertCount(1, $this->card->refunds);
    }

    /**
     * Spec 9, N3: "Von Hand erledigt" offers the provider's refunds of that
     * amount; the chosen one's ID is stored.
     */
    public function testVonHandErledigtBietetDieErstattungenDesAnbietersAn(): void
    {
        $this->connection->insert('tl_consho_payment', ['id' => 7, 'pid' => 1, 'amount' => '-10.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'failed']);
        $this->card->listed = [
            ProviderEvent::refund('re_a', '10', 'EUR', 'refunded', 1_800_000_000),
            ProviderEvent::refund('re_b', '7', 'EUR', 'refunded', 1_800_000_000),
        ];

        $html = $this->controller($this->get('refundManual'))->manual($this->dc(7));
        self::assertStringContainsString('value="re_a"', $html);
        self::assertStringNotContainsString('value="re_b"', $html);
        self::assertStringContainsString('Keine davon', $html);

        $this->redirected(fn () => $this->controller($this->post('refundManual', ['consho_provider_refund' => 're_b']))->manual($this->dc(7)));
        self::assertSame('failed', $this->connection->fetchOne('SELECT payoutState FROM tl_consho_payment WHERE id = 7'), 'only one of those offered');
        self::assertSame('addError', $this->messages[0][0]);

        $this->redirected(fn () => $this->controller($this->post('refundManual', ['consho_provider_refund' => 're_a']))->manual($this->dc(7)));
        self::assertSame(['done', 're_a'], array_values($this->connection->fetchAssociative('SELECT payoutState, payoutReference FROM tl_consho_payment WHERE id = 7') ?: []));
    }

    public function testOhneAntwortDesAnbietersGehtDerVermerkWieBisher(): void
    {
        $this->connection->insert('tl_consho_payment', ['id' => 7, 'pid' => 1, 'amount' => '-10.0000', 'method' => 'refund', 'refundOf' => 5, 'payoutState' => 'failed']);
        $this->card->listed = new \RuntimeException('timeout');

        $html = $this->controller($this->get('refundManual'))->manual($this->dc(7));
        self::assertStringContainsString('stehen hier nicht zur Auswahl', $html);

        $this->redirected(fn () => $this->controller($this->post('refundManual', []))->manual($this->dc(7)));
        self::assertSame('manual', $this->connection->fetchOne('SELECT payoutState FROM tl_consho_payment WHERE id = 7'));
    }

    /**
     * Geldflüsse E8: amount and reason, a confirmation, then a locked
     * counter-booking — no provider asked, the balance's consequences as
     * after any row.
     */
    public function testKorrigierenBuchtNachDerBestaetigungEineGegenbuchung(): void
    {
        $this->connection->update('tl_consho_payment', ['lockedAt' => 50], ['id' => 6]);

        $html = $this->controller($this->get('correctPayment'))->correct($this->dc(6));
        self::assertStringContainsString('Korrektur zu Bestellung: WEB-1 — Bar', $html);
        self::assertStringContainsString("Höchstens 15,00\u{a0}€", $html);

        $html = $this->controller($this->post('correctPayment', ['consho_amount' => '13,50', 'consho_reference' => '15 statt 1,50 erfasst']))->correct($this->dc(6));
        self::assertStringContainsString("Die Zahlung über 15,00\u{a0}€ zählt danach nur noch 1,50\u{a0}€. Grund: 15 statt 1,50 erfasst.", $html);
        self::assertStringContainsString('name="consho_confirmed" value="1"', $html);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_payment WHERE refundOf = 6'), 'nothing booked yet');

        $this->redirected(fn () => $this->controller($this->post('correctPayment', ['consho_amount' => '13.5000', 'consho_reference' => '15 statt 1,50 erfasst', 'consho_confirmed' => '1']))->correct($this->dc(6)));

        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_payment WHERE refundOf = 6') ?: self::fail('no row');
        self::assertSame(['correction', '15 statt 1,50 erfasst', ''], [$row['method'], $row['reference'], $row['payoutState']]);
        self::assertSame([], $this->card->refunds);
        self::assertSame([1], $this->recorded);
        self::assertSame(['addConfirmation', 'Die Zahlung ist korrigiert.'], $this->messages[0]);
    }

    public function testKorrigierenVerlangtGrundUndHoechstensDenRest(): void
    {
        $this->connection->update('tl_consho_payment', ['lockedAt' => 50], ['id' => 6]);

        foreach ([['15,01', 'zu viel'], ['5', ''], ['0', 'null']] as [$amount, $reason]) {
            $html = $this->controller($this->post('correctPayment', ['consho_amount' => $amount, 'consho_reference' => $reason]))->correct($this->dc(6));
            self::assertStringNotContainsString('consho_confirmed', $html, $amount.'/'.$reason);
        }

        self::assertSame(['addError', "Bitte einen Betrag über 0 und höchstens 15,00\u{a0}€ sowie einen Grund eingeben."], $this->messages[0]);
    }

    public function testEineUngesperrteZahlungWirdBearbeitetNichtKorrigiert(): void
    {
        $html = $this->controller($this->get('correctPayment'))->correct($this->dc(6));

        self::assertStringNotContainsString('<form', $html);
        self::assertStringContainsString('noch nicht gesperrt', $html);
    }

    private function get(string $key): Request
    {
        return Request::create('/contao?do=consho_order&table=tl_consho_payment&key='.$key.'&id=5');
    }

    /**
     * @param array<string, string|list<string>> $data
     */
    private function post(string $key, array $data): Request
    {
        return Request::create('/contao?do=consho_order&table=tl_consho_payment&key='.$key.'&id=5', 'POST', $data);
    }

    private function redirected(\Closure $call): void
    {
        try {
            $call();
            self::fail('POST leitet um');
        } catch (RedirectResponseException) {
        }
    }

    private function controller(Request $request, bool $granted = true, PriceReduction|null $reduction = null, DocumentArchiverInterface|null $archiver = null): PaymentRefundBackendController
    {
        $requests = new RequestStack();
        $requests->push($request);

        $subjects = &$this->subjects;
        $security = $this->createMock(Security::class);
        $afterSales = $this->afterSales;
        $security->method('isGranted')->willReturnCallback(static function (mixed $attribute, mixed $subject = null) use ($granted, $afterSales, &$subjects): bool {
            if (AfterSalesPermission::ATTRIBUTE === $attribute) {
                return $afterSales;
            }

            $subjects[] = $subject;

            return $granted && ContaoCorePermissions::DC_PREFIX.'tl_consho_payment' === $attribute;
        });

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
        $framework->method('getAdapter')->willReturnCallback(static fn (string $class): Adapter => Message::class === $class ? $message : $system);

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../../contao/templates', 'Contao');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addGlobal('contao', ['request_token' => 'tok']);

        $methods = new class implements PaymentMethodLookupInterface {
            public function byId(int $methodId): PaymentMethod|null
            {
                return 1 === $methodId ? new PaymentMethod(1, 'card', 'Visa', []) : null;
            }
        };

        $orders = $this->createStub(PaymentChangeRepositoryInterface::class);
        $onLock = $this->onLock;
        $orders->method('lockOrder')->willReturnCallback(static function () use ($onLock): array {
            if (null !== $onLock) {
                $onLock();
            }

            return ['id' => '1'];
        });

        $recorded = $this->createMock(PaymentRecorded::class);
        $calls = &$this->recorded;
        $recorded->method('handle')->willReturnCallback(static function (int $orderId) use (&$calls): void {
            $calls[] = $orderId;
        });

        $payout = new RefundPayout($this->connection, TrackedWritesFactory::create($this->connection), $orders, $methods, new PaymentHandlers(new ServiceLocator([
            'card' => fn (): PaymentHandlerInterface => $this->card,
        ])));

        return new PaymentRefundBackendController($this->connection, $security, $framework, $requests, $twig, $payout, $methods, $recorded, reductions: $reduction, archiver: $archiver);
    }

    private function dc(int $id): DataContainer
    {
        $dc = $this->createMock(DataContainer::class);
        $dc->method('__get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'id' => $id,
            'table' => 'tl_consho_payment',
            default => null,
        });

        return $dc;
    }
}
