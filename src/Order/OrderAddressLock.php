<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Catalog\ProductKind;

/**
 * The customer and the addresses of an order stay correctable until a
 * document carries them (Connect-2, E2) — the one rule, for the back end mask
 * (OrderAddressLockListener) and for another system (block RA).
 *
 * A wrong house number is fixed before the parcel goes; afterwards the order
 * and the delivery note or invoice would tell two stories, and an invoice is
 * corrected by a document of its own, not by editing the order. So:
 *
 * - e-mail and both countries: never. The countries decided tax and shipping
 *   costs, and nothing recalculates them; an order to another country is a new
 *   order. The address is corrected by OrderEmailCorrection, which also ends
 *   the links sent to the old one;
 * - delivery address and the carrier's phone: until a delivery is recorded or
 *   a delivery note issued, and only while physical goods are left to ship —
 *   digital goods, services and vouchers go into no parcel the address could
 *   steer, even while they still wait for their release;
 * - customer and billing address: until an invoice is issued;
 * - the period for the remainder: until the invoice is issued or nothing is
 *   left to ship. It is read for that one invoice only, to state when the rest
 *   of a partial delivery is expected; after it, a change would have no effect;
 * - nothing of it while the order is in a status that locks changes or
 *   completes the order.
 */
class OrderAddressLock
{
    public const CUSTOMER_FIELDS = [
        'firstname', 'lastname', 'phone', 'company',
        'billingStreet', 'billingPostal', 'billingCity', 'billingState',
    ];

    public const SHIPPING_FIELDS = [
        'shippingCompany', 'shippingFirstname', 'shippingLastname',
        'shippingStreet', 'shippingPostal', 'shippingCity', 'shippingState',
        'shippingPhone',
    ];

    public const FIXED_FIELDS = ['email', 'billingCountry', 'shippingCountry'];

    public const REMAINDER_FIELD = 'remainderDeliveryDays';

    public function __construct(
        private readonly Connection $connection,
        private readonly OrderBalanceReaderInterface $balances,
    ) {
    }

    public function state(int $orderId): OrderAddressState
    {
        $order = $this->connection->fetchAssociative('SELECT anonymizedAt, erasureRequestedAt FROM tl_consho_order WHERE id = ?', [$orderId]);
        $held = $this->connection->fetchOne(
            'SELECT s.title FROM tl_consho_order o INNER JOIN tl_consho_order_status s ON s.id = o.orderStatus WHERE o.id = ? AND (s.isCompleted = 1 OR s.locksChanges = 1)',
            [$orderId],
        );

        $open = $this->balances->of($orderId)?->openGoods;

        return new OrderAddressState(
            invoiced: $this->hasDocument($orderId, 'invoice'),
            delivered: $this->hasDocument($orderId, 'deliveryNote') || false !== $this->connection->fetchOne('SELECT 1 FROM tl_consho_delivery WHERE pid = ? LIMIT 1', [$orderId]),
            complete: [] === $open,
            noParcel: null !== $open && !$this->anyPhysical($orderId, array_keys($open)),
            held: false === $held ? null : (string) $held,
            anonymized: false !== $order && null !== $order['anonymizedAt'],
            erasureRequested: false !== $order && null !== $order['erasureRequestedAt'],
        );
    }

    /**
     * The fields the mask locks, on top of FIXED_FIELDS.
     *
     * @return list<string>
     */
    public function locked(OrderAddressState $state): array
    {
        if (null !== $state->held) {
            return [...self::CUSTOMER_FIELDS, ...self::SHIPPING_FIELDS, self::REMAINDER_FIELD];
        }

        return [
            ...($state->invoiced ? self::CUSTOMER_FIELDS : []),
            ...($state->delivered || $state->noParcel ? self::SHIPPING_FIELDS : []),
            ...($state->invoiced || $state->complete ? [self::REMAINDER_FIELD] : []),
        ];
    }

    /**
     * Why another system may not write these fields (block RA). Stricter than
     * the mask: only the customer and the addresses, and nothing once the
     * order is anonymised or its erasure requested — the system still holds
     * the data, and its next comparison would bring them back.
     *
     * @param list<string> $fields
     *
     * @return array<string, OrderAddressRefusal> by field, only the refused ones
     */
    public function refusalsFromOutside(int $orderId, array $fields): array
    {
        $state = $this->state($orderId);
        $refusals = [];

        foreach ($fields as $field) {
            $customer = \in_array($field, self::CUSTOMER_FIELDS, true);

            $refusal = match (true) {
                $state->anonymized => OrderAddressRefusal::Anonymized,
                $state->erasureRequested => OrderAddressRefusal::ErasureRequested,
                !$customer && !\in_array($field, self::SHIPPING_FIELDS, true) => OrderAddressRefusal::FieldFixed,
                null !== $state->held => OrderAddressRefusal::StatusHeld,
                $customer => $state->invoiced ? OrderAddressRefusal::Invoiced : null,
                $state->delivered => OrderAddressRefusal::Delivered,
                $state->noParcel => OrderAddressRefusal::NoParcel,
                default => null,
            };

            if (null !== $refusal) {
                $refusals[$field] = $refusal;
            }
        }

        return $refusals;
    }

    /**
     * Whether any of these order items is a physical good — the only kind
     * that goes into a parcel.
     *
     * @param list<int> $itemIds
     */
    private function anyPhysical(int $orderId, array $itemIds): bool
    {
        if ([] === $itemIds) {
            return false;
        }

        foreach ($this->connection->fetchAllKeyValue('SELECT id, kind FROM tl_consho_order_item WHERE pid = ?', [$orderId]) as $id => $kind) {
            if (\in_array((int) $id, $itemIds, true) && ProductKind::stored(null === $kind ? null : (string) $kind)->isPhysical()) {
                return true;
            }
        }

        return false;
    }

    private function hasDocument(int $orderId, string $type): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM tl_consho_document WHERE pid = ? AND type = ? LIMIT 1', [$orderId, $type]);
    }
}
