<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\Module;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Gives a newly registered account the e-mail address as username when the
 * form did not ask for one (Nachlese KK-3).
 *
 * Contao's registration module does not require the username field. Left out
 * of the module's fields, the member is saved with an empty username — and
 * Contao signs members in by username only, so nobody can log into that
 * account. Accounts created from an order already use the address as username
 * (K1-4, AccountFromOrder); this makes registration the same.
 *
 * Every registration, not only with "activate accounts at once": an account
 * without a username is of no use anywhere. A username the customer chose
 * stays. The address stays out where it cannot be a username — longer than
 * the column, or already the username of another account — and the log says
 * why; the account then has to be completed in the back end.
 *
 * Runs in `createNewUser`, after Contao saved the member and before it creates
 * the initial version, so the version shows the username (see
 * RegistrationActivation).
 */
final class RegistrationUsername
{
    /** `tl_member.username` is a varchar(64). */
    private const USERNAME_LENGTH = 64;

    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    #[AsHook('createNewUser')]
    public function __invoke(int|string $id, array $data, Module $module): void
    {
        $id = (int) $id;
        $member = $this->connection->fetchAssociative('SELECT username, email FROM tl_member WHERE id = ?', [$id]);

        if (false === $member || '' !== trim((string) $member['username'])) {
            return;
        }

        $email = trim((string) $member['email']);

        if ('' === $email) {
            return;
        }

        if (mb_strlen($email) > self::USERNAME_LENGTH) {
            $this->warn($id, 'its e-mail address is longer than a username may be ('.self::USERNAME_LENGTH.' characters).');

            return;
        }

        $taken = $this->connection->fetchOne(
            'SELECT id FROM tl_member WHERE LOWER(username) = LOWER(?) AND id <> ?',
            [$email, $id],
        );

        if (false !== $taken) {
            $this->warn($id, 'its e-mail address is the username of another account.');

            return;
        }

        try {
            $this->connection->update('tl_member', ['username' => $email], ['id' => $id]);
        } catch (UniqueConstraintViolationException) {
            // Another registration took the address as username in between.
            $this->warn($id, 'its e-mail address is the username of another account.');
        }
    }

    private function warn(int $id, string $reason): void
    {
        $this->logger->warning(\sprintf('No username was set for the newly registered member %d: %s', $id, $reason));
    }
}
