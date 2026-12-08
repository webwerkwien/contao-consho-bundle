<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Migration;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Doctrine\DBAL\Connection;

/**
 * Drops the salutation columns: `tl_consho_order.salutation` and
 * `tl_member.consho_shippingSalutation` (Nachlese KK-7).
 *
 * The checkout stopped asking for a salutation; nothing reads it any more —
 * invoice, delivery note and mails address the customer by name. Contao's
 * schema update only lists columns that no DCA defines and drops them on
 * request, so without this both would stay for ever, holding what customers
 * once typed and showing up in no export and no erasure.
 *
 * Contao's own `tl_member.gender` is not Consho's and stays.
 *
 * The criterion is the columns themselves: it runs while one of them exists,
 * and after its first run neither does. A fresh installation has neither.
 */
final class SalutationRemovalMigration extends AbstractMigration
{
    private const COLUMNS = [
        'tl_consho_order' => 'salutation',
        'tl_member' => 'consho_shippingSalutation',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function shouldRun(): bool
    {
        return [] !== $this->present();
    }

    public function run(): MigrationResult
    {
        $dropped = [];

        foreach ($this->present() as $table => $column) {
            $this->connection->executeStatement(\sprintf(
                'ALTER TABLE %s DROP COLUMN %s',
                $this->connection->quoteIdentifier($table),
                $this->connection->quoteIdentifier($column),
            ));
            $dropped[] = $table.'.'.$column;
        }

        return $this->createResult(true, 'Dropped the salutation column(s): '.implode(', ', $dropped).'.');
    }

    /**
     * @return array<string, string> table => column, only where both exist
     */
    private function present(): array
    {
        $schema = $this->connection->createSchemaManager();
        $present = [];

        foreach (self::COLUMNS as $table => $column) {
            if (!$schema->tablesExist([$table])) {
                continue;
            }

            if (\array_key_exists(strtolower($column), array_change_key_case($schema->listTableColumns($table)))) {
                $present[$table] = $column;
            }
        }

        return $present;
    }
}
