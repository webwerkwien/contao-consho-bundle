<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Seo;

use Contao\CoreBundle\DependencyInjection\Attribute\AsInsertTag;
use Contao\CoreBundle\InsertTag\InsertTagResult;
use Contao\CoreBundle\InsertTag\OutputType;
use Contao\CoreBundle\InsertTag\ResolvedInsertTag;
use Contao\CoreBundle\Routing\PageFinder;
use Contao\StringUtil;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Catalog\CatalogCacheTags;
use Webwerkwien\ContaoConshoBundle\Catalog\DbalCatalogSchedule;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * A product's address in any text:
 *
 *   {{consho_product_url::<id>}}             the address only
 *   {{consho_product_link::<id>}}            <a href="…">product name</a>
 *   {{consho_product_link::<id>::<text>}}    with a text of one's own
 *
 * `{{link_url::<detail page>}}` cannot do this: the detail page needs a
 * product in its address, and Contao cannot route it without one. Appending a
 * path by hand would bypass the operator's address pattern.
 *
 * The id is the product's (or a variant's) record id, like `{{news_url::…}}`:
 * it never changes and is the same in every language. The address comes from
 * ProductUrlGenerator for the start point of the page the tag stands on, so
 * the same tag gives the translated address on a page in another language. A
 * variant leads to its main product, preselected.
 *
 * Empty outside a shop, without a detail page, or for a product the catalogue
 * would not show here — never a link that leads nowhere. The cache tags are
 * set in that case as well, so publishing the product makes the link appear.
 *
 * A start or stop date changes the answer without anybody saving, so no tag
 * fires then: the result expires at the next such moment of the product, the
 * way its detail page does (DbalCatalogSchedule).
 */
final class ProductLinkInsertTag
{
    public function __construct(
        #[Autowire(service: 'contao.routing.page_finder')]
        private readonly PageFinder $pages,
        private readonly ShopResolver $shops,
        private readonly ShopLanguages $languages,
        private readonly ProductLinkTarget $targets,
        private readonly ProductUrlGenerator $urls,
        private readonly ProductPageRepositoryInterface $productPages,
        private readonly DbalCatalogSchedule $schedule,
    ) {
    }

    #[AsInsertTag('consho_product_url')]
    #[AsInsertTag('consho_product_link')]
    public function __invoke(ResolvedInsertTag $insertTag): InsertTagResult
    {
        $addressOnly = 'consho_product_url' === $insertTag->getName();
        $type = $addressOnly ? OutputType::url : OutputType::html;
        $parameter = trim((string) ($insertTag->getParameters()->get(0) ?? ''));
        $articleId = ctype_digit($parameter) ? (int) $parameter : 0;

        $page = $this->pages->getCurrentPage();
        $root = null === $page ? null : $this->shops->rootOf($page);
        $shopId = null === $root ? 0 : $this->shops->shopIdOfPage($root);

        if ($articleId < 1 || null === $root || $shopId < 1) {
            return new InsertTagResult('', $type);
        }

        $tags = ['contao.db.tl_page.'.$root->id];
        $mainProductId = $this->targets->mainOf($articleId);

        if (null === $mainProductId) {
            return new InsertTagResult('', $type, null, $tags);
        }

        // The product (its alias, name, publication) and the detail page (its
        // address pattern) decide the address: a change to either has to reach
        // every page that carries the link.
        $tags[] = CatalogCacheTags::product($mainProductId);
        $now = time();
        $next = $this->schedule->nextDetailChange($mainProductId, $now);
        $expires = null === $next ? null : new \DateTimeImmutable('@'.$next);
        $detailPageId = $this->productPages->findForRootPage((int) $root->id);

        if (null !== $detailPageId) {
            $tags[] = 'contao.db.tl_page.'.$detailPageId;
        }

        $language = (string) $root->language;
        $title = $this->targets->visibleTitle($articleId, $mainProductId, $shopId, $now, $language, $this->languages->fallbackOf($shopId));

        if (null === $title || null === $detailPageId) {
            return new InsertTagResult('', $type, $expires, $tags);
        }

        try {
            $address = $this->urls->generate(
                $mainProductId,
                (int) $root->id,
                UrlGeneratorInterface::ABSOLUTE_PATH,
                $articleId !== $mainProductId ? $articleId : 0,
            );
        } catch (ProductPageMissing|ExceptionInterface) {
            return new InsertTagResult('', $type, $expires, $tags);
        }

        if ($addressOnly) {
            return new InsertTagResult($address, OutputType::url, $expires, $tags);
        }

        $text = trim((string) ($insertTag->getParameters()->get(1) ?? ''));

        return new InsertTagResult(
            \sprintf('<a href="%s">%s</a>', StringUtil::specialchars($address), StringUtil::specialchars('' !== $text ? $text : $title)),
            OutputType::html,
            $expires,
            $tags,
        );
    }
}
