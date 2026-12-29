<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Controller\Backend;

use Contao\BackendUser;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DataContainer;
use Contao\Message;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationInterface;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationSourceInterface;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\OrderEmailCorrection;

/**
 * "E-Mail berichtigen" at an order.
 *
 * The shape of PaymentDeferralBackendController: GET renders a small form
 * inside the back end frame, POST acts and redirects back. Beside the update
 * permission on the order it asks for the field itself: the address is an
 * excluded field, and who may not edit it in the mask may not do so here.
 *
 * The confirmation goes out on request, after the correction has been
 * stored. A mail that fails leaves the correction in place and says so — the
 * operator sends it again with "Bestätigung erneut senden".
 *
 * Public, because Backend::getBackendModule() fetches it through
 * System::importStatic(), which only finds public services.
 */
#[Autoconfigure(public: true)]
final class OrderEmailBackendController
{
    public const TEMPLATE = '@Contao/backend/consho_order_email.html.twig';

    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
        private readonly ContaoFramework $framework,
        private readonly RequestStack $requests,
        private readonly Environment $twig,
        private readonly OrderEmailCorrection $correction,
        private readonly OrderConfirmationInterface $confirmations,
        private readonly OrderConfirmationSourceInterface $source,
        private readonly OrderPageLink $links,
    ) {
    }

    public function __invoke(DataContainer $dc): string
    {
        $id = 'tl_consho_order' === $dc->table ? (int) $dc->id : 0;
        $row = $id > 0 ? $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$id]) : false;

        if (false === $row) {
            throw new NotFoundHttpException();
        }

        if (
            !$this->security->isGranted(ContaoCorePermissions::DC_PREFIX.'tl_consho_order', new UpdateAction('tl_consho_order', $row))
            || !$this->security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_consho_order::email')
        ) {
            throw new AccessDeniedHttpException();
        }

        $request = $this->requests->getCurrentRequest();
        $lang = $GLOBALS['TL_LANG']['tl_consho_order'] ?? [];

        if (null !== $request && $request->isMethod('POST')) {
            $user = $this->security->getUser();
            $refused = $this->correction->correct(
                $id,
                $request->request->getString('consho_email'),
                $request->request->getString('consho_reason'),
                time(),
                $user instanceof BackendUser ? (string) $user->username : '',
                $user instanceof BackendUser ? (int) $user->id : 0,
            );
            $message = $this->framework->getAdapter(Message::class);

            null === $refused
                ? $this->report($message, $id, $request->request->getBoolean('consho_send'), $lang)
                : $message->addError((string) ($lang['emailRefused'][$refused] ?? $refused));

            throw new RedirectResponseException($request->getUri());
        }

        Headline::name('tl_consho_order', 'correctEmail', (string) $row['orderNumber']);

        return $this->twig->render(self::TEMPLATE, [
            'messages' => (string) $this->framework->getAdapter(Message::class)->generate(),
            'number' => (string) $row['orderNumber'],
            'correctable' => $this->correction->isCorrectable($row),
            'current' => (string) $row['email'],
            // Only those that can still pay; `validUntil` is the midnight their last day begins.
            'vouchers' => false !== $this->connection->fetchOne(
                'SELECT 1 FROM tl_consho_voucher WHERE orderId = ? AND blocked = 0 AND balance > 0 AND (validUntil IS NULL OR validUntil >= ?) LIMIT 1',
                [$id, strtotime('today')],
            ),
            'action' => null === $request ? '' : $request->getUri(),
            'back' => $this->framework->getAdapter(System::class)->getReferer(),
            'lang' => $lang,
        ]);
    }

    /**
     * What happened, with the confirmation sent first where it was asked for.
     *
     * @param array<string, mixed> $lang
     */
    private function report(mixed $message, int $id, bool $send, array $lang): void
    {
        // Read again: the mail and the message name the corrected address.
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$id]) ?: [];
        $number = StringUtil::specialchars((string) ($row['orderNumber'] ?? ''));
        $email = StringUtil::specialchars((string) ($row['email'] ?? ''));

        $message->addConfirmation(\sprintf((string) ($lang['emailDone'] ?? '%s: %s'), $number, $email));

        if (!$send) {
            return;
        }

        $rootId = $this->source->rootOf((int) ($row['shop'] ?? 0), (string) ($row['language'] ?? ''));
        $viewUrl = null === $rootId ? null : $this->links->forMail($row);

        if (null === $rootId || null === $viewUrl) {
            $message->addError(\sprintf((string) ($lang['resendNoOrderPage'] ?? '%s'), $number));
        } elseif ($this->confirmations->send($id, $rootId, $viewUrl, time(), false)) {
            $message->addConfirmation(\sprintf((string) ($lang['resendSent'] ?? '%s %s'), $number, $email));
        } else {
            $message->addError(\sprintf((string) ($lang['resendFailed'] ?? '%s'), $number));
        }
    }
}
