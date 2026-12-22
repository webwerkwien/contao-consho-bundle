<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order\Import;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Order\Import\HistoricalOrderRecord;
use Webwerkwien\ContaoConshoBundle\Order\Import\HistoricalOrderRefused;
use Webwerkwien\ContaoConshoBundle\Order\Import\HistoricalOrderState;

/**
 * One line of the import file: read, and refused where it does not add up.
 */
class HistoricalOrderRecordTest extends TestCase
{
    private const NOW = 1_766_000_000;

    public function testEineVollstaendigeZeile(): void
    {
        $record = HistoricalOrderRecord::fromArray($this->data(), self::NOW);

        self::assertSame('10045', $record->reference);
        self::assertSame(HistoricalOrderState::Completed, $record->state);
        self::assertSame('EUR', $record->currency);
        self::assertSame('22.4000', $record->grandTotal);
        self::assertSame(['product', 'shipping'], array_column($record->items, 'lineType'));
        self::assertSame(['physical', ''], array_column($record->items, 'kind'));
        self::assertSame('3.0000', $record->items[0]['taxAmount'], 'Steuer = Zeilensumme − netto');
        self::assertSame(['AT', 'AT'], array_column($record->items, 'taxCountry'));
        self::assertSame([], $record->shipping);
    }

    public function testOhneZahlungsUndVersanddatumGiltDasBestelldatum(): void
    {
        $record = HistoricalOrderRecord::fromArray($this->data(['paidAt' => null, 'shippedAt' => null]), self::NOW);

        self::assertSame($record->createdAt, $record->paidAt);
        self::assertSame($record->createdAt, $record->shippedAt);
        self::assertSame(0, $record->cancelledAt);
    }

    public function testDerVersandFolgtDerZahlung(): void
    {
        $record = HistoricalOrderRecord::fromArray($this->data(['paidAt' => 1_709_400_000, 'shippedAt' => null]), self::NOW);

        self::assertSame(1_709_400_000, $record->shippedAt);
    }

    public function testDasStornoOhneDatumGiltAmBestelltag(): void
    {
        $record = HistoricalOrderRecord::fromArray($this->data(['state' => 'cancelled']), self::NOW);

        self::assertSame($record->createdAt, $record->cancelledAt);
        self::assertSame(0, $record->paidAt);
    }

    public function testSteuerlandUndZielFolgenDerLieferadresse(): void
    {
        $record = HistoricalOrderRecord::fromArray($this->data(['shipping' => ['firstname' => 'Max', 'country' => 'de']]), self::NOW);

        self::assertSame(['DE', 'DE'], array_column($record->items, 'destinationCountry'));
        self::assertSame('DE', $record->shipping['country']);
    }

    public function testEinGerundeterBruttostueckpreisLiegtImRahmen(): void
    {
        // 10 × 9.99 net at 20 % is 119.88; the old shop showed 11.99 a piece.
        $data = $this->data([
            'items' => [['name' => 'Socken', 'quantity' => 10, 'unitPrice' => '9.99', 'taxRate' => 20, 'lineTotal' => '119.90']],
            'netTotal' => '99.92', 'taxTotal' => '19.98', 'grandTotal' => '119.90',
        ]);

        self::assertSame('119.9000', HistoricalOrderRecord::fromArray($data, self::NOW)->grandTotal);
    }

    public function testEinWertAlsStringZahlGilt(): void
    {
        self::assertSame(14, HistoricalOrderRecord::fromArray($this->data(['withdrawalDays' => '14']), self::NOW)->withdrawalDays);
    }

    public function testDieReferenzEinerUnlesbarenZeile(): void
    {
        self::assertSame('10045', HistoricalOrderRecord::referenceOf(['reference' => ' 10045 '], 3));
        self::assertSame('line 3', HistoricalOrderRecord::referenceOf(['reference' => ['x']], 3));
        self::assertSame('line 4', HistoricalOrderRecord::referenceOf('kein Objekt', 4));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('refusals')]
    public function testAbgelehnt(array $overrides, string $message): void
    {
        $this->expectException(HistoricalOrderRefused::class);
        $this->expectExceptionMessage($message);

        HistoricalOrderRecord::fromArray($this->data($overrides), self::NOW);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusals(): iterable
    {
        $line = static fn (array $item): array => ['items' => [$item + ['name' => 'Stock', 'quantity' => 1, 'unitPrice' => '15', 'taxRate' => '20', 'lineTotal' => '18']], 'netTotal' => '15', 'taxTotal' => '3', 'grandTotal' => '18'];

        yield 'ohne Referenz' => [['reference' => ''], '"reference" is missing.'];
        yield 'ohne Nummer' => [['orderNumber' => null], '"orderNumber" is missing.'];
        yield 'ohne E-Mail' => [['billing' => ['country' => 'AT']], '"billing.email" is missing.'];
        yield 'ohne Land' => [['billing' => ['email' => 'a@example.org']], '"billing.country" is missing.'];
        yield 'Adresse kein Objekt' => [['shipping' => 'Wien'], '"shipping" is not an object.'];
        yield 'Zustand' => [['state' => 'shipped'], '"state" is missing or unknown. States: completed, cancelled.'];
        yield 'Kundentyp' => [['customerType' => 'b2b'], '"customerType" is missing or unknown. Types: consumer, business.'];
        yield 'ohne Datum' => [['createdAt' => null], '"createdAt" is missing.'];
        yield 'Datum ohne Versatz' => [['createdAt' => '2024-03-01 10:15:00'], '"createdAt" is no date: write it as 2024-03-01T10:15:00+01:00.'];
        yield 'Datum null' => [['createdAt' => 0], '"createdAt" is no date: write it as 2024-03-01T10:15:00+01:00.'];
        yield 'Zukunft' => [['paidAt' => self::NOW + 1], '"paidAt" lies in the future.'];
        yield 'ohne Waehrung' => [['currency' => ''], '"currency" is missing.'];
        yield 'ohne Rücktrittsfrist' => [['withdrawalDays' => null], '"withdrawalDays" is missing or not a whole number.'];
        yield 'negative Nachfrist' => [['withdrawalGraceDays' => -1], '"withdrawalGraceDays" is missing or not a whole number.'];
        yield 'keine Zeilen' => [['items' => []], '"items" needs at least one line.'];
        yield 'Zeilen als Objekt' => [['items' => ['a' => []]], '"items" needs at least one line.'];
        yield 'Zeile kein Objekt' => [['items' => ['x']], '"items[0]" is not an object.'];
        yield 'Zeilenart' => [$line(['type' => 'gift']), '"items[0].type" is unknown. Types: product, shipping, paymentFee, paymentDiscount, discount.'];
        yield 'Produktart' => [$line(['kind' => 'bundle']), '"items[0].kind" is unknown. Kinds: physical, digital, service, voucher.'];
        yield 'Menge null' => [$line(['quantity' => 0, 'lineTotal' => '0']), '"items[0].quantity" must be more than 0.'];
        yield 'negativer Steuersatz' => [$line(['taxRate' => '-20', 'lineTotal' => '12']), '"items[0].taxRate" is negative.'];
        yield 'Komma' => [$line(['unitPrice' => '15,00']), '"items[0].unitPrice" is no amount: write it with a dot, e.g. 19.90.'];
        yield 'ohne Preis' => [$line(['unitPrice' => null]), '"items[0].unitPrice" is missing.'];
        yield 'ohne Name' => [$line(['name' => '']), '"items[0].name" is missing.'];
        yield 'Zeile geht nicht auf' => [array_merge($line(['lineTotal' => '18.03']), ['grandTotal' => '18.03', 'netTotal' => '15.03']), '"items[0]" does not add up: 1.0000 × 15.0000 plus 20.0000% tax is 18.00, not 18.0300.'];
        yield 'Summe geht nicht auf' => [array_merge($line([]), ['grandTotal' => '18.01', 'netTotal' => '15.01']), 'The lines come to 18.0000, not to "grandTotal" 18.0100.'];
        yield 'Netto und Steuer' => [['taxTotal' => '3.41'], '"netTotal" 19.0000 and "taxTotal" 3.4100 do not come to "grandTotal" 22.4000.'];
        yield 'kein Objekt' => [['__replace' => 'x'], 'The line is not a JSON object.'];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>|string
     */
    private function data(array $overrides = []): array|string
    {
        if (isset($overrides['__replace'])) {
            return $overrides['__replace'];
        }

        return array_merge([
            'reference' => '10045',
            'orderNumber' => 'A-10045',
            'createdAt' => '2024-03-01T10:15:00+01:00',
            'state' => 'completed',
            'currency' => 'eur',
            'customerType' => 'consumer',
            'withdrawalDays' => 14,
            'withdrawalGraceDays' => 0,
            'billing' => ['firstname' => 'Erika', 'lastname' => 'Muster', 'country' => 'at', 'email' => 'erika@example.org'],
            'netTotal' => '19.00',
            'taxTotal' => '3.40',
            'grandTotal' => '22.40',
            'items' => [
                ['name' => 'Wanderstock', 'quantity' => 1, 'unitPrice' => '15.00', 'taxRate' => 20, 'lineTotal' => '18.00'],
                ['type' => 'shipping', 'name' => 'Paket', 'unitPrice' => '4.00', 'taxRate' => '10', 'lineTotal' => '4.40'],
            ],
        ], $overrides);
    }
}
