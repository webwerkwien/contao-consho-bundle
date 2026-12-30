<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Security\InsertTagGuard;

/**
 * A changed e-mail address of a customer account, reported by another system
 * (block RA) — with the consequences "Persönliche Daten" has:
 *
 *  - valid, and of no other account (Contao's `rgxp` and `unique`);
 *  - where the address was the username, the new one becomes it
 *    (RegistrationUsername); a username the customer chose stays;
 *  - the confirmation of the address was given for the old one. Nothing to do:
 *    it names the address it is for (`consho_confirmedEmail`), so guest orders
 *    under the new address show only once that is confirmed.
 *
 * Orders already placed keep the address they were placed with
 * (OrderEmailCorrection).
 *
 * Whoever can change the address can get into the account through "Lost
 * password". The caller asks for a permission of its own.
 */
class MemberEmailUpdate
{
    private const LENGTH = 255;

    public function __construct(
        private readonly Connection $connection,
        private readonly RegistrationUsername $usernames,
    ) {
    }

    /**
     * @return MemberEmailResult what came of it; anything but Changed and
     *                           UsernameKept left the account as it was
     */
    public function update(int $memberId, string $email, int $now): MemberEmailResult
    {
        $email = trim($email);

        // `{{…}}` is a valid local part to PHP, and Contao would run it.
        if (mb_strlen($email) > self::LENGTH || false === filter_var($email, \FILTER_VALIDATE_EMAIL) || InsertTagGuard::contains($email)) {
            return MemberEmailResult::Invalid;
        }

        return $this->connection->transactional(function () use ($memberId, $email, $now): MemberEmailResult {
            $member = $this->connection->fetchAssociative('SELECT username, email FROM tl_member WHERE id = ?', [$memberId]);

            if (false === $member) {
                return MemberEmailResult::UnknownMember;
            }

            $old = trim((string) $member['email']);

            if ($old === $email) {
                return MemberEmailResult::Unchanged;
            }

            if (false !== $this->connection->fetchOne('SELECT id FROM tl_member WHERE LOWER(email) = LOWER(?) AND id <> ?', [$email, $memberId])) {
                return MemberEmailResult::Taken;
            }

            $this->connection->update('tl_member', ['email' => $email, 'tstamp' => $now], ['id' => $memberId]);

            return RegistrationUsername::isAddress((string) $member['username'], $old) && null !== $this->usernames->assign($memberId, $email)
                ? MemberEmailResult::UsernameKept
                : MemberEmailResult::Changed;
        });
    }
}
