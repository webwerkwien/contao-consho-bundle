<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Dashboard;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\Dashboard\ConnectTile;
use Webwerkwien\ContaoConshoBundle\Dashboard\ExtensionStatus;
use Webwerkwien\ContaoConshoBundle\Dashboard\ExtensionStatusInterface;

/**
 * The Connect tile: administrators only; promotion without Connect, a small
 * confirmation with a valid licence, the reason without one.
 */
final class ConnectTileTest extends TestCase
{
    public function testOnlyAdministratorsSeeIt(): void
    {
        self::assertNull((new ConnectTile([], $this->security(false)))->view(time(), 'de'));
        self::assertNull((new ConnectTile([], null))->view(time(), 'de'), 'no security layer, nobody');
    }

    public function testWithoutConnectItAdvertisesIt(): void
    {
        $view = (new ConnectTile([$this->extension('consho-licensing', new ExtensionStatus(true))], $this->security(true)))->view(time(), 'de');

        self::assertSame(ConnectTile::PROMOTION, $view['state'] ?? null, 'another extension is not Connect');
        self::assertSame('https://consho.eu/de/shop/produkt/consho-connect', $view['shopUrl']);
        self::assertSame('https://consho.eu/en/shop/product/consho-connect', (new ConnectTile([], $this->security(true)))->view(time(), 'en')['shopUrl'] ?? null);
        self::assertSame('https://consho.eu/en/shop/product/consho-connect', (new ConnectTile([], $this->security(true)))->view(time(), 'fr')['shopUrl'] ?? null, 'other languages get the English page');
        self::assertSame('https://consho.eu/de/shop/produkt/consho-connect', (new ConnectTile([], $this->security(true)))->view(time(), 'de-AT')['shopUrl'] ?? null);
        self::assertSame('https://consho.eu/de/shop/produkt/consho-connect', (new ConnectTile([], $this->security(true)))->view(time(), 'de_AT')['shopUrl'] ?? null);
    }

    public function testInstalledAndLicensedIsReady(): void
    {
        $until = mktime(12, 0, 0, 3, 31, 2027);
        $view = (new ConnectTile([$this->extension('consho-connect', new ExtensionStatus(true, $until, '', '/contao?do=consho_licence'))], $this->security(true)))->view(time(), 'de');

        self::assertSame(ConnectTile::READY, $view['state'] ?? null);
        self::assertSame('31.03.2027', $view['until']);
        self::assertSame('', $view['reason']);
    }

    public function testReadyWithoutAnEndHasNoDate(): void
    {
        $view = (new ConnectTile([$this->extension('consho-connect', new ExtensionStatus(true))], $this->security(true)))->view(time(), 'de');

        self::assertSame(ConnectTile::READY, $view['state'] ?? null);
        self::assertSame('', $view['until']);
    }

    public function testAnInvalidLicenceSaysWhy(): void
    {
        $view = (new ConnectTile([$this->extension('consho-connect', new ExtensionStatus(false, null, 'Die Lizenz ist abgelaufen.', '/contao?do=consho_licence'))], $this->security(true)))->view(time(), 'de');

        self::assertSame(ConnectTile::LICENCE, $view['state'] ?? null);
        self::assertSame('Die Lizenz ist abgelaufen.', $view['reason']);
        self::assertSame('/contao?do=consho_licence', $view['licenceUrl']);
    }

    private function security(bool $admin): Security
    {
        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => $admin && 'ROLE_ADMIN' === $attribute);

        return $security;
    }

    private function extension(string $product, ExtensionStatus $status): ExtensionStatusInterface
    {
        return new class($product, $status) implements ExtensionStatusInterface {
            public function __construct(private readonly string $product, private readonly ExtensionStatus $status)
            {
            }

            public function product(): string
            {
                return $this->product;
            }

            public function status(int $now): ExtensionStatus
            {
                return $this->status;
            }
        };
    }
}
