<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Order\OrderOrigin;
use Webwerkwien\ContaoConshoBundle\Order\OrderOriginVia;

/**
 * Where an order came from when it did not come from the checkout: written
 * once, read back as it was, and never a place for personal data.
 */
class OrderOriginTest extends TestCase
{
    public function testEineConnectBestellungTraegtNurDenWeg(): void
    {
        self::assertSame('{"via":"connect"}', OrderOrigin::connect()->toJson());
    }

    public function testEinImportTraegtQuelleReferenzUndVerweise(): void
    {
        $origin = OrderOrigin::import('xtcommerce', '4711', invoiceNumber: '2023-0815', invoiceFile: 'files/import/2023-0815.pdf', status: 'Versendet');

        self::assertSame(
            '{"via":"import","source":"xtcommerce","reference":"4711","invoiceNumber":"2023-0815","invoiceFile":"files/import/2023-0815.pdf","status":"Versendet"}',
            $origin->toJson(),
        );
    }

    public function testLeereAngabenFallenWeg(): void
    {
        self::assertSame('{"via":"import","source":"shop","reference":"1"}', OrderOrigin::import('shop', '1')->toJson());
    }

    public function testHinUndZurueck(): void
    {
        $origin = OrderOrigin::import('xtcommerce', '4711', invoiceNumber: '2023-0815', status: 'Ölig "zitiert"');

        $read = OrderOrigin::fromJson($origin->toJson());

        self::assertNotNull($read);
        self::assertSame(OrderOriginVia::Import, $read->via);
        self::assertSame('xtcommerce', $read->source);
        self::assertSame('4711', $read->reference);
        self::assertSame('2023-0815', $read->invoiceNumber);
        self::assertSame('', $read->invoiceFile);
        self::assertSame('Ölig "zitiert"', $read->status);
    }

    public function testUmlauteBleibenLesbar(): void
    {
        self::assertStringContainsString('Storniert für', OrderOrigin::import('alt', '1', status: 'Storniert für')->toJson());
    }

    public function testDieKasseHatKeineHerkunft(): void
    {
        self::assertNull(OrderOrigin::fromJson(null));
        self::assertNull(OrderOrigin::fromJson(''));
    }

    public function testUnlesbaresGiltAlsUnbekannt(): void
    {
        // The column is written only through this class; anything else in it
        // was put there by hand and is not trusted to say where it came from.
        self::assertNull(OrderOrigin::fromJson('{"via":"fax"}'));
        self::assertNull(OrderOrigin::fromJson('{"via":"fax","source":"alt","reference":"1"}'));
        self::assertNull(OrderOrigin::fromJson('not json'));
        self::assertNull(OrderOrigin::fromJson('[1]'));
    }

    public function testEinImportBrauchtQuelleUndReferenz(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An imported order needs a source and a reference (the order\'s id in the old system).');

        OrderOrigin::import('', '4711');
    }

    public function testEinImportOhneReferenzWirdAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('(the order\'s id in the old system).');

        OrderOrigin::import('xtcommerce', ' ');
    }

    public function testDieRechnungsdateiLiegtUnterFiles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The invoice file is a path in the file manager, starting with "files/".');

        OrderOrigin::import('xtcommerce', '4711', invoiceFile: '/etc/passwd');
    }

    public function testDieRechnungsdateiFuehrtNichtAusDerDateiverwaltung(): void
    {
        foreach (['files/../config/parameters.yml', 'files/import/..', 'files/import\\..\\..\\x.pdf'] as $path) {
            try {
                OrderOrigin::import('xtcommerce', '4711', invoiceFile: $path);
                self::fail($path);
            } catch (\InvalidArgumentException $e) {
                self::assertSame('The invoice file is a path in the file manager, starting with "files/".', $e->getMessage());
            }
        }

        // A name with two dots in it is still a name.
        self::assertSame('files/import/R..17.pdf', OrderOrigin::import('xtcommerce', '4711', invoiceFile: 'files/import/R..17.pdf')->invoiceFile);
    }

    public function testZuLangeAngabenWerdenAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"status" is longer than 255 characters.');

        OrderOrigin::import('xtcommerce', '4711', status: str_repeat('x', 256));
    }

    public function testDerImportzeitpunktReistMit(): void
    {
        $origin = OrderOrigin::import('xtcommerce', '10045', importedAt: 1_757_000_000);

        self::assertSame('{"via":"import","source":"xtcommerce","reference":"10045","importedAt":1757000000}', $origin->toJson());
        self::assertSame(1_757_000_000, OrderOrigin::fromJson($origin->toJson())?->importedAt);
        self::assertSame(0, OrderOrigin::fromJson('{"via":"import","source":"x","reference":"1","importedAt":"1757000000"}')?->importedAt);
    }
}
