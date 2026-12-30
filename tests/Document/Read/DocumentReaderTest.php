<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Document\Read;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPayloadBuilder;
use Webwerkwien\ContaoConshoBundle\Document\Read\DocumentReader;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

final class DocumentReaderTest extends TestCase
{
    private const NOW = 1700000000;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($this->connection, 'tl_consho_order');
        DcaSchema::create($this->connection, 'tl_consho_document');

        $payload = (new DocumentPayloadBuilder())->build(
            ['orderNumber' => 'WEB-5', 'currency' => 'EUR', 'lastname' => 'P-Huber', 'billingStreet' => 'P-Gasse', 'billingCountry' => 'AT', 'email' => 'P-mail', 'netTotal' => '110.0000', 'taxTotal' => '10.0000', 'grandTotal' => '120.0000'],
            [
                ['lineType' => 'product', 'sku' => 'A-1', 'productName' => 'Seil &amp; Haken', 'quantity' => '2.0000', 'unitPrice' => '30.0000', 'lineTotal' => '60.0000', 'taxAmount' => '10.0000', 'taxRate' => '20.0000', 'taxCountry' => 'AT'],
                ['lineType' => 'product', 'sku' => 'G-1', 'productName' => 'Gutschein', 'quantity' => '1.0000', 'unitPrice' => '60.0000', 'lineTotal' => '60.0000', 'taxAmount' => '0.0000', 'taxRate' => '0.0000', 'taxCountry' => 'AT', 'priceSource' => 'notTaxable'],
            ],
            ['prepaid' => [['label' => '…1234', 'country' => 'AT', 'rate' => '20.0000', 'net' => '5.00', 'tax' => '1.00', 'gross' => '6.00']]],
        );
        $payload['payment']['dueDate'] = '2023-11-28';

        $this->connection->insert('tl_consho_order', ['id' => 5, 'shop' => 1, 'orderNumber' => 'WEB-5']);
        $this->connection->insert('tl_consho_document', ['id' => 1, 'pid' => 5, 'shop' => 1, 'type' => 'invoice', 'documentNumber' => 'R-1', 'issuedAt' => self::NOW, 'payload' => json_encode($payload)]);
        $this->connection->insert('tl_consho_document', ['id' => 2, 'pid' => 5, 'shop' => 1, 'type' => 'deliveryNote', 'documentNumber' => 'L-1', 'issuedAt' => self::NOW + 100, 'delivery' => 4, 'payload' => '{"order":{"orderNumber":"WEB-5","lastname":"P-Huber"},"items":[{"productName":"Seil","sku":"A-1","quantity":"2.0000"}]}']);
        $this->connection->insert('tl_consho_document', ['id' => 3, 'pid' => 6, 'shop' => 2, 'type' => 'invoice', 'documentNumber' => 'R-1', 'issuedAt' => self::NOW]);
        $this->connection->insert('tl_consho_document', ['id' => 4, 'pid' => 5, 'shop' => 1, 'type' => 'invoice', 'documentNumber' => null, 'issuer' => 'off', 'issuedAt' => self::NOW + 200, 'payload' => 'broken']);
    }

    public function testBetraegePositionenUndEmpfaengerAusDemEingefrorenenStand(): void
    {
        $this->connection->update('tl_consho_order', ['lastname' => 'Married'], ['id' => 5]);
        $document = $this->reader()->read([1], 1);
        self::assertNotNull($document);

        self::assertSame(['invoice', 'R-1', '2023-11-14T22:13:20Z', ['id' => 5, 'number' => 'WEB-5'], 'EUR', '110.00', '10.00', '120.00', '2023-11-28'], [
            $document['type'], $document['number'], $document['issuedAt'], $document['order'], $document['currency'], $document['netTotal'], $document['taxTotal'], $document['grandTotal'], $document['dueDate'],
        ]);
        self::assertSame([
            ['rate' => '20', 'country' => null, 'taxable' => true, 'net' => '50.00', 'tax' => '10.00', 'gross' => '60.00'],
            ['rate' => null, 'country' => null, 'taxable' => false, 'net' => '60.00', 'tax' => '0.00', 'gross' => '60.00'],
        ], $document['taxes']);
        self::assertSame([['country' => 'AT', 'rate' => '20', 'net' => '5.00', 'tax' => '1.00', 'gross' => '6.00']], $document['prepaid']);
        self::assertSame(['type' => 'product', 'sku' => 'A-1', 'name' => 'Seil & Haken', 'quantity' => '2', 'unitPrice' => '30.00', 'lineTotal' => '60.00', 'taxAmount' => '10.00', 'taxRate' => '20', 'taxCountry' => 'AT'], $document['items'][0]);
        self::assertSame(['P-Huber', 'P-Gasse', 'AT'], [$document['recipient']['lastname'], $document['recipient']['street'], $document['recipient']['country']]);
    }

    public function testMehrereSteuerlaender(): void
    {
        $this->connection->update('tl_consho_document', ['payload' => '{"taxSummary":{"DE:19.0000":{"net":"1","tax":"0.19","gross":"1.19"}}}'], ['id' => 1]);

        self::assertSame([['rate' => '19', 'country' => 'DE', 'taxable' => true, 'net' => '1.00', 'tax' => '0.19', 'gross' => '1.19']], $this->reader()->read([1], 1)['taxes'] ?? null);
    }

    public function testDerLieferscheinNenntKeinenBetrag(): void
    {
        $document = $this->reader()->read([1], 2);
        self::assertNotNull($document);

        self::assertSame([null, null, [], 4], [$document['grandTotal'], $document['currency'], $document['taxes'], $document['delivery']]);
        self::assertSame([['type' => 'product', 'sku' => 'A-1', 'name' => 'Seil', 'quantity' => '2']], $document['items']);
    }

    public function testNachDemAnonymisierenOhneEmpfaenger(): void
    {
        $this->connection->update('tl_consho_order', ['anonymizedAt' => self::NOW], ['id' => 5]);
        $document = $this->reader()->read([1], 1);
        self::assertNotNull($document);

        self::assertSame(['anonymized', '120.00'], [$document['customerData'], $document['grandTotal']]);
        self::assertStringNotContainsString('P-', (string) json_encode($document));
    }

    public function testNurDiesesShopsUndImZeitraum(): void
    {
        self::assertNull($this->reader()->read([1], 3));
        self::assertNull($this->reader()->read([1], 99));
        self::assertSame(2, $this->reader()->read([1, 2], 3)['shop'] ?? null);
        self::assertSame([1, 2, 3, 4], $this->reader()->ids([1, 2], null, null, 0, 10));
        self::assertSame([null, 'off', []], [$this->reader()->read([1], 4)['number'] ?? null, $this->reader()->read([1], 4)['issuer'] ?? '', $this->reader()->read([1], 4)['items'] ?? null]);

        self::assertSame([1, 2, 4], $this->reader()->ids([1], null, null, 0, 10));
        self::assertSame([2], $this->reader()->ids([1], null, null, 1, 1));
        self::assertSame([1, 2], $this->reader()->ids([1], self::NOW, self::NOW + 200, 0, 10), 'until is exclusive');
        self::assertSame([2, 4], $this->reader()->ids([1], self::NOW + 1, null, 0, 10));
    }

    private function reader(): DocumentReader
    {
        return new DocumentReader($this->connection);
    }
}
