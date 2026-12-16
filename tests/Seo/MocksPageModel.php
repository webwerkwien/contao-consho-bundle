<?php

declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Seo;

use Contao\PageModel;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * A page mock that leaves the static methods alone.
 *
 * createMock() replaces static methods with stubs that throw when called, and
 * the content URL generator calls PageModel::getPk() statically since Contao
 * 5.7.19. Every instance method is still mocked, so nothing touches the
 * framework or the database.
 */
trait MocksPageModel
{
    /**
     * @return PageModel&MockObject
     */
    private function pageModelMock(): PageModel
    {
        $methods = [];

        foreach ((new \ReflectionClass(PageModel::class))->getMethods() as $method) {
            if (!$method->isStatic() && !$method->isConstructor() && !$method->isFinal() && !$method->isPrivate()) {
                $methods[] = $method->getName();
            }
        }

        return $this->getMockBuilder(PageModel::class)
            ->disableOriginalConstructor()
            ->disableOriginalClone()
            ->onlyMethods($methods)
            ->getMock()
        ;
    }
}
