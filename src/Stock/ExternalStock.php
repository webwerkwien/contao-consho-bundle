<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Stock;

use Brick\Math\BigDecimal;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The stock as another system reads and books it (block RA): a change, or a
 * count.
 *
 * ── A count is of a moment ──────────────────────────────────────────────
 *
 * "There are 12" was true when the other system last looked. Writing 12 would
 * bring back whatever the shop sold since. So the count names the movement it
 * knew, and what the shop booked after it is added:
 *
 *     change = counted + the shop's movements since − current stock
 *
 * Not the bookings from outside: the other system knows its own, and a second
 * count naming the same movement would add the first one's correction again.
 *
 * So only ONE other system may book the stock: two would take each other's
 * bookings out again. Whoever hands out the access sees to that.
 *
 * All three under the lock of the stock row, which every booking takes first
 * (StockBooking, StockAllocation). The movements are read under a lock as
 * well: within a longer transaction a plain read could still show the state
 * from before the lock.
 */
class ExternalStock
{
    /** decimal(10,4) */
    private const LIMIT = 1000000;

    public function __construct(
        private readonly Connection $connection,
        private readonly StockRows $rows,
        private readonly StockBooking $booking,
    ) {
    }

    /**
     * @param list<int> $articles
     *
     * @return array<int, StockFigure> by article; the ones without a stock of their own are missing
     */
    public function figures(array $articles): array
    {
        if ([] === $articles) {
            return [];
        }

        $figures = [];

        // One statement: a quantity and a movement of two moments would make
        // the next count wrong.
        foreach ($this->connection->fetchAllAssociative(
            "SELECT s.article, s.quantity, (SELECT MAX(m.id) FROM tl_consho_stock_movement m WHERE m.pid = s.id) AS movement
               FROM tl_consho_stock s
              WHERE s.article IN (?) AND s.active = 1 AND s.source = 'manual'",
            [$articles],
            [ArrayParameterType::INTEGER],
        ) as $row) {
            $figures[(int) $row['article']] = new StockFigure(StockBooking::scaled($row['quantity']), (int) $row['movement']);
        }

        return $figures;
    }

    /**
     * @throws ExternalStockRefused
     */
    public function adjust(int $article, BigDecimal $delta, int $now): StockFigure
    {
        return $this->locked($article, $now, fn (int $stockId, BigDecimal $current): StockFigure => $this->book($stockId, $current, $delta, $now));
    }

    /**
     * @param int $upToMovement the movement the other system knew when it counted (StockFigure)
     *
     * @throws ExternalStockRefused
     */
    public function counted(int $article, BigDecimal $quantity, int $upToMovement, int $now): StockFigure
    {
        if ($quantity->isNegative()) {
            throw new ExternalStockRefused(ExternalStockRefusal::InvalidQuantity);
        }

        return $this->locked($article, $now, function (int $stockId, BigDecimal $current) use ($quantity, $upToMovement, $now): StockFigure {
            // 0: counted before anything was ever booked.
            if (0 !== $upToMovement && false === $this->connection->fetchOne('SELECT id FROM tl_consho_stock_movement WHERE id = ? AND pid = ?', [$upToMovement, $stockId])) {
                throw new ExternalStockRefused(ExternalStockRefusal::UnknownMovement);
            }

            $since = BigDecimal::zero();

            foreach ($this->connection->fetchFirstColumn('SELECT delta FROM tl_consho_stock_movement WHERE pid = ? AND id > ? AND reason <> ? FOR UPDATE', [$stockId, $upToMovement, StockReason::External->value]) as $delta) {
                $since = $since->plus(StockBooking::scaled($delta));
            }

            return $this->book($stockId, $current, $quantity->plus($since)->minus($current), $now);
        });
    }

    /**
     * @param callable(int, BigDecimal): StockFigure $booking
     */
    private function locked(int $article, int $now, callable $booking): StockFigure
    {
        // The row may not exist yet (ManualStock) — but not on every call: it
        // writes, and a booking that changes nothing should leave no trace.
        if (null === $this->rows->activeRow($article)) {
            $this->rows->sync($article, $now);
        }

        return $this->connection->transactional(function () use ($article, $booking): StockFigure {
            $row = $this->connection->fetchAssociative(
                "SELECT id, quantity FROM tl_consho_stock WHERE article = ? AND active = 1 AND source = 'manual' FOR UPDATE",
                [$article],
            );

            return false === $row
                ? throw new ExternalStockRefused(ExternalStockRefusal::NoStock)
                : $booking((int) $row['id'], BigDecimal::of(StockBooking::scaled($row['quantity'])));
        });
    }

    private function book(int $stockId, BigDecimal $current, BigDecimal $delta, int $now): StockFigure
    {
        $delta = $delta->strippedOfTrailingZeros();

        // Refused rather than rounded: the other system would go on with a
        // figure the shop does not have.
        if ($delta->getScale() > 4 || $delta->abs()->isGreaterThanOrEqualTo(self::LIMIT) || $current->plus($delta)->abs()->isGreaterThanOrEqualTo(self::LIMIT)) {
            throw new ExternalStockRefused(ExternalStockRefusal::InvalidQuantity);
        }

        $after = $delta->isZero() ? (string) $current->toScale(4) : $this->booking->book($stockId, $delta, StockReason::External, $now);

        // The row is locked, so the latest movement is the one just booked. Read
        // under a lock as well: where nothing was booked, a longer transaction
        // would name one from before a sale this figure already contains.
        return new StockFigure($after, (int) $this->connection->fetchOne('SELECT MAX(id) FROM tl_consho_stock_movement WHERE pid = ? FOR UPDATE', [$stockId]));
    }
}
