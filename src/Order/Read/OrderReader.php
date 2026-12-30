<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Read;

use Brick\Math\BigDecimal;
use Contao\StringUtil;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Order\OrderBalanceReaderInterface;
use Webwerkwien\ContaoConshoBundle\Order\OrderOrigin;

/**
 * One order in full, for another system (block RA): head, customer, lines,
 * money, parcels, withdrawals, complaints, documents and the balance.
 *
 * Moments are ISO 8601 in UTC, amounts and quantities decimal text, texts
 * plain — ready to be sent. What it leaves out is a decision each time:
 *
 * - records opened in the back end and never saved (tstamp 0): Contao removes
 *   them without a trace, so nobody would ever hear of their end;
 * - what customer and operator wrote in a withdrawal or complaint;
 * - date of birth and the name VIES answered: nobody ships or books by them.
 *   The minimum age of the order is in;
 * - the provider's references of a refund, and the file of an old invoice.
 *
 * Personal data are in one block, `customer`, plus the tracking number of a
 * delivery and the reference of a payment. All of it is ABSENT, never empty,
 * where it was not granted or the order is anonymised: an empty value would
 * overwrite the customer in the other system.
 */
class OrderReader
{
    public const GRANTED = 'included';
    public const NOT_GRANTED = 'notGranted';
    public const ANONYMIZED = 'anonymized';

    /** The order's personal columns, by their name in the answer. */
    public const CUSTOMER_FIELDS = [
        'email' => 'email',
        'phone' => 'phone',
        'vatId' => 'vatId',
        'vatIdRequestIdentifier' => 'vatIdRequestIdentifier',
    ];

    public const BILLING_FIELDS = [
        'company' => 'company',
        'firstname' => 'firstname',
        'lastname' => 'lastname',
        'street' => 'billingStreet',
        'postal' => 'billingPostal',
        'city' => 'billingCity',
        'state' => 'billingState',
    ];

    public const SHIPPING_FIELDS = [
        'company' => 'shippingCompany',
        'firstname' => 'shippingFirstname',
        'lastname' => 'shippingLastname',
        'street' => 'shippingStreet',
        'postal' => 'shippingPostal',
        'city' => 'shippingCity',
        'state' => 'shippingState',
        'phone' => 'shippingPhone',
    ];

    /** Personal columns no other system gets, whatever it was granted. */
    public const WITHHELD_FIELDS = ['dateOfBirth', 'vatIdName'];

    public function __construct(
        private readonly Connection $connection,
        private readonly OrderBalanceReaderInterface $balances,
    ) {
    }

    /**
     * @return array<string, mixed>|null null: no such order
     */
    public function read(int $orderId, bool $customerData): array|null
    {
        // One transaction, so that the lines and the balance are of one moment.
        return $this->connection->transactional(fn (): array|null => $this->order($orderId, $customerData));
    }

    /**
     * The ids of the shops' orders in ascending order, for a first full comparison.
     *
     * @param list<int> $shopIds
     *
     * @return list<int>
     */
    public function ids(array $shopIds, int $after, int $limit): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT id FROM tl_consho_order WHERE shop IN (?) AND id > ? ORDER BY id LIMIT '.max(1, $limit),
            [$shopIds, $after],
            [ArrayParameterType::INTEGER],
        ));
    }

    /**
     * A number is unique within a shop only.
     *
     * @param list<int> $shopIds
     *
     * @return list<int>
     */
    public function idsOfNumber(array $shopIds, string $number, int $after, int $limit): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT id FROM tl_consho_order WHERE shop IN (?) AND orderNumber = ? AND id > ? ORDER BY id LIMIT '.max(1, $limit),
            [$shopIds, $number, $after],
            [ArrayParameterType::INTEGER],
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function order(int $orderId, bool $customerData): array|null
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$orderId]);
        $balance = $this->balances->of($orderId);

        if (false === $row || null === $balance) {
            return null;
        }

        $access = match (true) {
            null !== $row['anonymizedAt'] => self::ANONYMIZED,
            !$customerData => self::NOT_GRANTED,
            default => self::GRANTED,
        };
        $personal = self::GRANTED === $access;

        return [
            'id' => $orderId,
            'number' => (string) $row['orderNumber'],
            'shop' => (int) $row['shop'],
            'createdAt' => self::moment($row['createdAt']),
            'language' => (string) $row['language'],
            'status' => $this->status((int) $row['orderStatus']),
            'cancelledAt' => self::moment($row['cancelledAt']),
            'anonymizedAt' => self::moment($row['anonymizedAt']),
            'erasureRequestedAt' => self::moment($row['erasureRequestedAt']),
            'currency' => (string) $row['currency'],
            'netTotal' => self::amount($row['netTotal']),
            'taxTotal' => self::amount($row['taxTotal']),
            'grandTotal' => self::amount($row['grandTotal']),
            'pricesNet' => (bool) $row['pricesNet'],
            'businessCustomer' => (bool) $row['businessCustomer'],
            'billingCountry' => (string) $row['billingCountry'],
            'shippingCountry' => (string) $row['shippingCountry'],
            'vatIdStatus' => (string) $row['vatIdStatus'],
            'minimumAge' => (int) $row['minimumAge'],
            'shippingMethod' => ['id' => (int) $row['shippingMethod'], 'title' => self::text($row['shippingMethodTitle'])],
            'paymentMethod' => ['id' => (int) $row['paymentMethod'], 'title' => self::text($row['paymentMethodTitle'])],
            'paymentDueAt' => self::moment($row['paymentDueAt']),
            'paymentSettledAt' => self::moment($row['paymentSettledAt']),
            'subscription' => (int) $row['subscription'] ?: null,
            'servicePeriodFrom' => self::moment($row['servicePeriodFrom']),
            'servicePeriodUntil' => self::moment($row['servicePeriodUntil']),
            'import' => self::import(null === $row['origin'] ? null : (string) $row['origin']),
            'customerData' => $access,
        ] + ($personal ? ['customer' => self::customer($row)] : []) + [
            'balance' => [
                'claim' => self::amount($balance->claim),
                'paid' => self::amount($balance->paid),
                'outstanding' => self::amount($balance->outstanding()),
                'paymentState' => $balance->paymentState->value,
                'deliveryState' => $balance->deliveryState->value,
            ],
            'items' => $this->items($orderId, $balance->openGoods),
            'payments' => $this->payments($orderId, $personal),
            'deliveries' => $this->deliveries($orderId, $personal),
            'withdrawals' => $this->withdrawals($orderId),
            'complaints' => $this->complaints($orderId),
            'documents' => $this->documents($orderId),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function customer(array $row): array
    {
        $pick = static fn (array $fields): array => array_map(static fn (string $column): string => self::text($row[$column]), $fields);

        return ['id' => (int) $row['member'] ?: null] + $pick(self::CUSTOMER_FIELDS) + [
            'billing' => $pick(self::BILLING_FIELDS),
            'shipping' => $pick(self::SHIPPING_FIELDS),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function status(int $statusId): array|null
    {
        $row = $this->connection->fetchAssociative('SELECT title, isPaid, isShipped, isCancelled, isCompleted, locksChanges FROM tl_consho_order_status WHERE id = ?', [$statusId]);

        return false === $row ? null : [
            'id' => $statusId,
            'title' => self::text($row['title']),
            'paid' => (bool) $row['isPaid'],
            'shipped' => (bool) $row['isShipped'],
            'cancelled' => (bool) $row['isCancelled'],
            'completed' => (bool) $row['isCompleted'],
            'locked' => (bool) $row['locksChanges'],
        ];
    }

    /**
     * @return array<string, string>|null
     */
    private static function import(string|null $json): array|null
    {
        $origin = OrderOrigin::fromJson($json);

        // An order placed through a command has an origin, but no source.
        return null === $origin || '' === $origin->source ? null : [
            'source' => $origin->source,
            'reference' => $origin->reference,
            'invoiceNumber' => $origin->invoiceNumber,
        ];
    }

    /**
     * @param array<int, string> $open
     *
     * @return list<array<string, mixed>>
     */
    private function items(int $orderId, array $open): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'type' => (string) $row['lineType'],
                'kind' => (string) $row['kind'],
                'article' => (int) $row['product'] ?: null,
                'sku' => (string) $row['sku'],
                'name' => self::text($row['productName']),
                'quantity' => self::quantity($row['quantity']),
                'open' => self::quantity($open[(int) $row['id']] ?? '0'),
                'unitPrice' => self::amount($row['unitPrice']),
                'lineTotal' => self::amount($row['lineTotal']),
                'taxAmount' => self::amount($row['taxAmount']),
                'taxRate' => self::quantity($row['taxRate']),
                'taxCountry' => (string) $row['taxCountry'],
                'performedAt' => self::moment($row['performedAt']),
            ],
            $this->connection->fetchAllAssociative(
                'SELECT id, lineType, kind, product, sku, productName, quantity, unitPrice, lineTotal, taxAmount, taxRate, taxCountry, performedAt
                   FROM tl_consho_order_item WHERE pid = ? ORDER BY sorting, id',
                [$orderId],
            ),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function payments(int $orderId, bool $personal): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'receivedAt' => self::moment($row['receivedAt']),
                'amount' => self::amount($row['amount']),
                'method' => (string) $row['method'],
                'instrument' => (string) $row['instrument'],
                'refundOf' => (int) $row['refundOf'] ?: null,
                'payoutState' => (string) $row['payoutState'] ?: null,
            ] + ($personal ? ['reference' => self::text($row['reference'])] : []),
            $this->connection->fetchAllAssociative(
                'SELECT id, receivedAt, amount, method, instrument, reference, refundOf, payoutState FROM tl_consho_payment WHERE pid = ? AND tstamp > 0 ORDER BY id',
                [$orderId],
            ),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deliveries(int $orderId, bool $personal): array
    {
        $items = $this->lines(
            'SELECT di.pid, di.orderItem, di.quantity FROM tl_consho_delivery_item di INNER JOIN tl_consho_delivery d ON d.id = di.pid WHERE d.pid = ? ORDER BY di.id',
            $orderId,
            static fn (array $row): array => ['item' => (int) $row['orderItem'], 'quantity' => self::quantity($row['quantity'])],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'shippedAt' => self::moment($row['shippedAt']),
                'reportedAt' => self::moment($row['reportedAt']),
                'carrier' => self::text($row['carrier']),
                'complaint' => (int) $row['complaint'] ?: null,
                'items' => $items[(int) $row['id']] ?? [],
            ] + ($personal ? ['trackingNumber' => self::text($row['trackingNumber'])] : []),
            $this->connection->fetchAllAssociative(
                'SELECT id, shippedAt, reportedAt, carrier, trackingNumber, complaint FROM tl_consho_delivery WHERE pid = ? AND tstamp > 0 ORDER BY id',
                [$orderId],
            ),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function withdrawals(int $orderId): array
    {
        $items = $this->lines(
            'SELECT wi.pid, wi.orderItem, wi.quantity, wi.acceptedQuantity, wi.returnedQuantity, wi.restockedQuantity
               FROM tl_consho_withdrawal_item wi INNER JOIN tl_consho_withdrawal w ON w.id = wi.pid WHERE w.pid = ? ORDER BY wi.id',
            $orderId,
            static fn (array $row): array => [
                'item' => (int) $row['orderItem'],
                'quantity' => self::quantity($row['quantity']),
                'accepted' => self::quantity($row['acceptedQuantity']),
                'returned' => self::quantity($row['returnedQuantity']),
                'restocked' => self::quantity($row['restockedQuantity']),
            ],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'number' => (string) $row['number'],
                'receivedAt' => self::moment($row['receivedAt']),
                'state' => (string) $row['state'],
                'scope' => (string) $row['scope'],
                'decidedAt' => self::moment($row['decidedAt']),
                'returnReceivedAt' => self::moment($row['returnReceivedAt']),
                'refundAmount' => null === $row['refundAmount'] ? null : self::amount($row['refundAmount']),
                'refundedAt' => self::moment($row['refundedAt']),
                'document' => (int) $row['refundDocument'] ?: null,
                'items' => $items[(int) $row['id']] ?? [],
            ],
            $this->connection->fetchAllAssociative(
                'SELECT id, number, receivedAt, state, scope, decidedAt, returnReceivedAt, refundAmount, refundedAt, refundDocument FROM tl_consho_withdrawal WHERE pid = ? AND tstamp > 0 ORDER BY id',
                [$orderId],
            ),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function complaints(int $orderId): array
    {
        $items = $this->lines(
            'SELECT ci.pid, ci.orderItem, ci.quantity, ci.rescindedQuantity, ci.replacementQuantity, ci.returnedQuantity, ci.restockedQuantity
               FROM tl_consho_complaint_item ci INNER JOIN tl_consho_complaint c ON c.id = ci.pid WHERE c.pid = ? ORDER BY ci.id',
            $orderId,
            static fn (array $row): array => [
                'item' => (int) $row['orderItem'],
                'quantity' => self::quantity($row['quantity']),
                'rescinded' => self::quantity($row['rescindedQuantity']),
                'replacement' => self::quantity($row['replacementQuantity']),
                'returned' => self::quantity($row['returnedQuantity']),
                'restocked' => self::quantity($row['restockedQuantity']),
            ],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'number' => (string) $row['number'],
                'receivedAt' => self::moment($row['receivedAt']),
                'state' => (string) $row['state'],
                'remedy' => (string) $row['remedy'] ?: null,
                'decidedAt' => self::moment($row['decidedAt']),
                'resolvedAt' => self::moment($row['resolvedAt']),
                'returnReceivedAt' => self::moment($row['returnReceivedAt']),
                'refundAmount' => null === $row['refundAmount'] ? null : self::amount($row['refundAmount']),
                'refundedAt' => self::moment($row['refundedAt']),
                'document' => (int) $row['refundDocument'] ?: null,
                'items' => $items[(int) $row['id']] ?? [],
            ],
            $this->connection->fetchAllAssociative(
                'SELECT id, number, receivedAt, state, remedy, decidedAt, resolvedAt, returnReceivedAt, refundAmount, refundedAt, refundDocument FROM tl_consho_complaint WHERE pid = ? AND tstamp > 0 ORDER BY id',
                [$orderId],
            ),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function documents(int $orderId): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'type' => (string) $row['type'],
                'number' => (string) $row['documentNumber'],
                'issuedAt' => self::moment($row['issuedAt']),
                'issuer' => (string) $row['issuer'],
                'externalState' => (string) $row['externalState'] ?: null,
                'relatedDocument' => (int) $row['relatedDocument'] ?: null,
                'delivery' => (int) $row['delivery'] ?: null,
            ],
            $this->connection->fetchAllAssociative(
                'SELECT id, type, documentNumber, issuedAt, issuer, externalState, relatedDocument, delivery FROM tl_consho_document WHERE pid = ? ORDER BY id',
                [$orderId],
            ),
        );
    }

    /**
     * The lines of all records of one kind, by the id of their record.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $line
     *
     * @return array<int, list<array<string, mixed>>>
     */
    private function lines(string $sql, int $orderId, callable $line): array
    {
        $lines = [];

        foreach ($this->connection->fetchAllAssociative($sql, [$orderId]) as $row) {
            $lines[(int) $row['pid']][] = $line($row);
        }

        return $lines;
    }

    public static function moment(mixed $value): string|null
    {
        return (int) $value > 0 ? gmdate('Y-m-d\TH:i:s\Z', (int) $value) : null;
    }

    /**
     * Every decimal the shop keeps, two at least: "16.90", but "14.0833".
     */
    public static function amount(mixed $value): string
    {
        $amount = BigDecimal::of('' === (string) $value ? '0' : (string) $value)->strippedOfTrailingZeros();

        return (string) ($amount->getScale() < 2 ? $amount->toScale(2) : $amount);
    }

    /** "2", "0.5" — whatever the driver hands back. */
    public static function quantity(mixed $value): string
    {
        return (string) BigDecimal::of('' === (string) $value ? '0' : (string) $value)->strippedOfTrailingZeros();
    }

    public static function text(mixed $value): string
    {
        return StringUtil::decodeEntities((string) $value);
    }
}
