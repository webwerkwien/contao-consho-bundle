<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

/**
 * Nothing was written, not even the fields that could have been.
 */
final class ExternalMemberRefused extends \RuntimeException
{
    /**
     * @param array<string, string> $refusals field (ExternalMember::FIELDS, `email`, `vatId`) => `invalidText`, `required`, `invalidCountry`, `invalidEmail`, `emailTaken`, `invalidVatId`
     */
    public function __construct(public readonly array $refusals)
    {
        parent::__construct(implode(', ', array_map(static fn (string $field, string $refusal): string => $field.': '.$refusal, array_keys($refusals), $refusals)));
    }
}
