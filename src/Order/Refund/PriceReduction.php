<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Refund;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Doctrine\DBAL\Connection;
use Symfony\Component\Intl\Currencies;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuerInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentType;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundStateChangedException;

/**
 * A price reduction granted with "Erstatten" or "In Consho erfassen" — the
 * occasion "Preisnachlass", not a complaint.
 *
 * The consideration falls afterwards, so the tax owed falls with it; Consho's
 * tax report reads documents only, so the reduction needs one: an invoice
 * correction over the amount, mailed like every document.
 *
 * The amount is spread over the goods lines in proportion to what each is
 * still worth (CreditLines::worth(): units not gone back, after the order's
 * discounts and earlier reductions) — never more than that. The shares are
 * stored per line, so a later withdrawal or complaint credits only what is
 * left (ReductionShares).
 *
 * Only with an invoice: a correction corrects one. Without, the reduction is
 * not offered; lowering the price of an order not yet invoiced is a matter
 * of the invoice still to come.
 */
class PriceReduction
{
    public const OCCASION_OVERPAID = 'overpaid';

    public const OCCASION_REDUCTION = 'reduction';

    public const OCCASION_WHOLE = 'whole';

    public const OCCASIONS = [self::OCCASION_OVERPAID, self::OCCASION_REDUCTION, self::OCCASION_WHOLE];

    public function __construct(
        private readonly Connection $connection,
        private readonly CreditLines $creditLines,
        private readonly DocumentRepositoryInterface $documentRows,
        private readonly DocumentIssuerInterface $documents,
    ) {
    }

    public function hasInvoice(int $orderId): bool
    {
        return null !== $this->documentRows->findIdByOrderAndType($orderId, DocumentType::Invoice);
    }

    /**
     * The most a reduction may take: what the goods lines are still worth.
     */
    public function most(int $orderId): BigDecimal
    {
        $most = BigDecimal::zero();

        foreach ($this->worths($orderId) as $worth) {
            $most = $most->plus($worth);
        }

        return $most;
    }

    /**
     * The amount spread over the goods lines by what each is still worth,
     * rounded to the currency; the cents rounding leaves go to the lines with
     * the most room, one each. Null when the amount is not positive or more
     * than the lines are worth.
     *
     * @return array<int, string>|null order item id => gross share
     */
    public function split(int $orderId, string $amount, string $currency): array|null
    {
        $amount = BigDecimal::of($amount);
        $worths = $this->worths($orderId);
        $most = array_reduce($worths, static fn (BigDecimal $sum, BigDecimal $w): BigDecimal => $sum->plus($w), BigDecimal::zero());

        if (!$amount->isPositive() || $amount->isGreaterThan($most)) {
            return null;
        }

        $digits = '' !== $currency && Currencies::exists($currency) ? Currencies::getFractionDigits($currency) : 2;
        $unit = BigDecimal::one()->withPointMovedLeft($digits);
        $shares = [];

        foreach ($worths as $itemId => $worth) {
            $shares[$itemId] = $amount->multipliedBy($worth)->dividedBy($most, $digits, RoundingMode::Down);
        }

        $left = $amount->minus(array_reduce($shares, static fn (BigDecimal $sum, BigDecimal $s): BigDecimal => $sum->plus($s), BigDecimal::zero()));

        while ($left->isPositive()) {
            // The line with the most room left takes the next cent.
            $roomiest = null;

            foreach ($shares as $itemId => $share) {
                $room = $worths[$itemId]->minus($share);

                if ($room->isGreaterThanOrEqualTo($unit) && (null === $roomiest || $room->isGreaterThan($worths[$roomiest]->minus($shares[$roomiest])))) {
                    $roomiest = $itemId;
                }
            }

            if (null === $roomiest) {
                return null;
            }

            $shares[$roomiest] = $shares[$roomiest]->plus($unit);
            $left = $left->minus($unit);
        }

        return array_map(static fn (BigDecimal $share): string => (string) $share, array_filter($shares, static fn (BigDecimal $share): bool => $share->isPositive()));
    }

    /**
     * The reduction booked: the invoice correction and the shares per line.
     * Runs in the caller's transaction, under the order's lock, together with
     * the refund it belongs to — so neither stands without the other.
     *
     * @throws RefundStateChangedException where the order no longer allows it (no invoice, worth less meanwhile)
     *
     * @return int the invoice correction
     */
    public function book(int $orderId, string $amount, string $reference, int $now, int $paymentId): int
    {
        $invoiceId = $this->documentRows->findIdByOrderAndType($orderId, DocumentType::Invoice);
        $currency = (string) $this->connection->fetchOne('SELECT currency FROM tl_consho_order WHERE id = ?', [$orderId]);
        $shares = null === $invoiceId ? null : $this->split($orderId, $amount, $currency);

        if (null === $invoiceId || null === $shares) {
            throw new RefundStateChangedException();
        }

        $documentId = $this->documents->correct($invoiceId, $this->creditLines->reductionLines($orderId, $shares), $reference, [], self::OCCASION_REDUCTION);

        foreach ($shares as $itemId => $share) {
            $this->connection->insert('tl_consho_price_reduction', [
                'pid' => $orderId,
                'tstamp' => $now,
                'orderItem' => $itemId,
                'amount' => $share,
                'decidedAt' => $now,
                'payment' => $paymentId,
                'document' => $documentId,
            ]);
        }

        return $documentId;
    }

    /**
     * @return array<int, BigDecimal> order item id => what it is still worth, only those worth something
     */
    private function worths(int $orderId): array
    {
        $worths = [];

        foreach (array_keys($this->creditLines->goods($orderId)) as $itemId) {
            $worth = $this->creditLines->worth($orderId, $itemId);

            if ($worth->isPositive()) {
                $worths[$itemId] = $worth;
            }
        }

        return $worths;
    }
}
