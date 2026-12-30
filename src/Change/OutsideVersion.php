<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Versions;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The version of a record another system changes (block RA), under the name of
 * that system: there is no user Contao could ask for.
 */
class OutsideVersion
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly UrlGeneratorInterface $router,
    ) {
    }

    /**
     * Before the change; the caller creates the new version after it.
     */
    public function before(string $table, int $id, string $module, string $by): Versions
    {
        $this->framework->initialize();

        $versions = $this->framework->createInstance(Versions::class, [$table, $id]);
        $versions->setUsername($by);
        $versions->setUserId(0);
        // Otherwise Versions takes the running request, the call from outside.
        $versions->setEditUrl($this->router->generate('contao_backend', ['do' => $module, 'act' => 'edit', 'id' => $id]));
        $versions->initialize();

        return $versions;
    }
}
