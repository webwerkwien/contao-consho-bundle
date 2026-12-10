<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\Event\CloseAccountEvent;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\Module;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Webwerkwien\ContaoConshoBundle\Cart\ShopPageUrls;
use Webwerkwien\ContaoConshoBundle\Privacy\CustomerErasure;

/**
 * A customer closes their account with Contao's "Konto schließen" (module or
 * content element): Consho's part goes the way of an erasure request.
 *
 * Contao deletes or deactivates the member; the orders are Consho's, and
 * they are vouchers with a retention duty. So, before Contao acts, the
 * request runs for every shop the account is a customer of (CustomerErasure):
 * orders past their period anonymised, the others marked and anonymised when
 * it ends, baskets, confirmations and the Consho fields of the account gone.
 * Exactly what the operator's "Löschen" in the customer list does.
 *
 * Not while a subscription runs. Its contract is the ground for keeping the
 * account, and a deleted account could neither be billed nor cancel. The
 * customer is sent to "Meine Abos", which says why — the account stays as
 * it was, nothing is erased.
 */
final class AccountClosing
{
    public const REFUSED_NOTICE = 'closeRefused';

    /** The id of the notice in "Meine Abos" (consho_my_subscriptions.html.twig). */
    public const NOTICE_ANCHOR = 'consho-subscriptions-notice';

    public function __construct(
        private readonly Connection $connection,
        private readonly CustomerDirectory $directory,
        private readonly CustomerErasure $erasure,
        private readonly RequestStack $requests,
        // "Meine Abos" for a refusal. Optional for the tests: without, the
        // page the visitor is on.
        private readonly ShopPageUrls|null $pageUrls = null,
    ) {
    }

    #[AsHook('closeAccount')]
    public function onModule(int|string $memberId, string $mode, Module $module): void
    {
        $this->close((int) $memberId, time());
    }

    #[AsEventListener]
    public function onElement(CloseAccountEvent $event): void
    {
        $this->close((int) $event->getMember()->id, time());
    }

    /**
     * @throws RedirectResponseException where a subscription still runs
     */
    public function close(int $memberId, int $now): void
    {
        if ($memberId < 1) {
            return;
        }

        if ($this->hasRunningSubscription($memberId)) {
            throw new RedirectResponseException($this->refusedUrl(), Response::HTTP_SEE_OTHER);
        }

        foreach ($this->directory->shops() as $shop) {
            $shopId = (int) $shop['id'];
            $key = 'm:'.$memberId;

            if (null !== $this->directory->find($shopId, $key)) {
                $this->erasure->erase($shopId, $key, $now);
            }
        }
    }

    private function hasRunningSubscription(int $memberId): bool
    {
        return false !== $this->connection->fetchOne("SELECT 1 FROM tl_consho_subscription WHERE member = ? AND state <> 'ended'", [$memberId]);
    }

    /**
     * "Meine Abos" of the start point the visitor is on, with the notice;
     * without such a page the page they are on. The fragment leads to the
     * notice: on an account page the element often sits below others.
     */
    private function refusedUrl(): string
    {
        $request = $this->requests->getMainRequest();
        $page = $request?->attributes->get('pageModel');
        $rootId = $page instanceof PageModel ? ('root' === $page->type ? (int) $page->id : (int) $page->rootId) : 0;
        $pageId = $rootId > 0 ? (int) $this->connection->fetchOne('SELECT consho_subscriptionsPage FROM tl_page WHERE id = ?', [$rootId]) : 0;
        $url = $pageId > 0 ? $this->pageUrls?->ofPageId($pageId) : null;
        $url ??= null === $request ? '/' : $request->getSchemeAndHttpHost().$request->getBaseUrl().$request->getPathInfo();

        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query([MySubscriptionsFlow::NOTICE_PARAM => self::REFUSED_NOTICE]).'#'.self::NOTICE_ANCHOR;
    }
}
