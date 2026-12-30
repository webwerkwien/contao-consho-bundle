<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Catalog\Read;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Catalog\ProductKind;
use Webwerkwien\ContaoConshoBundle\Order\Read\OrderReader;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * The products of a shop as another system maintains them (block RA): the
 * main product with its variants and every price row.
 *
 * Not CatalogReader: that shows what a visitor sees. Here an unpublished
 * product counts as well, a price is the stored net with its conditions, and
 * no rule decides which one applies.
 *
 * What a variant does not set itself is null and comes from the main product.
 */
class ProductReader
{
    /** The variant's shop assignment narrows the main product's (VisibilityCriteria). */
    private const IN_SHOP = 'EXISTS (SELECT 1 FROM tl_consho_product_shop ms WHERE ms.pid = CASE WHEN p.pid > 0 THEN p.pid ELSE p.id END AND ms.shop IN (:shops)
                  AND (NOT EXISTS (SELECT 1 FROM tl_consho_product_shop vs WHERE vs.pid = p.id)
                       OR EXISTS (SELECT 1 FROM tl_consho_product_shop vs WHERE vs.pid = p.id AND vs.shop = ms.shop)))';

    public function __construct(
        private readonly Connection $connection,
        private readonly ShopLanguages $languages,
    ) {
    }

    /**
     * What has become of these products: variant of another one, and whether
     * one of the shops carries them.
     *
     * @param list<int> $shopIds
     * @param list<int> $ids
     *
     * @return array<int, array{variantOf: int|null, inShop: bool}> by id; the ones that do not exist, or were never saved, are missing
     */
    public function states(array $shopIds, array $ids): array
    {
        $states = [];

        foreach ([] === $ids ? [] : $this->connection->fetchAllAssociative(
            'SELECT p.id, p.pid, CASE WHEN '.self::IN_SHOP.' THEN 1 ELSE 0 END AS inShop FROM tl_consho_product p WHERE p.id IN (:ids) AND p.tstamp > 0',
            ['shops' => $shopIds, 'ids' => $ids],
            ['shops' => ArrayParameterType::INTEGER, 'ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $states[(int) $row['id']] = ['variantOf' => (int) $row['pid'] ?: null, 'inShop' => (bool) $row['inShop']];
        }

        return $states;
    }

    /**
     * The shop's main products in ascending order.
     *
     * @return list<int>
     */
    public function ids(int $shopId, int $after, int $limit): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT p.id FROM tl_consho_product p WHERE p.pid = 0 AND p.tstamp > 0 AND p.id > :after AND '.self::IN_SHOP.' ORDER BY p.id LIMIT '.max(1, $limit),
            ['shops' => [$shopId], 'after' => $after],
            ['shops' => ArrayParameterType::INTEGER],
        ));
    }

    /**
     * The articles — what goes into a basket: the variants, or a product that
     * has none — in ascending order, for reading the stock. Of all shops, and
     * of none: an article has one stock, whichever shops carry it.
     *
     * @return list<int>
     */
    public function articles(int $after, int $limit): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT p.id FROM tl_consho_product p
              WHERE p.id > ? AND p.tstamp > 0
                AND NOT EXISTS (SELECT 1 FROM tl_consho_product c WHERE c.pid = p.id)
              ORDER BY p.id LIMIT '.max(1, $limit),
            [$after],
        ));
    }

    /**
     * @return array<string, mixed>|null null: no main product of this shop
     */
    public function read(int $shopId, int $id): array|null
    {
        return $this->connection->transactional(fn (): array|null => $this->product($shopId, $id));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function product(int $shopId, int $id): array|null
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.* FROM tl_consho_product p WHERE (p.id = :id AND p.pid = 0 OR p.pid = :id) AND p.tstamp > 0 AND '.self::IN_SHOP.' ORDER BY p.pid, p.sorting, p.id',
            ['shops' => [$shopId], 'id' => $id],
            ['shops' => ArrayParameterType::INTEGER],
        );
        $main = $rows[0] ?? null;

        if (null === $main || (int) $main['id'] !== $id) {
            return null;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $titles = $this->titles($shopId, $ids);
        $prices = $this->prices($ids);
        $options = $this->options($ids);
        $taxClasses = $this->connection->fetchAllKeyValue('SELECT id, title FROM tl_consho_tax_class');
        $common = static fn (array $row): array => [
            'id' => (int) $row['id'],
            'sku' => OrderReader::text($row['sku']),
            'gtin' => OrderReader::text($row['gtin']),
            'mpn' => OrderReader::text($row['mpn']),
            // The default language is on the record itself.
            'title' => [$titles['']['language'] => OrderReader::text($row['title'])] + ($titles[(int) $row['id']] ?? []),
            'published' => (bool) $row['published'],
            'publishedFrom' => OrderReader::moment($row['start']),
            'publishedUntil' => OrderReader::moment($row['stop']),
            'taxClass' => isset($taxClasses[(int) $row['taxClass']]) ? ['id' => (int) $row['taxClass'], 'title' => OrderReader::text($taxClasses[(int) $row['taxClass']])] : null,
            'weight' => self::measure($row['weight']),
            'shippingWeight' => self::measure($row['shippingWeight']),
            'length' => self::measure($row['length']),
            'width' => self::measure($row['width']),
            'height' => self::measure($row['height']),
            'prices' => $prices[(int) $row['id']] ?? [],
        ];

        return $common($main) + [
            'kind' => ProductKind::stored((string) $this->connection->fetchOne('SELECT kind FROM tl_consho_product_type WHERE id = ?', [(int) $main['productType']]))->value,
            'supplierSku' => OrderReader::text($main['supplierSku']),
            // May be sold beyond the stock; one answer for all variants. Here and not with the stock: changing it is a change of the product.
            'backorder' => (bool) $main['stockBackorder'],
            'variants' => array_map(
                static fn (array $row): array => $common($row) + ['options' => $options[(int) $row['id']] ?? []],
                \array_slice($rows, 1),
            ),
        ];
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int|string, array<string, string>> product => language => title, and the default language under ''
     */
    private function titles(int $shopId, array $ids): array
    {
        $titles = ['' => ['language' => $this->languages->fallbackOf($shopId)]];

        foreach ($this->connection->fetchAllAssociative(
            "SELECT pid, language, title FROM tl_consho_translation WHERE ptable = 'tl_consho_product' AND pid IN (?) AND language IN (?) ORDER BY language",
            [$ids, $this->languages->translatedOf($shopId)],
            [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
        ) as $row) {
            if ('' !== (string) $row['title']) {
                $titles[(int) $row['pid']][(string) $row['language']] = OrderReader::text($row['title']);
            }
        }

        return $titles;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function prices(array $ids): array
    {
        $prices = [];

        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, pid, currency, net, inputMode, inputCountry, customerGroup, minQuantity, validFrom, validTo, subscriptionRule
               FROM tl_consho_price WHERE pid IN (?) AND tstamp > 0 ORDER BY pid, id',
            [$ids],
            [ArrayParameterType::INTEGER],
        ) as $row) {
            $prices[(int) $row['pid']][] = [
                'id' => (int) $row['id'],
                'currency' => (string) $row['currency'],
                'net' => OrderReader::amount($row['net']),
                // How it was entered: "gross" means gross in this country.
                'enteredAs' => (string) $row['inputMode'],
                'enteredCountry' => (string) $row['inputCountry'] ?: null,
                'customerGroup' => (int) $row['customerGroup'] ?: null,
                'minimumQuantity' => OrderReader::quantity($row['minQuantity']),
                'validFrom' => OrderReader::moment($row['validFrom']),
                'validUntil' => OrderReader::moment($row['validTo']),
                'subscriptionRule' => (int) $row['subscriptionRule'] ?: null,
            ];
        }

        return $prices;
    }

    /**
     * What tells the variants apart, e.g. {"property": "Colour", "value": "Red"}.
     *
     * @param list<int> $ids
     *
     * @return array<int, list<array{property: string, value: string}>>
     */
    private function options(array $ids): array
    {
        $options = [];

        foreach ($this->connection->fetchAllAssociative(
            'SELECT po.pid, g.title AS property, o.title AS value FROM tl_consho_product_option po
               JOIN tl_consho_property_option o ON o.id = po.optionId
               JOIN tl_consho_property_group g ON g.id = o.pid
              WHERE po.pid IN (?) ORDER BY po.pid, g.title, o.sorting, o.id',
            [$ids],
            [ArrayParameterType::INTEGER],
        ) as $row) {
            $options[(int) $row['pid']][] = ['property' => OrderReader::text($row['property']), 'value' => OrderReader::text($row['value'])];
        }

        return $options;
    }

    /** Zero is "not entered". */
    private static function measure(mixed $value): string|null
    {
        $measure = OrderReader::quantity($value);

        return '0' === $measure ? null : $measure;
    }
}
