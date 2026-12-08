<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutCalculator;

/**
 * In a shop, the member's own forms ask for the address the checkout needs
 * (Nachlese KK-6).
 *
 * Contao's member table only requires names and the e-mail address. A
 * customer could register without an address and be asked for it again at
 * the checkout, or empty it later in "Persönliche Daten". Under a website
 * root with a shop, the fields the checkout requires become mandatory in
 * every front end form on `tl_member` — registration and "Persönliche Daten"
 * alike, so the one cannot undo the other.
 *
 * Only what a form shows is affected: a module that leaves the street out
 * does not gain a mandatory field it cannot fill. Elsewhere — sites without
 * a shop, the back end, the command line — Contao's own rules stay.
 */
final class ShopAddressMandatory
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RequestStack $requests,
        private readonly ScopeMatcher $scopes,
    ) {
    }

    #[AsHook('loadDataContainer')]
    public function __invoke(string $table): void
    {
        if ('tl_member' !== $table || !$this->inShop()) {
            return;
        }

        foreach ([...CheckoutCalculator::REQUIRED_ADDRESS_FIELDS, 'email'] as $field) {
            if (isset($GLOBALS['TL_DCA']['tl_member']['fields'][$field])) {
                $GLOBALS['TL_DCA']['tl_member']['fields'][$field]['eval']['mandatory'] = true;
            }
        }
    }

    private function inShop(): bool
    {
        $request = $this->requests->getCurrentRequest();

        if (null === $request || !$this->scopes->isFrontendRequest($request)) {
            return false;
        }

        $page = $request->attributes->get('pageModel');

        if (!$page instanceof PageModel) {
            return false;
        }

        $rootId = 'root' === $page->type ? (int) $page->id : (int) $page->rootId;

        return $rootId > 0 && (int) $this->connection->fetchOne('SELECT consho_shop FROM tl_page WHERE id = ?', [$rootId]) > 0;
    }
}
