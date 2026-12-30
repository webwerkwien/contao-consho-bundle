<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Address\OutsideText;
use Webwerkwien\ContaoConshoBundle\Change\OutsideVersion;
use Webwerkwien\ContaoConshoBundle\Change\TrackedWrites;

/**
 * The customer and the addresses of an order corrected by another system
 * (block RA). What may still be changed is OrderAddressLock's; all of it is
 * written, or nothing.
 *
 * Call it outside a transaction that has read before: with REPEATABLE READ
 * the rules would see the state from before the lock.
 */
class ExternalAddressChange
{
    private const LENGTHS = ['Postal' => 32, 'State' => 64, 'Phone' => 64, 'phone' => 64];
    private const LENGTH = 255;

    public function __construct(
        private readonly Connection $connection,
        private readonly TrackedWrites $writes,
        private readonly OrderAddressLock $lock,
        private readonly OutsideVersion|null $versions = null,
    ) {
    }

    /**
     * @param array<string, string> $fields column => text; '' empties it
     * @param string                $by     who, for the version
     *
     * @throws ExternalAddressRefused nothing was written
     *
     * @return list<string> the columns that changed
     */
    public function change(int $orderId, array $fields, string $by, int $now): array
    {
        $fields = array_map(trim(...), $fields);

        return $this->connection->transactional(function () use ($orderId, $fields, $by, $now): array {
            // An invoice or a delivery issued at the same moment waits here,
            // or is seen by the rules below.
            $order = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ? FOR UPDATE', [$orderId]);
            $refusals = $this->lock->refusalsFromOutside($orderId, array_keys($fields));

            foreach ($fields as $column => $text) {
                if (!isset($refusals[$column]) && !OutsideText::isValid($text, self::length($column))) {
                    $refusals[$column] = OrderAddressRefusal::InvalidText;
                }
            }

            if ([] !== $refusals) {
                throw new ExternalAddressRefused($refusals);
            }

            $changed = false === $order ? [] : array_filter($fields, static fn (string $text, string $column): bool => $text !== (string) $order[$column], ARRAY_FILTER_USE_BOTH);

            if ([] !== $changed) {
                $version = $this->versions?->before('tl_consho_order', $orderId, 'consho_order', $by);
                $this->writes->update('tl_consho_order', $changed + ['tstamp' => $now], ['id' => $orderId]);
                $version?->create();
            }

            return array_keys($changed);
        });
    }

    private static function length(string $column): int
    {
        foreach (self::LENGTHS as $end => $length) {
            if (str_ends_with($column, $end)) {
                return $length;
            }
        }

        return self::LENGTH;
    }
}
