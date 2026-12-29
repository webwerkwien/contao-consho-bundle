<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

use Doctrine\DBAL\Connection;

/**
 * Which object a row belongs to — the one place that knows it.
 *
 * A table without a rule is a programming error and throws: written through
 * TrackedWrites, it would otherwise change without anybody noticing.
 */
class ChangeOwner
{
    /**
     * object, the column naming the owner, and the parent table where the
     * owner is one level further up.
     */
    private const RULES = [
        'tl_consho_order' => [ChangedObject::Order, 'id', null],
        'tl_consho_order_item' => [ChangedObject::Order, 'pid', null],
        'tl_consho_payment' => [ChangedObject::Order, 'pid', null],
        'tl_consho_delivery' => [ChangedObject::Order, 'pid', null],
        'tl_consho_delivery_item' => [ChangedObject::Order, 'pid', 'tl_consho_delivery'],
        'tl_consho_document' => [ChangedObject::Order, 'pid', null],
        'tl_consho_withdrawal' => [ChangedObject::Order, 'pid', null],
        'tl_consho_withdrawal_item' => [ChangedObject::Order, 'pid', 'tl_consho_withdrawal'],
        'tl_consho_complaint' => [ChangedObject::Order, 'pid', null],
        'tl_consho_complaint_item' => [ChangedObject::Order, 'pid', 'tl_consho_complaint'],
        // The product counts as its own parent: a variant is a row of the same table.
        'tl_consho_product' => [ChangedObject::Product, 'id', 'tl_consho_product'],
        'tl_consho_price' => [ChangedObject::Product, 'pid', 'tl_consho_product'],
        'tl_consho_translation' => [ChangedObject::Product, 'pid', 'tl_consho_product'],
        'tl_consho_product_shop' => [ChangedObject::Product, 'pid', 'tl_consho_product'],
        'tl_consho_product_property' => [ChangedObject::Product, 'pid', 'tl_consho_product'],
        'tl_consho_product_option' => [ChangedObject::Product, 'pid', 'tl_consho_product'],
        'tl_consho_stock' => [ChangedObject::Stock, 'article', null],
        'tl_consho_stock_movement' => [ChangedObject::Stock, 'pid', 'tl_consho_stock'],
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return list<string>
     */
    public static function tables(): array
    {
        return array_keys(self::RULES);
    }

    public function object(string $table): ChangedObject
    {
        return $this->rule($table)[0];
    }

    /** Whether writing this column may move the row to another owner. */
    public function decides(string $table, string $column): bool
    {
        return $this->rule($table)[1] === $column || ('tl_consho_product' === $table && 'pid' === $column);
    }

    /**
     * The owners of the rows meeting the criteria, as Connection::update()
     * and delete() read them.
     *
     * Where the criteria already name the owner, nothing is read. That is
     * more than thrift: the first plain SELECT of a transaction fixes what
     * the rest of it sees, and a write must not do that to its caller.
     *
     * @param array<string, mixed>  $criteria
     * @param array<string, mixed>  $types    by column name
     *
     * @return list<int>
     */
    public function owners(string $table, array $criteria, array $types = []): array
    {
        [, $column, $parent] = $this->rule($table);

        if ('tl_consho_translation' === $table && isset($criteria['ptable']) && 'tl_consho_product' !== $criteria['ptable']) {
            return [];
        }

        if (null === $parent && is_numeric($criteria[$column] ?? null)) {
            return [(int) $criteria[$column]];
        }

        $owner = match ($parent) {
            null => 't.'.$column,
            'tl_consho_product' => 'CASE WHEN p.pid > 0 THEN p.pid ELSE p.id END',
            'tl_consho_stock' => 'p.article',
            default => 'p.pid',
        };

        $where = [];
        $values = [];
        $bound = [];

        foreach ($criteria as $name => $value) {
            if (null === $value) {
                $where[] = 't.'.$name.' IS NULL';

                continue;
            }

            $where[] = 't.'.$name.' = ?';
            $values[] = $value;

            if (isset($types[$name])) {
                $bound[\count($values) - 1] = $types[$name];
            }
        }

        // Translations of other tables share this one and are not products.
        if ('tl_consho_translation' === $table) {
            $where[] = "t.ptable = 'tl_consho_product'";
        }

        /** @var array<int, \Doctrine\DBAL\ParameterType> $bound */
        return array_values(array_filter(array_map('intval', $this->connection->fetchFirstColumn(
            \sprintf(
                'SELECT DISTINCT %s FROM %s t%s%s',
                $owner,
                $table,
                null === $parent ? '' : \sprintf(' JOIN %s p ON p.id = t.%s', $parent, $column),
                [] === $where ? '' : ' WHERE '.implode(' AND ', $where),
            ),
            $values,
            $bound,
        ))));
    }

    /**
     * The objects that no longer exist. A deleted variant leaves its product,
     * a deleted payment its order.
     *
     * @param list<int> $owners
     *
     * @return list<int>
     */
    public function gone(string $table, array $owners): array
    {
        $column = match ($table) {
            'tl_consho_order', 'tl_consho_product' => 'id',
            'tl_consho_stock' => 'article',
            default => null,
        };

        return null === $column ? [] : array_values(array_filter(
            $owners,
            fn (int $id): bool => false === $this->connection->fetchOne(\sprintf('SELECT 1 FROM %s WHERE %s = ?', $table, $column), [$id]),
        ));
    }

    /**
     * @return array{ChangedObject, string, string|null}
     */
    private function rule(string $table): array
    {
        return self::RULES[$table] ?? throw new \LogicException(\sprintf('No rule says which object a row of "%s" belongs to (%s).', $table, self::class));
    }
}
