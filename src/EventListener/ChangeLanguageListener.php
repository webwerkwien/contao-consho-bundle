<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\PageModel;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Terminal42\ChangeLanguage\Event\ChangelanguageNavigationEvent;
use Webwerkwien\ContaoConshoBundle\Controller\Page\ProductPageController;
use Webwerkwien\ContaoConshoBundle\Seo\ProductAddressLookup;
use Webwerkwien\ContaoConshoBundle\Seo\ProductPageMissing;
use Webwerkwien\ContaoConshoBundle\Seo\ProductUrlGenerator;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * Points the language switcher of terminal42/contao-changelanguage at the same
 * product in the other language, on a product page.
 *
 * ── Why the module cannot do it alone ────────────────────────────────────
 *
 * The module builds each link from the linked page plus its own `parameters`
 * string, the way a news reader page works. A product page has no such
 * segment: its address is made of named placeholders (`/{alias}` by default,
 * ProductPageController), and the translated alias is something only Consho
 * knows. Contao's generator therefore refuses the link, the module catches
 * that and falls back to the start page — for the switcher and, worse, for the
 * hreflang links in the head, which then vanished from every product page.
 *
 * ── How it hands over the address ────────────────────────────────────────
 *
 * The hook can change the parameters or the target page, nothing else. So the
 * target becomes a detached copy of the page with type `redirect` and the
 * product's address as its URL: Contao's own page resolver answers such a
 * page with exactly that URL, and the module renders link, title and hreflang
 * as it does for any other page. The copy is never saved.
 *
 * The address comes from ProductUrlGenerator, the one place product addresses
 * are built, so a custom address pattern is followed in every language. A
 * preselected variant (`?variant=`) goes along: variants have no translation
 * of their own, the id means the same in every language.
 *
 * ── When the product is missing in the other language ────────────────────
 *
 * Not translated, or not offered in that start point's shop: the product page
 * there would answer 404. The link then goes to the page above the linked
 * product page — the shop page of that language — and is marked as no direct
 * fallback, the module's own way of saying "not this content". Without a
 * linked product page the module's choice stays as it is — except where that
 * choice is itself a product page, see pointAtShopPage().
 *
 * ── Without the module ───────────────────────────────────────────────────
 *
 * Contao calls a hook only where somebody triggers it, so this costs nothing
 * on an installation without changelanguage. The event class is never loaded
 * there.
 */
#[AsHook('changelanguageNavigation')]
final class ChangeLanguageListener
{
    /**
     * @param (\Closure(PageModel, string): PageModel)|null $redirectPage
     * @param (\Closure(): int)|null                         $clock
     */
    public function __construct(
        private readonly RequestStack $requests,
        private readonly ContaoFramework $framework,
        private readonly ShopResolver $shops,
        private readonly ShopLanguages $languages,
        private readonly ProductAddressLookup $lookup,
        private readonly ProductUrlGenerator $urls,
        private readonly \Closure|null $redirectPage = null,
        private readonly \Closure|null $clock = null,
    ) {
    }

    public function __invoke(ChangelanguageNavigationEvent $event): void
    {
        $request = $this->requests->getMainRequest();
        $productId = $request?->attributes->get(ProductPageController::PRODUCT_ATTRIBUTE);

        if (!\is_int($productId) || $productId < 1) {
            return;
        }

        $item = $event->getNavigationItem();
        $root = $item->getRootPage();
        $shopId = $this->shops->shopIdOfPage($root);

        if ($shopId < 1) {
            return;
        }

        $now = null !== $this->clock ? ($this->clock)() : time();

        if (!$this->lookup->isVisible($productId, $shopId, $now, (string) $root->language, $this->languages->fallbackOf($shopId))) {
            $this->pointAtShopPage($event);

            return;
        }

        $variantId = (int) $request->query->get(ProductUrlGenerator::VARIANT_PARAMETER, 0);

        try {
            $address = $this->urls->generate($productId, (int) $root->id, UrlGeneratorInterface::ABSOLUTE_URL, max(0, $variantId));
        } catch (ProductPageMissing) {
            // No product page below that start point: nothing better to offer
            // than what the module found.
            return;
        }

        // The linked product page lends title and page title; without a link
        // the start point does, as the module would have used it anyway.
        $like = $item->getTargetPage() ?? $root;

        $item->setTargetPage($this->redirectTo($like, $address), true, $item->isCurrentPage());
    }

    private function pointAtShopPage(ChangelanguageNavigationEvent $event): void
    {
        $item = $event->getNavigationItem();
        $target = $item->getTargetPage();

        // Any other page the module linked to is its own choice and routable.
        if ($target instanceof PageModel && ProductPageController::TYPE !== $target->type) {
            return;
        }

        $this->framework->initialize();

        $pages = $this->framework->getAdapter(PageModel::class);
        $parent = null === $target ? null : $pages->findPublishedById((int) $target->pid);

        if ($parent instanceof PageModel && 'root' !== $parent->type && !$this->leadsToProductPage($parent, $pages)) {
            $item->setTargetPage($parent, false, $item->isCurrentPage());

            return;
        }

        /*
         * No shop page to offer: the linked product page sits right below the
         * start point, below another product page, or none is linked. The
         * module then falls back to the first published page of type `regular`
         * below the start point; with none, it keeps the start point. Should
         * that end on a product page, the fallback needs an alias as well, and
         * the module does not catch the second failure: the whole page
         * answered 500. Leaving the language out on this page is the only link
         * that cannot break.
         */
        $root = $item->getRootPage();
        $fallback = $pages->findFirstPublishedRegularByPid((int) $root->id) ?? $root;

        if ($this->leadsToProductPage($fallback, $pages)) {
            $event->skipInNavigation();
        }
    }

    /**
     * Follows Contao's page resolver: a start point forwards to its first
     * published routable page, a forward page to its jump-to page or its first
     * published regular page. A product page anywhere on that way cannot be
     * linked without an alias.
     *
     * @param Adapter<PageModel> $pages
     */
    private function leadsToProductPage(PageModel|null $page, Adapter $pages): bool
    {
        for ($hops = 0; $page instanceof PageModel && $hops < 10; ++$hops) {
            switch ($page->type) {
                case ProductPageController::TYPE:
                    return true;

                case 'root':
                    $page = $pages->findFirstPublishedByPid((int) $page->id);
                    break;

                case 'forward':
                    $page = $page->jumpTo
                        ? $pages->findById((int) $page->jumpTo)
                        : $pages->findFirstPublishedRegularByPid((int) $page->id);
                    break;

                default:
                    return false;
            }
        }

        // Still on a page after ten steps: a loop or a chain too long to
        // follow. Contao would not get anywhere safe either, so no link.
        return $page instanceof PageModel;
    }

    private function redirectTo(PageModel $like, string $address): PageModel
    {
        if (null !== $this->redirectPage) {
            return ($this->redirectPage)($like, $address);
        }

        $page = $like->cloneDetached();
        $page->type = 'redirect';
        $page->url = $address;
        // The module opens a redirect page with `target` set in a new window.
        $page->target = false;

        return $page;
    }
}
