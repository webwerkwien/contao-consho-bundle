<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\Module;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Signs a newly registered customer in at once (Nachlese KK-5) — where the
 * registration module opens the account at once (`consho_activateAtOnce`).
 *
 * Without it the customer registered, landed on the next page as a guest and
 * had to log in with what they had just typed: one more hurdle between the
 * basket and the purchase. Where the account waits for an e-mail
 * confirmation or for the operator, there is nothing to sign into, and
 * nothing happens.
 *
 * Through Symfony's `Security::login()` on Contao's front end firewall, with
 * Contao's own login authenticator — so it is a login like any other: the
 * user checker runs (disabled, login not allowed, start/stop), the session
 * gets a new ID, and LoginSuccessEvent takes a guest basket over
 * (CartTakeoverListener). Contao then goes on to the module's redirect page
 * as after every registration.
 *
 * Last of the `createNewUser` hooks of this bundle (priority -32): it needs
 * the account opened (RegistrationActivation) and a username to load the
 * user by (RegistrationUsername). Contao's success handler then saves the
 * member (last and current login) — loaded after both hooks, so it writes
 * back what they set. A module that does not allow logging in at all
 * (`login` empty) is left alone. Whatever else stops the login stops only the
 * login — the account exists, the customer can still sign in by hand — and
 * the log says why.
 *
 * Contao's success handler takes its redirect target from the form field
 * `_target_path` and throws without it — after the token is set, but before
 * LoginSuccessEvent: the customer would look signed in, yet keep the old
 * session ID and lose the guest basket. The registration form has no such
 * field, so the current address goes in for the duration of the login. Its
 * redirect is never sent: the registration module redirects on its own.
 *
 * What a programmatic login skips, and why that is right here: no password is
 * checked, so throttling has nothing to count; the account is seconds old, so
 * there is no second factor and no passkey to ask for; "stay logged in" is
 * not set, as nobody ticked it.
 */
final class RegistrationLogin
{
    /** Contao's form login on the front end firewall (`contao_login` in security.yaml). */
    public const AUTHENTICATOR = 'contao.security.login_authenticator.contao_frontend';

    public const FIREWALL = 'contao_frontend';

    /** The form field Contao's success handler reads the redirect target from (base64). */
    private const TARGET_PATH = '_target_path';

    /**
     * @param UserProviderInterface<\Contao\FrontendUser> $users
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
        #[Autowire(service: 'contao.security.frontend_user_provider')]
        private readonly UserProviderInterface $users,
        private readonly RequestStack $requestStack,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    #[AsHook('createNewUser', priority: -32)]
    public function __invoke(int|string $id, array $data, Module $module): void
    {
        // From the row: the field is Consho's own and not declared on Contao's Module.
        if (empty($module->getModel()->row()['consho_activateAtOnce'])) {
            return;
        }

        $id = (int) $id;
        $member = $this->connection->fetchAssociative('SELECT username, login FROM tl_member WHERE id = ?', [$id]);

        // Contao copies "allow login" from the module (reg_allowLogin).
        if (false === $member || empty($member['login'])) {
            return;
        }

        $username = \is_scalar($member['username']) ? trim((string) $member['username']) : '';

        if ('' === $username) {
            // RegistrationUsername has said why already.
            return;
        }

        $request = $this->requestStack->getCurrentRequest();
        $targetPathAdded = null !== $request && !$request->request->has(self::TARGET_PATH);

        if ($targetPathAdded) {
            $request->request->set(self::TARGET_PATH, base64_encode($request->getUri()));
        }

        try {
            $this->security->login($this->users->loadUserByIdentifier($username), self::AUTHENTICATOR, self::FIREWALL);
        } catch (AuthenticationException $exception) {
            // Contao's user checker: start/stop, disabled.
            $this->logger->warning(\sprintf('Member ID %d registered but was not signed in: %s', $id, $exception->getMessage()));
        } catch (\Throwable $exception) {
            // Wiring or anything else: the registration itself has succeeded and must not turn into an error page.
            $this->logger->error(\sprintf(
                'Member ID %d registered but signing in failed (%s): %s',
                $id,
                $exception::class,
                $exception->getMessage(),
            ));
        } finally {
            if ($targetPathAdded) {
                $request->request->remove(self::TARGET_PATH);
            }
        }
    }
}
