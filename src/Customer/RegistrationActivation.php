<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\Module;
use Contao\PageModel;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Opens a new account at once and puts it into the shop's customer group
 * (Nachlese, KA1 and KA3) — when the registration module says so
 * (`consho_activateAtOnce`).
 *
 * In Contao's `createNewUser` hook, not in a registration of our own: Contao
 * stays the way in, with its form, its captcha, its admin notification. The
 * hook runs after the member was saved disabled and BEFORE Contao creates the
 * initial version (ModuleRegistration.php, createNewUser), so the version shows
 * the account as it really starts. Nothing saves the member after the hook —
 * which is why a plain UPDATE here is not undone.
 *
 * The group is ADDED to `reg_groups`, never instead of them: the operator may
 * hand out a newsletter group or a group of their own on the same form. Which
 * customer group is the one of the shop whose start point carries the page —
 * a multi-shop installation registers into the shop the visitor is in. No shop
 * there, no group; the account is opened all the same, since the switch said
 * so.
 *
 * Signing the customer in is RegistrationLogin's, after this hook
 * (Nachlese KK-5; KA4 had left it out).
 */
final class RegistrationActivation
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RequestStack $requests,
        // The operator notice the module may ask for. Optional for the tests
        // and for the callers that only use activate().
        private readonly RegistrationMail|null $mails = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    /*
     * Below RegistrationUsername (default priority): the confirmation to the
     * customer names the username, which that hook sets. Above
     * RegistrationLogin (-32), which needs the account opened.
     */
    #[AsHook('createNewUser', priority: -16)]
    public function __invoke(int|string $id, array $data, Module $module): void
    {
        // From the row: the field is Consho's own and not declared on Contao's Module.
        if (empty($module->getModel()->row()['consho_activateAtOnce'])) {
            return;
        }

        $rootId = $this->currentRootId();
        $this->activate((int) $id, $data, $rootId);

        /*
         * Contao's notice to the administrator follows this hook. It would
         * list the form data as submitted — "disabled", without the customer
         * group just added — and pass a stranger's data on unasked. Muted
         * for this request: the page reloads right after the registration.
         * The registration is still logged.
         */
        unset($GLOBALS['TL_ADMIN_EMAIL']);

        // The customer always hears of the account (RegistrationMail).
        $this->mails?->toCustomer((int) $id, $rootId);

        if (!empty($module->getModel()->row()['consho_notifyOperator'])) {
            $this->mails?->toOperator((int) $id, $rootId);
        }
    }

    /**
     * @param array<string, mixed> $data the member as Contao stored it, `groups` serialised or as an array
     */
    public function activate(int $memberId, array $data, int $rootId): void
    {
        /*
         * The form's groups AND those already stored: another listener on the
         * same hook may have added one before this runs (the net price group
         * for a verified VAT ID, MemberVatIdListener). Taken from the form data
         * alone, the UPDATE below would quietly remove it again.
         */
        $stored = $this->connection->fetchOne(
            \sprintf('SELECT %s FROM tl_member WHERE id = ?', $this->connection->quoteIdentifier('groups')),
            [$memberId],
        );

        $groups = array_values(array_unique(array_map('intval', [
            ...StringUtil::deserialize($data['groups'] ?? null, true),
            ...StringUtil::deserialize(false === $stored ? null : $stored, true),
        ])));
        $customerGroup = $this->customerGroupOf($rootId);

        if ($customerGroup > 0 && !\in_array($customerGroup, $groups, true)) {
            $groups[] = $customerGroup;
        }

        $groups = array_values(array_filter($groups, static fn (int $group): bool => $group > 0));

        $this->connection->update(
            'tl_member',
            [
                'disable' => 0,
                // Contao stores the ids as strings ("checkboxWizard"); keep its shape.
                $this->connection->quoteIdentifier('groups') => [] === $groups ? null : serialize(array_map('strval', $groups)),
            ],
            ['id' => $memberId],
        );
    }

    private function customerGroupOf(int $rootId): int
    {
        if ($rootId < 1) {
            return 0;
        }

        return (int) $this->connection->fetchOne(
            'SELECT s.customerGroup FROM tl_page r JOIN tl_consho_shop s ON s.id = r.consho_shop WHERE r.id = ?',
            [$rootId],
        );
    }

    /**
     * The front end has walked the tree already (`rootId` is filled by the
     * time a module renders), so no loadDetails() here — see ShopResolver.
     */
    public function currentRootId(): int
    {
        $page = $this->requests->getCurrentRequest()?->attributes->get('pageModel');

        if (!$page instanceof PageModel) {
            return 0;
        }

        return 'root' === $page->type ? (int) $page->id : (int) $page->rootId;
    }
}
