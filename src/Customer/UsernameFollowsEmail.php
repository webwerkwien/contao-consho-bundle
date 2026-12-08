<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\DataContainer;
use Contao\FrontendUser;
use Contao\Module;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A customer who changes their e-mail address in "Persönliche Daten" signs in
 * with the new one from then on (Nachlese KK-6).
 *
 * Registration and accounts from an order use the address as username
 * (RegistrationUsername, AccountFromOrder), and Contao signs members in by
 * username. Without this, the old address would stay the login after the
 * change — one the customer may no longer even have.
 *
 * Only where the username still IS the old address: a username the customer
 * chose stays. Where the new address cannot be a username (too long, another
 * account's username), the old login stays and the log says why. Only the
 * member's own change in the front end: in the back end the operator sees
 * both fields and decides.
 *
 * Two steps, because the hook after saving no longer knows the old address:
 * the field's save callback runs while the member still carries it, and
 * remembers the change; the hook, which only runs when the whole form was
 * saved, carries it out. The signed-in user gets the new username too, as
 * Contao does when the username field itself is changed: the session refreshes
 * the user by it on the next request. The module's user is the token's user
 * (FrontendUser::getInstance() returns it), so setting it there is enough.
 *
 * A remembered change whose form then fails never reaches the hook. It is
 * dropped when the same member's address is checked again without a change,
 * and with every reset of the container (long-running workers), so it cannot
 * be carried out by a later request.
 */
final class UsernameFollowsEmail implements ResetInterface
{
    /** @var array<int, string> member ID => new address */
    private array $pending = [];

    public function __construct(
        private readonly RegistrationUsername $usernames,
        private readonly RequestStack $requestStack,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Contao calls this callback from three places with different second
     * arguments: the back end passes the DataContainer, "Persönliche Daten"
     * (ModulePersonalData) the FrontendUser, and the registration
     * (ModuleRegistration) null.
     */
    #[AsCallback(table: 'tl_member', target: 'fields.email.save')]
    public function remember(mixed $value, DataContainer|FrontendUser|null $dc = null): mixed
    {
        if (!$dc instanceof FrontendUser || !\is_string($value)) {
            return $value;
        }

        $old = trim((string) $dc->email);
        $new = trim($value);

        if ('' !== $old && '' !== $new && $new !== $old && 0 === strcasecmp(trim((string) $dc->username), $old)) {
            $this->pending[(int) $dc->id] = $new;
        } else {
            unset($this->pending[(int) $dc->id]);
        }

        return $value;
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[AsHook('updatePersonalData')]
    public function apply(FrontendUser $user, array $data, Module $module): void
    {
        $id = (int) $user->id;
        $email = $this->pending[$id] ?? null;
        unset($this->pending[$id]);

        // Saved as remembered? Another callback may have changed the value on the way.
        if (null === $email || trim((string) $user->email) !== $email) {
            return;
        }

        $reason = $this->usernames->assign($id, $email);

        if (null !== $reason) {
            $this->logger->warning(\sprintf('The username of member %d stays the old e-mail address: %s', $id, $reason));

            return;
        }

        $user->username = $email;

        $session = $this->requestStack->getCurrentRequest()?->hasSession() ? $this->requestStack->getSession() : null;
        $session?->migrate();
    }
}
