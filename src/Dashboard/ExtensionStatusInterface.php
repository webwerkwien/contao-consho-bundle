<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Dashboard;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by a paid extension that wants the dashboard to show its state.
 *
 * The core is free software and must not depend on the licence check of the
 * paid extensions; the extension answers through this interface instead.
 * Without an implementation for a product, the dashboard treats it as not
 * installed.
 */
#[AutoconfigureTag(self::TAG)]
interface ExtensionStatusInterface
{
    public const TAG = 'consho.extension_status';

    /**
     * The product key, e.g. "consho-connect".
     */
    public function product(): string;

    public function status(int $now): ExtensionStatus;
}
