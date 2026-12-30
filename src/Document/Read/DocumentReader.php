<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Document\Read;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPayloadBuilder;
use Webwerkwien\ContaoConshoBundle\Order\Read\OrderReader;

/**
 * The documents of a shop for another system, bookkeeping above all (block
 * RA). Amounts, lines and the recipient come from the snapshot the document
 * was issued with, never from the order as it is today.
 */
class DocumentReader
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * By id, which is the order they were issued in. A month's end asks for a
     * period: from inclusive, until exclusive.
     *
     * @param list<int> $shopIds
     *
     * @return list<int>
     */
    public function ids(array $shopIds, int|null $issuedFrom, int|null $issuedUntil, int $after, int $limit): array
    {
        $where = 'shop IN (?) AND id > ?';
        $values = [$shopIds, $after];

        if (null !== $issuedFrom) {
            $where .= ' AND issuedAt >= ?';
            $values[] = $issuedFrom;
        }

        if (null !== $issuedUntil) {
            $where .= ' AND issuedAt < ?';
            $values[] = $issuedUntil;
        }

        return array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_document WHERE '.$where.' ORDER BY id LIMIT '.max(1, $limit), $values, [ArrayParameterType::INTEGER]));
    }

    /**
     * @param list<int> $shopIds
     *
     * @return array<string, mixed>|null null: no document of these shops
     */
    public function read(array $shopIds, int $id): array|null
    {
        $row = $this->connection->fetchAssociative(
            'SELECT d.*, o.orderNumber, o.anonymizedAt FROM tl_consho_document d LEFT JOIN tl_consho_order o ON o.id = d.pid WHERE d.id = ? AND d.shop IN (?)',
            [$id, $shopIds],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER],
        );

        if (false === $row) {
            return null;
        }

        $payload = json_decode((string) $row['payload'], true);
        $payload = \is_array($payload) ? $payload : [];
        $order = \is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $anonymized = null !== $row['anonymizedAt'];
        // A delivery note states no amount at all.
        $amounts = \array_key_exists('grandTotal', $order);

        return [
            'id' => $id,
            'type' => (string) $row['type'],
            'number' => (string) $row['documentNumber'] ?: null,
            'shop' => (int) $row['shop'],
            'issuedAt' => OrderReader::moment($row['issuedAt']),
            'issuer' => (string) $row['issuer'],
            'externalState' => (string) $row['externalState'] ?: null,
            'order' => ['id' => (int) $row['pid'], 'number' => (string) ($row['orderNumber'] ?? $order['orderNumber'] ?? '')],
            'relatedDocument' => (int) $row['relatedDocument'] ?: null,
            'delivery' => (int) $row['delivery'] ?: null,
            'currency' => (string) ($order['currency'] ?? '') ?: null,
            'netTotal' => $amounts ? OrderReader::amount($order['netTotal'] ?? '') : null,
            'taxTotal' => $amounts ? OrderReader::amount($order['taxTotal'] ?? '') : null,
            'grandTotal' => $amounts ? OrderReader::amount($order['grandTotal']) : null,
            'dueDate' => (string) ($payload['payment']['dueDate'] ?? '') ?: null,
            'taxes' => self::taxes(\is_array($payload['taxSummary'] ?? null) ? $payload['taxSummary'] : []),
            // Tax already charged when a single-purpose voucher was sold,
            // deducted from the totals above by whoever books them.
            'prepaid' => array_map(self::prepaid(...), array_values(array_filter(\is_array($payload['prepaid'] ?? null) ? $payload['prepaid'] : [], is_array(...)))),
            'items' => array_map(static fn (array $item): array => self::item($item, $amounts), array_values(array_filter(\is_array($payload['items'] ?? null) ? $payload['items'] : [], is_array(...)))),
            'customerData' => $anonymized ? OrderReader::ANONYMIZED : OrderReader::GRANTED,
        ] + ($anonymized ? [] : ['recipient' => self::recipient($order)]);
    }

    /**
     * @param array<array-key, mixed> $summary by rate, "AT:20.0000" where there are several countries
     *
     * @return list<array<string, mixed>>
     */
    private static function taxes(array $summary): array
    {
        $taxes = [];

        foreach ($summary as $key => $entry) {
            $taxable = DocumentPayloadBuilder::NOT_TAXABLE !== $key;
            [$country, $rate] = str_contains((string) $key, ':') ? explode(':', (string) $key, 2) : ['', (string) $key];
            $taxes[] = [
                'rate' => $taxable ? OrderReader::quantity($rate) : null,
                'country' => $country ?: null,
                'taxable' => $taxable,
                'net' => OrderReader::amount($entry['net'] ?? ''),
                'tax' => OrderReader::amount($entry['tax'] ?? ''),
                'gross' => OrderReader::amount($entry['gross'] ?? ''),
            ];
        }

        return $taxes;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, string>
     */
    private static function prepaid(array $entry): array
    {
        return [
            'country' => (string) ($entry['country'] ?? ''),
            'rate' => OrderReader::quantity($entry['rate'] ?? ''),
            'net' => OrderReader::amount($entry['net'] ?? ''),
            'tax' => OrderReader::amount($entry['tax'] ?? ''),
            'gross' => OrderReader::amount($entry['gross'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private static function item(array $item, bool $amounts): array
    {
        return [
            // A snapshot from before the types had only articles.
            'type' => (string) ($item['lineType'] ?? '') ?: 'product',
            'sku' => OrderReader::text($item['sku'] ?? ''),
            'name' => OrderReader::text($item['productName'] ?? ''),
            'quantity' => OrderReader::quantity($item['quantity'] ?? ''),
        ] + ($amounts ? [
            'unitPrice' => OrderReader::amount($item['unitPrice'] ?? ''),
            'lineTotal' => OrderReader::amount($item['lineTotal'] ?? ''),
            'taxAmount' => OrderReader::amount($item['taxAmount'] ?? ''),
            'taxRate' => OrderReader::quantity($item['taxRate'] ?? ''),
            'taxCountry' => (string) ($item['taxCountry'] ?? '') ?: null,
        ] : []);
    }

    /**
     * @param array<string, mixed> $order
     *
     * @return array<string, string>
     */
    private static function recipient(array $order): array
    {
        return array_map(
            static fn (string $column): string => OrderReader::text($order[$column] ?? ''),
            OrderReader::BILLING_FIELDS + ['country' => 'billingCountry', 'vatId' => 'vatId', 'email' => 'email'],
        );
    }
}
