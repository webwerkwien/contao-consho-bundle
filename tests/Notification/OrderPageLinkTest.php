<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Notification;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\PageModel;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Cart\ShopPageUrls;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationSourceInterface;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Token\TokenGenerator;
use Webwerkwien\ContaoConshoBundle\Token\TokenRepositoryInterface;

/**
 * Whether a shop has a start point with an order page in a language — asked
 * before an order is taken by phone, whose confirmation links there.
 */
class OrderPageLinkTest extends TestCase
{
    private const ROOT = 3;
    private const ORDER_PAGE = 9;

    public function testDerStartpunktMitBestellseite(): void
    {
        self::assertSame(self::ROOT, $this->link(self::ROOT, self::ORDER_PAGE)->rootWithOrderPage(1, 'de'));
    }

    public function testEinStartpunktOhneBestellseiteZaehltNicht(): void
    {
        self::assertNull($this->link(self::ROOT, 0)->rootWithOrderPage(1, 'de'));
    }

    public function testOhneStartpunktKeiner(): void
    {
        self::assertNull($this->link(null, self::ORDER_PAGE)->rootWithOrderPage(1, 'de'));
    }

    private function link(int|null $rootId, int $orderPageId): OrderPageLink
    {
        $source = $this->createMock(OrderConfirmationSourceInterface::class);
        $source->method('rootOf')->willReturn($rootId);

        $root = $this->createMock(PageModel::class);
        $root->method('row')->willReturn(['id' => self::ROOT, 'consho_orderPage' => $orderPageId]);

        $pages = $this->createMock(Adapter::class);
        $pages->method('__call')->willReturnCallback(
            fn (string $method, array $arguments): PageModel|null => match (true) {
                'findById' === $method && self::ROOT === $arguments[0] => $root,
                'findById' === $method && self::ORDER_PAGE === $arguments[0] => $this->createMock(PageModel::class),
                default => null,
            },
        );

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($pages);

        $urls = $this->createMock(ContentUrlGenerator::class);
        $urls->method('generate')->willReturn('https://example.org/bestellung.html');

        return new OrderPageLink(
            $source,
            new ShopPageUrls($framework, new ShopResolver($framework), $urls),
            new TokenGenerator($this->createMock(TokenRepositoryInterface::class)),
            $framework,
        );
    }
}
