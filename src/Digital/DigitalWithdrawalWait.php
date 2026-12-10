<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Digital;

use Doctrine\DBAL\Connection;

/**
 * How long the digital lines of an order wait for the withdrawal period.
 *
 * Shared by the release, which waits, and the invoice, which names the day
 * the content is supplied. One computation, so the two cannot name different
 * days. Needs nothing but the database: the document side cannot depend on
 * DigitalRelease, which issues documents itself.
 */
final class DigitalWithdrawalWait
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * The last second of the withdrawal period the release waits for — null
     * where it does not wait: consent, a business customer, a shop without a
     * period.
     *
     * The period for digital content runs from the conclusion of the
     * contract (§ 11 Abs. 2 Z 3 FAGG: „mit dem Tag des Vertragsabschlusses";
     * § 355 Abs. 2 BGB: „beginnt mit Vertragsschluss"), not from a delivery:
     * there is none before. Counted the way the withdrawal window counts
     * (WithdrawalWindow): to the END of the day, in the installation's time
     * zone, plus the shop's grace days. A day too late costs nothing; a day
     * too early releases while the right still stands.
     *
     * @param array<string, mixed> $order
     */
    public function endsAt(array $order): int|null
    {
        if ((bool) ($order['businessCustomer'] ?? false) || self::given($order['digitalConsentAt'] ?? null)) {
            return null;
        }

        return $this->periodOf($order);
    }

    /**
     * The end of the shop's period for this order, whatever the consent.
     *
     * @param array<string, mixed> $order
     */
    public function periodOf(array $order): int|null
    {
        // Period and grace as frozen on the order row (tl_consho_order, every
        // caller passes the full row), the shop's for orders written before
        // they were.
        $shop = self::given($order['withdrawalDays'] ?? null)
            ? ['withdrawalDays' => $order['withdrawalDays'], 'withdrawalGraceDays' => $order['withdrawalGraceDays'] ?? 0]
            : $this->connection->fetchAssociative('SELECT withdrawalDays, withdrawalGraceDays FROM tl_consho_shop WHERE id = ?', [(int) $order['shop']]);
        $days = false === $shop ? 0 : (int) $shop['withdrawalDays'];

        if ($days <= 0) {
            return null;
        }

        return (new \DateTimeImmutable('@'.(int) $order['createdAt']))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify(\sprintf('+%d days', $days + max(0, (int) $shop['withdrawalGraceDays'])))
            ->setTime(23, 59, 59)
            ->getTimestamp();
    }

    /**
     * A value counts as given unless NULL or '' — rows read under a lock come
     * with every value cast to a string.
     */
    public static function given(mixed $value): bool
    {
        return null !== $value && '' !== (string) $value;
    }
}
