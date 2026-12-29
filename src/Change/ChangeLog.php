<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

use Doctrine\DBAL\Connection;

/**
 * Appends to the change log. Only ever an INSERT: two purchases at the same
 * time never wait for each other here.
 *
 * Called by TrackedWrites, and directly where Contao has written the row
 * itself (the callbacks of a mask).
 *
 * After this, the connection's lastInsertId() is the log's. Whoever needs the
 * id of a row takes TrackedWrites::lastInsertId().
 */
class ChangeLog
{
    /**
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ChangeOrigin $origin,
        private readonly \Closure|null $clock = null,
    ) {
    }

    /**
     * An id of 0 is no object: a withdrawal nobody has assigned to an order.
     *
     * @param int|list<int> $ids
     */
    public function record(ChangedObject $object, array|int $ids, ChangeAction $action = ChangeAction::Change): void
    {
        $now = null !== $this->clock ? ($this->clock)() : time();
        $origin = $this->origin->current();

        foreach (array_unique((array) $ids) as $id) {
            if ($id <= 0) {
                continue;
            }

            $this->connection->insert('tl_consho_change', [
                'tstamp' => $now,
                'object' => $object->value,
                'objectId' => $id,
                'action' => $action->value,
                'origin' => $origin,
            ]);
        }
    }
}
