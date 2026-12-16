<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Security;

use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\CreateAction;
use Contao\CoreBundle\Security\DataContainer\DeleteAction;
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;
use Webwerkwien\ContaoConshoBundle\Security\ComplaintAfterSalesVoter;

/**
 * Block Rechte, RM1: complaints and their items are recorded only with the
 * permission "After-sales"; reading them is free, other tables untouched.
 */
final class ComplaintAfterSalesVoterTest extends TestCase
{
    public function testOhneRechtKeinAnlegenBearbeitenLoeschen(): void
    {
        $voter = $this->voter(false);

        foreach (['tl_consho_complaint', 'tl_consho_complaint_item'] as $table) {
            foreach ([new CreateAction($table, ['pid' => 1]), new UpdateAction($table, ['id' => 2, 'pid' => 1]), new DeleteAction($table, ['id' => 2, 'pid' => 1])] as $action) {
                self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($voter, $table, $action), $table.' '.$action::class);
            }

            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($voter, $table, new ReadAction($table, ['id' => 2, 'pid' => 1])), $table.': lesen bleibt frei');
        }
    }

    public function testMitRechtEnthaeltErSich(): void
    {
        $voter = $this->voter(true);

        foreach (['tl_consho_complaint', 'tl_consho_complaint_item'] as $table) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($voter, $table, new UpdateAction($table, ['id' => 2, 'pid' => 1])), $table);
        }
    }

    public function testAndereTabellenBleibenUnberuehrt(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($this->voter(false), 'tl_consho_order', new UpdateAction('tl_consho_order', ['id' => 1])));
    }

    private function voter(bool $afterSales): ComplaintAfterSalesVoter
    {
        $decisions = $this->createMock(AccessDecisionManagerInterface::class);
        $decisions->method('decide')->willReturnCallback(static fn (TokenInterface $token, array $attributes, mixed $object = null): bool => [AfterSalesPermission::ATTRIBUTE] === $attributes && AfterSalesPermission::AFTER_SALES === $object && $afterSales);

        return new ComplaintAfterSalesVoter($decisions);
    }

    private function vote(ComplaintAfterSalesVoter $voter, string $table, CreateAction|DeleteAction|ReadAction|UpdateAction $action): int
    {
        return $voter->vote($this->createStub(TokenInterface::class), $action, [ContaoCorePermissions::DC_PREFIX.$table]);
    }
}
