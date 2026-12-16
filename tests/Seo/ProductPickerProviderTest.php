<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Seo;

use Contao\CoreBundle\Picker\PickerConfig;
use Knp\Menu\FactoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Webwerkwien\ContaoConshoBundle\Seo\ProductPickerProvider;

/**
 * "Products" in the editor's link dialog: picking one writes
 * {{consho_product_url::<id>}}, and an existing tag opens with its product
 * selected.
 */
final class ProductPickerProviderTest extends TestCase
{
    public function testOfferedInTheLinkDialogToWhoeverMayOpenProducts(): void
    {
        self::assertTrue($this->provider(granted: true)->supportsContext('link'));
        self::assertFalse($this->provider(granted: false)->supportsContext('link'), 'no product module');
        self::assertFalse($this->provider(granted: true)->supportsContext('file'), 'not a link');
    }

    public function testPickingAProductWritesTheInsertTag(): void
    {
        self::assertSame('{{consho_product_url::42}}', $this->provider()->convertDcaValue(new PickerConfig('link'), 42));
        self::assertSame('tl_consho_product', $this->provider()->getDcaTable());
    }

    /** Contao adds |urlattr when the editor saves the link; the product stays selected. */
    public function testAnExistingTagOpensWithItsProductSelected(): void
    {
        $config = new PickerConfig('link', [], '{{consho_product_url::42|urlattr}}');

        self::assertTrue($this->provider()->supportsValue($config));
        self::assertSame(['fieldType' => 'radio', 'value' => '42', 'flags' => ['urlattr']], $this->provider()->getDcaAttributes($config));
    }

    public function testOtherLinksAreNotItsBusiness(): void
    {
        $config = new PickerConfig('link', [], '{{link_url::42}}');

        self::assertFalse($this->provider()->supportsValue($config));
        self::assertSame(['fieldType' => 'radio'], $this->provider()->getDcaAttributes($config));
    }

    public function testThePickerOpensTheProductModule(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router
            ->expects(self::once())
            ->method('generate')
            ->with('contao_backend', self::callback(static fn (array $parameters): bool => 'consho_product' === $parameters['do'] && '1' === $parameters['popup']))
            ->willReturn('/contao?do=consho_product')
        ;

        self::assertSame('/contao?do=consho_product', $this->provider(router: $router)->getUrl(new PickerConfig('link')));
    }

    private function provider(bool $granted = true, RouterInterface|null $router = null): ProductPickerProvider
    {
        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute, mixed $subject): bool => $granted && 'contao_user.modules' === $attribute && 'consho_product' === $subject);

        return new ProductPickerProvider(
            $this->createMock(FactoryInterface::class),
            $router ?? $this->createMock(RouterInterface::class),
            $this->createMock(TranslatorInterface::class),
            $security,
        );
    }
}
