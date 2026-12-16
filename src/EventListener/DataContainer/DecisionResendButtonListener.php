<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * "Entscheidung erneut senden" (E10) only where there is one to resend: a
 * decided cancellation whose mail did not leave. Everywhere else the button
 * would offer a mail about nothing — or a second one about a decision the
 * customer already has.
 */
class DecisionResendButtonListener
{
    public function __construct(private readonly Security $security)
    {
    }

    #[AsCallback(table: 'tl_consho_cancellation', target: 'list.operations.resendDecision.button')]
    public function __invoke(DataContainerOperation $operation): void
    {
        $record = $operation->getRecord();

        // Block Rechte, RM3: resending is after-sales work; Contao has no
        // disabled variant of resend.svg, so without the permission it is
        // hidden like where nothing is to be sent.
        if (null === ($record['decidedAt'] ?? null) || null !== ($record['decisionSentAt'] ?? null) || !(new AfterSalesPermission($this->security))->isGranted()) {
            $operation->hide();
        }
    }
}
