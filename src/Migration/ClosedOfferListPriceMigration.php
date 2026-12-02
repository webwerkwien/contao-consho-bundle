<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Migration;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Catalog\ProjectionState;
use Webwerkwien\ContaoConshoBundle\Catalog\VisibilityProjector;
use Webwerkwien\ContaoConshoBundle\Pricing\ListPriceProjector;

/**
 * Projects closed offers once after P91 changed.
 *
 * A product sold only by plans limited to customer groups had no list price
 * before, so no listing, sitemap or catalogue reader showed it. It now has
 * one (ArticlePriceResolver::listPrice()) — but only once something refreshes
 * it, and nothing does until the product is saved. A shop selling to
 * businesses only would keep empty listings without this.
 *
 * Refreshes the products sold by subscription only, the only ones the change
 * can touch, rather than rebuilding the whole projection. The criterion is the
 * marker, not the result: a shop without closed offers writes nothing, and
 * "no new row" would keep this migration pending for ever (the lesson of
 * VisibilityProjectionMigration).
 */
final class ClosedOfferListPriceMigration extends AbstractMigration
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ListPriceProjector $prices,
        private readonly VisibilityProjector $visibility,
        private readonly ProjectionState $state,
    ) {
    }

    public function shouldRun(): bool
    {
        $schema = $this->connection->createSchemaManager();

        // The schema update runs between two migration passes; in the first
        // pass the tables may not exist yet.
        if (!$schema->tablesExist(['tl_consho_product', 'tl_consho_product_type', 'tl_consho_price', 'tl_consho_subscription_rule', 'tl_consho_product_list_price', 'tl_consho_product_visibility', 'tl_consho_projection_state'])) {
            return false;
        }

        // Both refreshes read the currency off the start pages, and the list
        // price rows their country (same guards as ListPriceMarketMigration).
        if (!\array_key_exists('consho_currency', $schema->listTableColumns('tl_page'))
            || !\array_key_exists('country', $schema->listTableColumns('tl_consho_product_list_price'))) {
            return false;
        }

        return null === $this->state->get(ProjectionState::LIST_PRICE_CLOSED_OFFERS);
    }

    public function run(): MigrationResult
    {
        $now = time();

        // Sold by subscription only as SaleModes reads it: a type that allows
        // subscriptions (ProductKind::allowsSubscription()); no type at all
        // counts as physical and sells once.
        $ids = array_map(intval(...), $this->connection->fetchFirstColumn(
            "SELECT p.id FROM tl_consho_product p
               JOIN tl_consho_product_type t ON t.id = p.productType AND t.kind IN ('digital', 'service')
              WHERE p.pid = 0 AND p.saleOnce = 0 AND p.saleSubscription = 1",
        ));

        $changed = [] === $ids ? 0 : $this->prices->refresh($ids, $now);

        if ($changed > 0) {
            $this->visibility->refresh($ids, $now);
        }

        $this->state->set(ProjectionState::LIST_PRICE_CLOSED_OFFERS, $now);

        return $this->createResult(true, \sprintf('Refreshed the list prices of %d subscription-only product(s); %d changed.', \count($ids), $changed));
    }
}
