<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Import;

/**
 * One order of an import that cannot be taken over as given. The others go
 * on; the report names this one by its reference, with the reason.
 */
final class HistoricalOrderRefused extends \InvalidArgumentException
{
}
