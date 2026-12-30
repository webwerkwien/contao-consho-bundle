<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\Versions;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Intl\Countries;
use Webwerkwien\ContaoConshoBundle\Address\OutsideText;
use Webwerkwien\ContaoConshoBundle\Change\OutsideVersion;
use Webwerkwien\ContaoConshoBundle\Order\Read\OrderReader;

/**
 * A customer account as another system reads and maintains it (block RA).
 *
 * Only accounts with an order in the shop: an account belongs to the whole
 * installation, and a system connected to one shop has no business with the
 * customers of another. Orders already placed keep what they were placed with.
 */
class ExternalMember
{
    /** What can be written, by its path in the answer => [column, length]. */
    public const FIELDS = [
        'phone' => ['phone', 64],
        'billing.company' => ['company', 255],
        'billing.firstname' => ['firstname', 255],
        'billing.lastname' => ['lastname', 255],
        'billing.street' => ['street', 255],
        'billing.postal' => ['postal', 32],
        'billing.city' => ['city', 255],
        'billing.state' => ['state', 64],
        'billing.country' => ['country', 2],
        'shipping.company' => ['consho_shippingCompany', 255],
        'shipping.firstname' => ['consho_shippingFirstname', 255],
        'shipping.lastname' => ['consho_shippingLastname', 255],
        'shipping.street' => ['consho_shippingStreet', 255],
        'shipping.postal' => ['consho_shippingPostal', 32],
        'shipping.city' => ['consho_shippingCity', 255],
        'shipping.state' => ['consho_shippingState', 64],
        'shipping.country' => ['consho_shippingCountry', 2],
    ];

    /** Contao's registration asks for them. */
    private const REQUIRED = ['billing.firstname', 'billing.lastname'];

    public function __construct(
        private readonly Connection $connection,
        private readonly MemberEmailUpdate $emails,
        private readonly MemberVatIdUpdate $vatIds,
        private readonly OutsideVersion|null $versions = null,
    ) {
    }

    /**
     * @param list<int> $shopIds
     *
     * @return array<string, mixed>|null null: no account, or none with an order in one of these shops
     */
    public function read(array $shopIds, int $memberId): array|null
    {
        $row = $this->row($shopIds, $memberId);

        if (null === $row) {
            return null;
        }

        $member = [
            'id' => $memberId,
            'email' => OrderReader::text($row['email']),
            'vatId' => OrderReader::text($row['consho_vatId']),
            // The result of the shop's own check, never settable from outside.
            'vatIdStatus' => (string) $row['consho_vatIdStatus'] ?: null,
            'vatIdCheckedAt' => OrderReader::moment($row['consho_vatIdCheckedAt']),
        ];

        foreach (self::FIELDS as $path => [$column]) {
            $value = OrderReader::text($row[$column]);

            if (str_contains($path, '.')) {
                [$address, $field] = explode('.', $path);
                $member[$address][$field] = 'country' === $field ? strtoupper($value) : $value;
            } else {
                $member[$path] = $value;
            }
        }

        return $member;
    }

    /**
     * The e-mail address has to be the caller's to change: whoever changes it
     * can get into the account (MemberEmailUpdate).
     *
     * Not inside a transaction: a new VAT ID is checked with VIES.
     *
     * @param list<int>             $shopIds
     * @param array<string, string> $fields  by the paths of FIELDS; '' empties one
     * @param string|null           $email   null: not to be changed
     * @param string|null           $vatId   null: not to be changed; '' removes it
     * @param string                $by      who, for the version
     *
     * @throws ExternalMemberRefused nothing was written
     *
     * @return bool false: no account with an order in one of these shops
     */
    public function change(array $shopIds, int $memberId, array $fields, string|null $email, string|null $vatId, string $by, int $now): bool
    {
        $row = $this->row($shopIds, $memberId);

        if (null === $row) {
            return false;
        }

        $fields = array_map(trim(...), $fields);
        $refusals = self::refusals($fields);

        if (null !== $vatId && !MemberVatIdUpdate::isStorable($vatId)) {
            $refusals['vatId'] = 'invalidVatId';
        }

        $columns = [];

        foreach ([] === $refusals ? $fields : [] as $path => $value) {
            $value = str_ends_with($path, '.country') ? strtoupper($value) : $value;

            if ($value !== (string) $row[self::FIELDS[$path][0]]) {
                $columns[self::FIELDS[$path][0]] = $value;
            }
        }

        $newVatId = null !== $vatId && MemberVatId::normalize($vatId) !== (string) $row['consho_vatId'] ? $vatId : null;
        $newEmail = null !== $email && trim($email) !== trim((string) $row['email']) ? $email : null;

        if ([] === $refusals && [] === $columns && null === $newVatId && null === $newEmail) {
            // The call before may have been interrupted between storing the VAT
            // ID and its check. A check that still holds is not repeated.
            if (null !== $vatId) {
                $this->vatIds->update($memberId, $this->requester($shopIds, $memberId), $now);
            }

            return true;
        }

        if ([] !== $refusals) {
            throw new ExternalMemberRefused($refusals);
        }

        // Where the address is refused, nothing else is written either.
        $version = $this->connection->transactional(function () use ($memberId, $columns, $newEmail, $by, $now): Versions|null {
            $version = $this->versions?->before('tl_member', $memberId, 'member', $by);

            if ([] !== $columns) {
                $this->connection->update('tl_member', $columns + ['tstamp' => $now], ['id' => $memberId]);
            }

            if (null !== $newEmail) {
                match ($this->emails->update($memberId, $newEmail, $now)) {
                    MemberEmailResult::Invalid => throw new ExternalMemberRefused(['email' => 'invalidEmail']),
                    MemberEmailResult::Taken => throw new ExternalMemberRefused(['email' => 'emailTaken']),
                    default => null,
                };
            }

            return $version;
        });

        if (null !== $newVatId) {
            $this->vatIds->change($memberId, $newVatId, $this->requester($shopIds, $memberId), $now);
        }

        $version?->create();

        return true;
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private static function refusals(array $fields): array
    {
        $refusals = [];

        foreach ($fields as $path => $value) {
            $refusal = match (true) {
                '' === $value && \in_array($path, self::REQUIRED, true) => 'required',
                str_ends_with($path, '.country') => '' === $value || Countries::exists(strtoupper($value)) ? null : 'invalidCountry',
                default => OutsideText::isValid($value, self::FIELDS[$path][1]) ? null : 'invalidText',
            };

            if (null !== $refusal) {
                $refusals[$path] = $refusal;
            }
        }

        return $refusals;
    }

    /**
     * @param list<int> $shopIds
     *
     * @return array<string, mixed>|null
     */
    private function row(array $shopIds, int $memberId): array|null
    {
        return $this->connection->fetchAssociative(
            'SELECT m.* FROM tl_member m WHERE m.id = ? AND EXISTS (SELECT 1 FROM tl_consho_order o WHERE o.member = m.id AND o.shop IN (?))',
            [$memberId, $shopIds],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER],
        ) ?: null;
    }

    /**
     * The VAT ID the check is asked with: the one of the shop this customer ordered from last.
     * By date: an order imported from a previous shop has a high id and an old date.
     *
     * @param list<int> $shopIds
     */
    private function requester(array $shopIds, int $memberId): string
    {
        return $this->vatIds->requesterForShop((int) $this->connection->fetchOne(
            'SELECT shop FROM tl_consho_order WHERE member = ? AND shop IN (?) ORDER BY createdAt DESC, id DESC LIMIT 1',
            [$memberId, $shopIds],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER],
        ));
    }
}
