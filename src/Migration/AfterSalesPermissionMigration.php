<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Migration;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * Grants the new permission "After-sales" to whoever could already do its
 * work before it existed (block Rechte, RM2), so an update takes no function
 * away silently; operators narrow it down afterwards.
 *
 * Before, refunds at a withdrawal or complaint needed only the right to edit
 * orders, and cancelling, pausing and lowering a voucher balance only the
 * module. So a group, or a user with own rights ("extend", "custom", not an
 * administrator), gets it if it has
 *  - the module consho_order and `tl_consho_order::update` in `cud`, or
 *  - one of the modules consho_subscription, consho_withdrawal,
 *    consho_complaint, consho_voucher.
 *
 * Like Contao's DefaultCudMigration it adds the column itself and runs while
 * the column is missing: exactly once, so a permission an operator withdraws
 * later is not handed back. On a fresh installation the tables do not exist
 * yet when it is asked, and the schema update adds the empty column.
 */
final class AfterSalesPermissionMigration extends AbstractMigration
{
    private const MODULES = ['consho_subscription', 'consho_withdrawal', 'consho_complaint', 'consho_voucher'];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function shouldRun(): bool
    {
        $schema = $this->connection->createSchemaManager();

        if (!$schema->tablesExist(['tl_user', 'tl_user_group'])) {
            return false;
        }

        foreach (['tl_user', 'tl_user_group'] as $table) {
            if (!\array_key_exists(strtolower(AfterSalesPermission::FIELD), array_change_key_case($schema->listTableColumns($table)))) {
                return true;
            }
        }

        return false;
    }

    public function run(): MigrationResult
    {
        $schema = $this->connection->createSchemaManager();
        $granted = [];

        foreach (['tl_user_group', 'tl_user'] as $table) {
            $columns = array_change_key_case($schema->listTableColumns($table));
            $column = $this->connection->quoteIdentifier(AfterSalesPermission::FIELD);

            if (!\array_key_exists(strtolower(AfterSalesPermission::FIELD), $columns)) {
                $this->connection->executeStatement(\sprintf('ALTER TABLE %s ADD %s BLOB NULL', $this->connection->quoteIdentifier($table), $column));
            } elseif (0 < (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE %s IS NOT NULL', $this->connection->quoteIdentifier($table), $column))) {
                // Already granted here, or set by hand since: leave it.
                continue;
            }

            // A column that exists but was never filled — the schema update
            // added it before this migration ran, here but not in the other
            // table — is granted like a new one.

            $count = 0;

            foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.$this->connection->quoteIdentifier($table)) as $row) {
                if ('tl_user' === $table && (!empty($row['admin']) || !\in_array($row['inherit'] ?? '', ['extend', 'custom'], true))) {
                    continue;
                }

                if (!$this->couldBefore($row)) {
                    continue;
                }

                $this->connection->update(
                    $table,
                    [$column => serialize([AfterSalesPermission::AFTER_SALES])],
                    ['id' => $row['id']],
                );
                ++$count;
            }

            $granted[] = $table.': '.$count;
        }

        return $this->createResult(true, 'Granted the permission "After-sales" where its work was allowed before ('.implode(', ', $granted).').');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function couldBefore(array $row): bool
    {
        $modules = StringUtil::deserialize($row['modules'] ?? null, true);

        if ([] !== array_intersect(self::MODULES, $modules)) {
            return true;
        }

        return \in_array('consho_order', $modules, true)
            && \in_array('tl_consho_order::update', StringUtil::deserialize($row['cud'] ?? null, true), true);
    }
}
