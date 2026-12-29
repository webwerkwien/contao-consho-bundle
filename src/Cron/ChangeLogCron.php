<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Cron;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCronJob;
use Webwerkwien\ContaoConshoBundle\Change\ChangeFeed;

/**
 * Keeps the change log small (ChangeFeed::compact()). Numbering comes with
 * it; whoever reads the log numbers what has been added since.
 */
#[AsCronJob('daily')]
class ChangeLogCron
{
    public function __construct(private readonly ChangeFeed $feed)
    {
    }

    public function __invoke(): void
    {
        $this->feed->compact();
    }
}
