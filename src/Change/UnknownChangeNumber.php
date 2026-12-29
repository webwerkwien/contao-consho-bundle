<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

/**
 * The log has never given out this number: it was restored from a backup, or
 * emptied. What changed since cannot be told; whoever asks has to compare
 * everything once and go on from ChangeFeed::current().
 */
final class UnknownChangeNumber extends \OutOfRangeException
{
}
