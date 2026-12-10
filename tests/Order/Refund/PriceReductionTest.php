<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order\Refund;

use Brick\Math\BigDecimal;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuerInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPayloadBuilder;
use Webwerkwien\ContaoConshoBundle\Document\DocumentRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentType;
use Webwerkwien\ContaoConshoBundle\Order\Refund\CreditLines;
use Webwerkwien\ContaoConshoBundle\Order\Refund\PriceReduction;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundStateChangedException;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Withdrawal\WithdrawalSchema;

/**
 * A price reduction granted with a refund: spread over the goods lines by
 * what each is still worth, an invoice correction, and stored so a later
 * return credits only what is left.
 *
 * Order: 2 × hiking pole (60.00), 1 × backpack (35.00), one parcel (5.00).
 */
final class PriceReductionTest extends TestCase
{
    private const ORDER = 7;

    private Connection $connection;

    /** @var list<array{int, list<array<string, string>>, string, string}> */
    private array $corrections = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        WithdrawalSchema::create($this->connection);
        DcaSchema::create($this->connection, 'tl_consho_order_item');
        DcaSchema::create($this->connection, 'tl_consho_order');

        $this->connection->insert('tl_consho_order', ['id' => self::ORDER, 'orderNumber' => 'WEB-7', 'currency' => 'EUR']);
        $this->connection->insert('tl_consho_order_item', ['id' => 1, 'pid' => self::ORDER, 'productName' => 'Hiking pole', 'quantity' => '2.0000', 'unitPrice' => '25.0000', 'taxRate' => '20.0000', 'taxAmount' => '10.0000', 'lineTotal' => '60.0000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 2, 'pid' => self::ORDER, 'productName' => 'Backpack', 'quantity' => '1.0000', 'unitPrice' => '29.1667', 'taxRate' => '20.0000', 'taxAmount' => '5.8333', 'lineTotal' => '35.0000']);
        $this->connection->insert('tl_consho_order_item', ['id' => 3, 'pid' => self::ORDER, 'productName' => 'Parcel', 'quantity' => '1.0000', 'unitPrice' => '4.1667', 'taxRate' => '20.0000', 'taxAmount' => '0.8333', 'lineTotal' => '5.0000', 'lineType' => 'shipping']);
    }

    public function testAnteiligNachDemRestwertUndDerCentAnDieZeileMitDemMeistenPlatz(): void
    {
        $reduction = $this->reduction(true);

        self::assertTrue(BigDecimal::of('95')->isEqualTo($reduction->most(self::ORDER)), 'nur die Warenzeilen');
        // 10 × 60/95 = 6.315…, 10 × 35/95 = 3.684…: abgerundet 9.99, der Cent zur Stockzeile.
        self::assertSame([1 => '6.32', 2 => '3.68'], $reduction->split(self::ORDER, '10', 'EUR'));
        self::assertSame([1 => '60.00', 2 => '35.00'], $reduction->split(self::ORDER, '95', 'EUR'));
        self::assertNull($reduction->split(self::ORDER, '95.01', 'EUR'), 'mehr als die Zeilen wert sind');
        self::assertNull($reduction->split(self::ORDER, '0', 'EUR'));
    }

    public function testDerNachlassWirdKorrigiertUndGespeichertUndSenktDenRestwert(): void
    {
        $reduction = $this->reduction(true);

        self::assertSame(77, $reduction->book(self::ORDER, '10', 'Kulanz', 1_700_000_000, 12));

        [$invoice, $lines, $reference, $about] = $this->corrections[0];
        self::assertSame(50, $invoice);
        self::assertSame('reduction', $about);
        self::assertSame('Kulanz', $reference);
        self::assertSame(['-6.3200', '-3.6800'], array_column($lines, 'lineTotal'));

        $rows = $this->connection->fetchAllAssociative('SELECT orderItem, amount, payment, document FROM tl_consho_price_reduction ORDER BY orderItem');
        self::assertSame([[1, '6.32', 12, 77], [2, '3.68', 12, 77]], array_map(static fn (array $r): array => [(int) $r['orderItem'], (string) BigDecimal::of((string) $r['amount'])->toScale(2), (int) $r['payment'], (int) $r['document']], $rows));

        // A later withdrawal or complaint sees what is left.
        $credit = new CreditLines($this->connection, new DocumentPayloadBuilder());
        self::assertTrue(BigDecimal::of('53.68')->isEqualTo($credit->worth(self::ORDER, 1)));
        self::assertTrue(BigDecimal::of('85')->isEqualTo($reduction->most(self::ORDER)));
    }

    public function testOhneRechnungKeinNachlass(): void
    {
        $reduction = $this->reduction(false);

        self::assertFalse($reduction->hasInvoice(self::ORDER));
        $this->expectException(RefundStateChangedException::class);
        $reduction->book(self::ORDER, '10', 'Kulanz', 1_700_000_000, 12);
    }

    public function testMehrAlsDerRestwertBuchtNichts(): void
    {
        try {
            $this->reduction(true)->book(self::ORDER, '95.01', 'Kulanz', 1_700_000_000, 12);
            self::fail('Der Nachlass muss abgelehnt werden.');
        } catch (RefundStateChangedException) {
        }

        self::assertSame([], $this->corrections);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_price_reduction'));
    }

    private function reduction(bool $invoiced): PriceReduction
    {
        $rows = $this->createStub(DocumentRepositoryInterface::class);
        $rows->method('findIdByOrderAndType')->willReturnCallback(static fn (int $orderId, DocumentType $type): int|null => $invoiced && DocumentType::Invoice === $type ? 50 : null);

        $documents = $this->createStub(DocumentIssuerInterface::class);
        $documents->method('correct')->willReturnCallback(function (int $invoiceId, array $lines, string $reference, array $prepaid = [], string $about = 'withdrawal'): int {
            $this->corrections[] = [$invoiceId, $lines, $reference, $about];

            return 77;
        });

        return new PriceReduction($this->connection, new CreditLines($this->connection, new DocumentPayloadBuilder()), $rows, $documents);
    }
}
