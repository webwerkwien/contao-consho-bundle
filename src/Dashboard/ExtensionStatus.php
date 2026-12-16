<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Dashboard;

/**
 * What an installed extension says about its licence (ExtensionStatusInterface).
 */
final class ExtensionStatus
{
    /**
     * @param int|null $activeUntil end of the licence, null when it has none (e.g. in the dev environment)
     * @param string   $reason      why it is not allowed, as a sentence in the back end language; '' when allowed
     * @param string   $licenceUrl  the back end page where the licence is entered and checked
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly int|null $activeUntil = null,
        public readonly string $reason = '',
        public readonly string $licenceUrl = '',
    ) {
    }
}
