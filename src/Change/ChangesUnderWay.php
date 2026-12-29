<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A change Contao announces BEFORE it writes: ondelete, and a new parent in
 * the save callback of `pid`. Only then is the owner still known. But somebody
 * asking the log in between would read the old state once more, and never hear
 * of the change. So the object is logged twice — at once, should the request
 * die, and again when the request is done and the row really written.
 */
final class ChangesUnderWay implements ResetInterface
{
    /**
     * @var array<string, array<int, true>> table => owners
     */
    private array $pending = [];

    public function __construct(
        private readonly ChangeOwner $owner,
        private readonly ChangeLog $log,
    ) {
    }

    /** For a callback, while the row still stands as it was. */
    public function about(string $table, int $id): void
    {
        $owners = $this->owner->owners($table, ['id' => $id]);
        $this->log->record($this->owner->object($table), $owners);

        foreach ($owners as $owner) {
            $this->pending[$table][$owner] = true;
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $table => $owners) {
            $owners = array_keys($owners);
            $gone = $this->owner->gone($table, $owners);
            $this->log->record($this->owner->object($table), array_values(array_diff($owners, $gone)));
            $this->log->record($this->owner->object($table), $gone, ChangeAction::Delete);
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }
}
