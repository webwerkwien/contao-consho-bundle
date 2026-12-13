<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Doctrine\DBAL\Connection;

/**
 * A page a start point names for visitors who are not signed in — the "Lost
 * password" page (K1-2), the login page — if such a visitor can open it:
 * below that very start point, the page and the start point published and in
 * their start/stop window, nothing on the way protected.
 *
 * The pages in between count for protection only. Contao hands protection
 * down, but not "unpublished": its PublishedFilter asks the page and the
 * start point, and a page below an unpublished one opens as usual.
 *
 * The page to close the account is for the signed-in customer and usually
 * protected; openToMembers() asks the same, protection aside.
 *
 * One predicate for the link and for the note that says it is missing: a page
 * the note accepts is a page the shop links, and the other way round.
 *
 * Whether Contao's module sits on the page is not checked: modules sit in
 * layouts, elements and insert tags, and a guess would be wrong more often
 * than it helped (as with the registration, CustomerAccessIssueSource).
 */
final class StartPointPage
{
    /**
     * The start point fields this may read — the name goes into the query.
     */
    private const FIELDS = ['consho_passwordPage', 'consho_loginPage'];

    private const MEMBER_FIELDS = ['consho_closeAccountPage'];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return int|null the page ID, or null if unset or not reachable
     */
    public function reachable(int $rootId, string $field): int|null
    {
        $pageId = $this->pageOf($rootId, $field, self::FIELDS);

        return $pageId > 0 && $this->pathOpen($pageId, $rootId) ? $pageId : null;
    }

    /**
     * A page for signed-in customers: it and its start point published and in
     * their window. Protected is fine, and so is a page below another start
     * point — it is judged by that one. Whether the customer's groups may open
     * it is not asked, only whether anybody can.
     *
     * @return int|null the page ID, or null if unset or not reachable
     */
    public function openToMembers(int $rootId, string $field): int|null
    {
        $pageId = $this->pageOf($rootId, $field, self::MEMBER_FIELDS);

        return $pageId > 0 && $this->pathOpen($pageId, null) ? $pageId : null;
    }

    /**
     * @param list<string> $allowed
     */
    private function pageOf(int $rootId, string $field, array $allowed): int
    {
        if (!\in_array($field, $allowed, true)) {
            throw new \InvalidArgumentException(\sprintf('Not a start point page field: %s', $field));
        }

        return $rootId < 1 ? 0 : (int) $this->connection->fetchOne(\sprintf("SELECT %s FROM tl_page WHERE id = ? AND type IN ('root', 'rootfallback')", $field), [$rootId]);
    }

    /**
     * @param int|null $rootId the start point the way has to end at, for a page
     *                         guests open; null: any start point, protected or not
     */
    private function pathOpen(int $pageId, int|null $rootId): bool
    {
        // The full minute, the way Contao compares start/stop.
        $now = intdiv(time(), 60) * 60;

        for ($id = $pageId, $steps = 0; $steps < 100; ++$steps) {
            $page = $this->connection->fetchAssociative('SELECT id, pid, type, published, protected, start, stop FROM tl_page WHERE id = ?', [$id]);

            if (false === $page || (null !== $rootId && !empty($page['protected']))) {
                return false;
            }

            $isStartPoint = (int) $page['id'] === $rootId || (null === $rootId && \in_array($page['type'], ['root', 'rootfallback'], true));

            // Only these two, as Contao's PublishedFilter; not the pages between.
            if (($isStartPoint || $id === $pageId) && (empty($page['published'])
                || ('' !== (string) $page['start'] && (int) $page['start'] > $now)
                || ('' !== (string) $page['stop'] && (int) $page['stop'] <= $now))) {
                return false;
            }

            if ($isStartPoint) {
                return true;
            }

            $id = (int) $page['pid'];

            if ($id < 1) {
                return false;
            }
        }

        return false;
    }
}
