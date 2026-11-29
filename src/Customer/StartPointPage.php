<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Doctrine\DBAL\Connection;

/**
 * A page a start point names for visitors who are not signed in — the "Lost
 * password" page (K1-2), the login page — if such a visitor can open it:
 * below that very start point, every page on the way published and in its
 * start/stop window, none of them protected.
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

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return int|null the page ID, or null if unset or not reachable
     */
    public function reachable(int $rootId, string $field): int|null
    {
        if (!\in_array($field, self::FIELDS, true)) {
            throw new \InvalidArgumentException(\sprintf('Not a start point page field: %s', $field));
        }

        if ($rootId < 1) {
            return null;
        }

        $pageId = (int) $this->connection->fetchOne(\sprintf("SELECT %s FROM tl_page WHERE id = ? AND type IN ('root', 'rootfallback')", $field), [$rootId]);

        if ($pageId < 1) {
            return null;
        }

        // The full minute, the way Contao compares start/stop.
        $now = intdiv(time(), 60) * 60;

        for ($id = $pageId, $steps = 0; $steps < 100; ++$steps) {
            $page = $this->connection->fetchAssociative('SELECT id, pid, published, protected, start, stop FROM tl_page WHERE id = ?', [$id]);

            if (false === $page || empty($page['published']) || !empty($page['protected'])
                || ('' !== (string) $page['start'] && (int) $page['start'] > $now)
                || ('' !== (string) $page['stop'] && (int) $page['stop'] <= $now)) {
                return null;
            }

            if ((int) $page['id'] === $rootId) {
                return $pageId;
            }

            $id = (int) $page['pid'];

            if ($id < 1) {
                return null;
            }
        }

        return null;
    }
}
