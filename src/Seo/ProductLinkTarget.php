<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Seo;

use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityCriteria;
use Webwerkwien\ContaoConshoBundle\Translation\TranslationJoin;

/**
 * What a product link in a text points at (ProductLinkInsertTag).
 *
 * A main product links to itself; a variant to its main product, preselected —
 * it has no address of its own. Whether it may be linked is the catalogue's own
 * rule (VisibilityCriteria), the fifth place it applies: a link to a product
 * the shop would answer with 404 is worse than no link.
 */
final class ProductLinkTarget
{
    public function __construct(
        private readonly Connection $connection,
        private readonly VisibilityCriteria $criteria,
    ) {
    }

    /**
     * The main product behind an article id, also when it is not visible —
     * so the caller can tag its output with it and the link appears as soon as
     * the product is published.
     */
    public function mainOf(int $articleId): int|null
    {
        $pid = $this->connection->fetchOne('SELECT pid FROM tl_consho_product WHERE id = ?', [$articleId]);

        if (false === $pid || null === $pid) {
            return null;
        }

        return (int) $pid > 0 ? (int) $pid : $articleId;
    }

    /**
     * The main product's name in the page's language, or null when the article
     * cannot be shown in this shop and language.
     */
    public function visibleTitle(int $articleId, int $mainProductId, int $shopId, int $now, string $language, string $fallback): string|null
    {
        $visible = $this->criteria->mainProduct($shopId, $now, 'p', $language, $fallback);
        $translation = new TranslationJoin('tl_consho_product', $language, $fallback, 'p', 'tp');

        $title = $this->connection->fetchOne(
            \sprintf(
                'SELECT %s FROM tl_consho_product p %s WHERE p.id = :main AND %s',
                $translation->coalesce('title'),
                $translation->sql(),
                $visible->sql,
            ),
            ['main' => $mainProductId, ...$translation->params(), ...$visible->params],
        );

        if (false === $title || null === $title) {
            return null;
        }

        if ($articleId !== $mainProductId) {
            $variant = $this->criteria->variant($shopId, $now, 'v', $language, $fallback);

            $count = (int) $this->connection->fetchOne(
                \sprintf('SELECT COUNT(*) FROM tl_consho_product v WHERE v.id = :article AND %s', $variant->sql),
                ['article' => $articleId, ...$variant->params],
            );

            if (0 === $count) {
                return null;
            }
        }

        return (string) $title;
    }
}
