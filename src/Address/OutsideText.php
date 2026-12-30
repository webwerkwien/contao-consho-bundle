<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Address;

use Webwerkwien\ContaoConshoBundle\Security\InsertTagGuard;

/**
 * One line of a name or an address given by another system: refused where it
 * is too long, holds an insert tag or more than one line — never shortened or
 * cleaned, the other system would go on with a text the shop does not have.
 */
final class OutsideText
{
    public static function isValid(string $text, int $length): bool
    {
        return mb_check_encoding($text, 'UTF-8') && mb_strlen($text) <= $length && !InsertTagGuard::contains($text) && 1 !== preg_match('/[\x00-\x1f\x7f]/', $text);
    }
}
