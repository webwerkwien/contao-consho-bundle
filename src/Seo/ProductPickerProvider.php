<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Seo;

use Contao\CoreBundle\Picker\AbstractInsertTagPickerProvider;
use Contao\CoreBundle\Picker\DcaPickerProviderInterface;
use Contao\CoreBundle\Picker\PickerConfig;
use Knp\Menu\FactoryInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Products" in the link dialog of the back end editor: pick a product and
 * the link becomes {{consho_product_url::<id>}} (ProductLinkInsertTag), so
 * nobody has to look up an id or type an address.
 *
 * Built like Contao's own article picker. Offered to whoever may open the
 * product module.
 */
final class ProductPickerProvider extends AbstractInsertTagPickerProvider implements DcaPickerProviderInterface
{
    public const NAME = 'conshoProductPicker';

    public function __construct(
        #[Autowire(service: 'knp_menu.factory')]
        FactoryInterface $menuFactory,
        RouterInterface $router,
        TranslatorInterface $translator,
        private readonly Security $security,
    ) {
        parent::__construct($menuFactory, $router, $translator);
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function supportsContext(string $context): bool
    {
        return 'link' === $context && $this->security->isGranted('contao_user.modules', 'consho_product');
    }

    public function supportsValue(PickerConfig $config): bool
    {
        return $this->isMatchingInsertTag($config);
    }

    public function getDcaTable(PickerConfig|null $config = null): string
    {
        return 'tl_consho_product';
    }

    /**
     * @return array<string, mixed>
     */
    public function getDcaAttributes(PickerConfig $config): array
    {
        $attributes = ['fieldType' => 'radio'];

        if ($this->supportsValue($config)) {
            $attributes['value'] = $this->getInsertTagValue($config);

            if ($flags = $this->getInsertTagFlags($config)) {
                $attributes['flags'] = $flags;
            }
        }

        return $attributes;
    }

    public function convertDcaValue(PickerConfig $config, mixed $value): string
    {
        return \sprintf($this->getInsertTag($config), $value);
    }

    /**
     * @return array<string, string|int>
     */
    protected function getRouteParameters(PickerConfig|null $config = null): array
    {
        return ['do' => 'consho_product'];
    }

    protected function getDefaultInsertTag(): string
    {
        return '{{consho_product_url::%s}}';
    }
}
