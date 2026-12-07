<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\Template;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Labels the login field "E-mail address" instead of "Username" on the pages
 * of a shop (Nachlese KK-3).
 *
 * Customer accounts in a shop sign in with their e-mail address: Consho puts
 * it in as username, at registration (RegistrationUsername) and for accounts
 * from an order (K1-4). Contao's login module still says "Username", taken
 * from `MSC.username` — and that label is shared with the back end login,
 * where users do have usernames. So the label is not changed in a language
 * file but on the module's template, and only below a start point that
 * carries a shop; other sites of the installation keep Contao's label.
 *
 * Contao's "Login" content element reads `MSC.username` in its Twig template
 * and does not pass this hook; it keeps "Username".
 */
final class ShopLoginLabel
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RegistrationActivation $pages,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[AsHook('parseTemplate')]
    public function __invoke(Template $template): void
    {
        $label = $this->labelFor((string) $template->getName());

        if (null !== $label) {
            // ModuleLogin filled `username` from MSC.username before parsing.
            $template->setData(['username' => $label] + $template->getData());
        }
    }

    /**
     * The label for the login field, or null where Contao's stays: another
     * template, or a page outside a shop.
     */
    public function labelFor(string $templateName): string|null
    {
        // mod_login and its variants (mod_login_*) — not the back end's be_login.
        if ('mod_login' !== $templateName && !str_starts_with($templateName, 'mod_login_')) {
            return null;
        }

        $root = $this->pages->currentRootId();

        if ($root < 1 || (int) $this->connection->fetchOne('SELECT consho_shop FROM tl_page WHERE id = ?', [$root]) < 1) {
            return null;
        }

        return $this->translator->trans('CONSHO.login.username', [], 'contao_default');
    }
}
