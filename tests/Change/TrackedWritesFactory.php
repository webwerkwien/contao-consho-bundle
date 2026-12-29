<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Change;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\Change\ChangeLog;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOrigin;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;
use Webwerkwien\ContaoConshoBundle\Change\TrackedWrites;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * Tracked writes for a test that builds its classes by hand.
 */
final class TrackedWritesFactory
{
    public static function create(Connection $connection, ChangeOrigin|null $origin = null, int|null $now = null): TrackedWrites
    {
        return new TrackedWrites($connection, new ChangeOwner($connection), self::log($connection, $origin, $now));
    }

    public static function log(Connection $connection, ChangeOrigin|null $origin = null, int|null $now = null): ChangeLog
    {
        self::schema($connection);

        return new ChangeLog($connection, $origin ?? new ChangeOrigin(new RequestStack()), null === $now ? null : static fn (): int => $now);
    }

    /**
     * The log's ids start far away from any row a test writes. Code taking
     * the connection's lastInsertId() after a tracked insert gets the log's,
     * and with both starting at 1 no test would notice.
     */
    public static function schema(Connection $connection): void
    {
        if ($connection->createSchemaManager()->tablesExist(['tl_consho_change'])) {
            return;
        }

        DcaSchema::create($connection, 'tl_consho_change');
        DcaSchema::create($connection, 'tl_consho_projection_state');
        $connection->insert('tl_consho_change', ['id' => 9_000_000, 'object' => 'none']);
        $connection->delete('tl_consho_change', ['id' => 9_000_000]);
    }

    /**
     * @return list<string> "object id action", in the order written
     */
    public static function entries(Connection $connection): array
    {
        return array_map(
            static fn (array $row): string => implode(' ', $row),
            $connection->fetchAllAssociative('SELECT object, objectId, action FROM tl_consho_change ORDER BY id'),
        );
    }
}
