<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Import;

/**
 * What an import or a rollback did, or would do without --write. Counts and
 * references only — no name, no address, no e-mail address.
 */
final class HistoricalOrderReport
{
    public int $added = 0;

    public int $unchanged = 0;

    public int $replaced = 0;

    public int $removed = 0;

    // Past their retention period already: they would be anonymised at once.
    public int $expired = 0;

    /**
     * Set where the file holds numbers the shop would issue itself, open
     * orders included: the counter has to go to `raiseTo`, the highest of them.
     *
     * @var array{prefix: string, current: int, raiseTo: int}|null
     */
    public array|null $orderCounter = null;

    /**
     * A list, not a map by reference: a reference like "10045" would turn
     * into an integer key, and two lines may share one.
     *
     * @var list<array{reference: string, reason: string}>
     */
    public array $refused = [];

    public function __construct(public readonly bool $written)
    {
    }

    public function refuse(string $reference, string $reason): void
    {
        $this->refused[] = ['reference' => $reference, 'reason' => $reason];
    }
}
