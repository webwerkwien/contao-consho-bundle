<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Security;

use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\CreateAction;
use Contao\CoreBundle\Security\DataContainer\DeleteAction;
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\CoreBundle\Security\Voter\DataContainer\AbstractDataContainerVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

/**
 * Recording a complaint and its items in the mask is after-sales work (block
 * Rechte, RM1): creating, editing and deleting a complaint or one of its
 * items needs the permission "After-sales". Reading stays free. Contao then
 * hides "new" and disables edit and delete in the lists by itself.
 */
final class ComplaintAfterSalesVoter extends AbstractDataContainerVoter
{
    private const TABLES = ['tl_consho_complaint', 'tl_consho_complaint_item'];

    public function __construct(private readonly AccessDecisionManagerInterface $accessDecisionManager)
    {
    }

    public function supportsAttribute(string $attribute): bool
    {
        foreach (self::TABLES as $table) {
            if (ContaoCorePermissions::DC_PREFIX.$table === $attribute) {
                return true;
            }
        }

        return false;
    }

    public function supportsType(string $subjectType): bool
    {
        return \in_array($subjectType, [CreateAction::class, UpdateAction::class, DeleteAction::class], true);
    }

    protected function getTable(): string
    {
        return 'tl_consho_complaint';
    }

    protected function hasAccess(TokenInterface $token, CreateAction|DeleteAction|ReadAction|UpdateAction $action): bool
    {
        return $action instanceof ReadAction
            || $this->accessDecisionManager->decide($token, [AfterSalesPermission::ATTRIBUTE], AfterSalesPermission::AFTER_SALES);
    }
}
