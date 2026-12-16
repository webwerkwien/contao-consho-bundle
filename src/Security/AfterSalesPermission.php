<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Security;

use Symfony\Bundle\SecurityBundle\Security;

/**
 * The permission "After-sales" (block Rechte, RM1).
 *
 * One checkbox in the field `consho_permissions` of users and user groups,
 * registered in TL_PERMISSIONS, so Contao's own `contao_user.` voter answers it
 * and administrators always pass. It covers everything that changes money,
 * withdrawals, complaints or a subscription contract after the purchase:
 * refunds on every path, withdrawals, complaints, lowering a voucher balance,
 * cancelling and pausing subscriptions. Reading stays free.
 *
 * Every check asks this class, not the attribute, so a second value in the
 * same field (e.g. money apart from customer service) touches one place.
 */
final class AfterSalesPermission
{
    public const FIELD = 'consho_permissions';

    public const AFTER_SALES = 'aftersales';

    public const ATTRIBUTE = 'contao_user.'.self::FIELD;

    public function __construct(private readonly Security $security)
    {
    }

    public function isGranted(): bool
    {
        return $this->security->isGranted(self::ATTRIBUTE, self::AFTER_SALES);
    }
}
