<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Address\OutsideText;
use Webwerkwien\ContaoConshoBundle\Change\TrackedWrites;
use Webwerkwien\ContaoConshoBundle\Payment\PaidBeforeShipping;

/**
 * A shipment reported by another system (block RA).
 *
 * In the back end an operator prepares a delivery, sees the order and then
 * reports it. DeliveryReported therefore checks neither payment nor
 * withdrawal. Nobody looks here, so create() asks first — and what follows
 * cannot be taken back: the invoice is issued, the customer has the mail.
 *
 * ── Two steps ───────────────────────────────────────────────────────────
 *
 *  1. create() checks under the order's lock and creates the delivery. The
 *     caller keeps its id, in the same transaction if it needs to.
 *  2. report() asks once more — the order may have changed since — and
 *     reports it. It must run outside any transaction: it sends the mail.
 *
 * Interrupted in between, the caller goes on with step 2 and the id it kept:
 * a delivery is never reported twice (DeliveryReported), so there is one mail
 * and one invoice.
 *
 * A caller with a transaction of its own around create() reads nothing in it
 * before: with REPEATABLE READ the checks would see the state from before the
 * lock. Whether the order is one the caller may touch is the caller's matter.
 *
 * A replacement for a complaint is not reported here; it belongs to its
 * complaint in the back end.
 */
class ExternalShipment
{
    private const CARRIER_LENGTH = 64;
    private const TRACKING_LENGTH = 128;

    /** A date without a time is midnight, before the order of the same day; and the other clock may be ahead. */
    private const DAY = 86400;

    public function __construct(
        private readonly Connection $connection,
        private readonly TrackedWrites $writes,
        private readonly PaymentChangeRepositoryInterface $orders,
        private readonly OrderBalanceReaderInterface $balances,
        private readonly DbalOrderStatusRepository $statuses,
        private readonly DeliveryContents $contents,
        private readonly DeliveryReported $reported,
    ) {
    }

    /**
     * @param array<int, string>|null $items     order item id => quantity; null for everything still to ship
     * @param int|null                $shippedAt null for now
     *
     * @throws ExternalShipmentRefused nothing was created
     *
     * @return int the delivery's id
     */
    public function create(int $orderId, array|null $items, string $carrier, string $trackingNumber, int|null $shippedAt, int $now): int
    {
        $carrier = trim($carrier);
        $trackingNumber = trim($trackingNumber);

        if (!OutsideText::isValid($carrier, self::CARRIER_LENGTH) || !OutsideText::isValid($trackingNumber, self::TRACKING_LENGTH)) {
            throw new ExternalShipmentRefused(ExternalShipmentRefusal::InvalidText);
        }

        return $this->connection->transactional(function () use ($orderId, $items, $carrier, $trackingNumber, $shippedAt, $now): int {
            $order = $this->orders->lockOrder($orderId) ?? throw new ExternalShipmentRefused(ExternalShipmentRefusal::UnknownOrder);

            $this->assertShippable($order, $orderId);

            if (null !== $shippedAt && ($shippedAt > $now + self::DAY || $shippedAt < (int) $order['createdAt'] - self::DAY)) {
                throw new ExternalShipmentRefused(ExternalShipmentRefusal::InvalidDate);
            }

            return $this->contents->create($orderId, $this->items($orderId, $items), $now, 0, $carrier, $trackingNumber, $shippedAt);
        });
    }

    /**
     * Where the report refuses — the order changed after create() — the
     * delivery is removed again, so that its quantities are free.
     *
     * @throws ExternalShipmentRefused the order may not be shipped any more; the delivery is gone
     */
    public function report(int $deliveryId, int $now): DeliveryReport
    {
        try {
            $report = $this->reported->report($deliveryId, $now, true, function (array $order): void {
                $this->assertShippable($order, (int) $order['id']);
            });
        } catch (ExternalShipmentRefused $refused) {
            $this->discard($deliveryId);

            throw $refused;
        }

        if (!\in_array($report->outcome, ['reported', 'alreadyReported'], true)) {
            $this->discard($deliveryId);
        }

        return $report;
    }

    private function discard(int $deliveryId): void
    {
        $orderId = (int) $this->connection->fetchOne('SELECT pid FROM tl_consho_delivery WHERE id = ?', [$deliveryId]);

        if ($orderId < 1) {
            return;
        }

        $this->connection->transactional(function () use ($deliveryId, $orderId): void {
            $this->orders->lockOrder($orderId);

            // Read again under the lock: only what nobody reported meanwhile.
            if (false !== $this->connection->fetchOne('SELECT id FROM tl_consho_delivery WHERE id = ? AND reportedAt IS NULL', [$deliveryId])) {
                $this->writes->delete('tl_consho_delivery_item', ['pid' => $deliveryId]);
                $this->writes->delete('tl_consho_delivery', ['id' => $deliveryId]);
            }
        });
    }

    /**
     * @param array<string, string> $order the locked row
     */
    private function assertShippable(array $order, int $orderId): void
    {
        $balance = $this->balances->of($orderId);

        $refusal = match (true) {
            null === $balance => ExternalShipmentRefusal::UnknownOrder,
            '' !== (string) ($order['anonymizedAt'] ?? '') => ExternalShipmentRefusal::Anonymized,
            $balance->cancelled => ExternalShipmentRefusal::Cancelled,
            true === $this->statuses->flags((int) $order['orderStatus'])?->holds() => ExternalShipmentRefusal::StatusHeld,
            false !== $this->connection->fetchOne("SELECT id FROM tl_consho_withdrawal WHERE pid = ? AND state = 'received' LIMIT 1", [$orderId]) => ExternalShipmentRefusal::WithdrawalOpen,
            BigDecimal::of($balance->outstanding())->isPositive() && $this->paidBeforeShipping((int) $order['paymentMethod']) => ExternalShipmentRefusal::Unpaid,
            default => null,
        };

        if (null !== $refusal) {
            throw new ExternalShipmentRefused($refusal);
        }
    }

    /**
     * A method that no longer exists says nothing about when it was paid:
     * unpaid stays refused, the operator can still report it.
     */
    private function paidBeforeShipping(int $methodId): bool
    {
        return PaidBeforeShipping::appliesTo((string) $this->connection->fetchOne('SELECT type FROM tl_consho_payment_method WHERE id = ?', [$methodId]));
    }

    /**
     * @param array<int, string>|null $items
     *
     * @return array<int, string>
     */
    private function items(int $orderId, array|null $items): array
    {
        $available = $this->contents->available($orderId, 0);
        // Without the drafts: what the order as such still owes.
        $open = $this->balances->of($orderId)->openGoods ?? [];

        if (null === $items && [] !== $available) {
            return $available;
        }

        if (null === $items || [] === $items) {
            throw new ExternalShipmentRefused(null === $items && $this->contents->concernsParcels($orderId) ? ExternalShipmentRefusal::Planned : ExternalShipmentRefusal::NothingToShip);
        }

        $goods = array_map('intval', $this->connection->fetchFirstColumn("SELECT id FROM tl_consho_order_item WHERE pid = ? AND lineType = 'product' AND kind = 'physical'", [$orderId]));
        $refused = $checked = [];

        foreach ($items as $itemId => $quantity) {
            try {
                $amount = BigDecimal::of($quantity)->strippedOfTrailingZeros();
            } catch (MathException) {
                $amount = BigDecimal::zero();
            }

            $refusal = match (true) {
                !\in_array($itemId, $goods, true) => ExternalShipmentRefusal::NotGoods,
                !$amount->isPositive(), $amount->getScale() > 4 => ExternalShipmentRefusal::InvalidQuantity,
                $amount->isGreaterThan($open[$itemId] ?? '0') => ExternalShipmentRefusal::TooMuch,
                $amount->isGreaterThan($available[$itemId] ?? '0') => ExternalShipmentRefusal::Planned,
                default => null,
            };

            if (null !== $refusal) {
                $refused[$refusal->value][] = $itemId;
            }

            // As a plain decimal: "1/2" and "2e0" are numbers to BigDecimal.
            $checked[$itemId] = (string) $amount;
        }

        if ([] !== $refused) {
            $first = array_key_first($refused);

            throw new ExternalShipmentRefused(ExternalShipmentRefusal::from($first), $refused[$first]);
        }

        return $checked;
    }
}
