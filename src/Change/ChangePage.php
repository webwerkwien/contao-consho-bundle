<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

/**
 * An answer of ChangeFeed::since().
 *
 * `next` is the number to ask with the next time, also when `changes` is
 * empty: everything up to it has been considered, one's own changes included.
 */
final class ChangePage
{
    /**
     * @param list<Change> $changes
     */
    public function __construct(
        public readonly array $changes,
        public readonly int $next,
        public readonly bool $more,
    ) {
    }
}
