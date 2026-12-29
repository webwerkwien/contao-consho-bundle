<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

/**
 * One object in an answer of ChangeFeed: its latest entry.
 */
final class Change
{
    public function __construct(
        public readonly ChangedObject $object,
        public readonly int $id,
        public readonly ChangeAction $action,
        public readonly int $number,
        public readonly int $changedAt,
    ) {
    }
}
