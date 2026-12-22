<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

/**
 * An order taken by phone that cannot be placed as given. The message names
 * what applies instead, so that the next attempt need not guess.
 */
final class ManualOrderRefused extends \InvalidArgumentException
{
}
