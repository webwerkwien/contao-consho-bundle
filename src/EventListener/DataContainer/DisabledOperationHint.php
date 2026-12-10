<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;

/**
 * Lets a greyed-out operation say why it is grey.
 *
 * A disabled operation is drawn in the row only, as a bare icon without a
 * link, and the ⋯ menu leaves it out — so the icon has to explain itself.
 * Its `title` becomes the icon's alt. Contao's tooltips target `img[alt]`
 * only inside a link or button, so the free-standing icon is made a target
 * directly. A title attribute would do that too, but Contao leaves it on an
 * image and the browser adds its own tooltip beside Contao's.
 */
final class DisabledOperationHint
{
    public static function set(DataContainerOperation $operation, mixed $text): void
    {
        if (\is_string($text) && '' !== $text) {
            $operation['title'] = $text;
        }

        $operation['iconAttributes']->set('data-contao--tooltips-target', 'tooltip');
    }
}
