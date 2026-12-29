<?php declare(strict_types=1);

/*
 * The change log: THAT an order, a product or a stock changed, not what.
 *
 * Written by Change\ChangeLog in the transaction of the change itself, read by
 * Change\ChangeFeed. No personal data and no user: who changed something in
 * the back end is in the versions and the system log.
 *
 * `number` is NULL until the change is committed; ChangeFeed says why. The two
 * longer indexes answer "is there a later entry for this object" with one
 * seek, for reading and for compacting.
 */
$GLOBALS['TL_DCA']['tl_consho_change'] = [
    'config' => [
        'dataContainer' => Contao\DC_Table::class,
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'number' => 'unique',
                'object,objectId,number' => 'index',
                'object,objectId,origin,number' => 'index',
            ],
        ],
    ],

    'fields' => [
        'id' => ['sql' => ['type' => 'bigint', 'unsigned' => true, 'autoincrement' => true]],
        'tstamp' => ['sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0]],
        'object' => ['sql' => ['type' => 'string', 'length' => 16, 'default' => '']],
        'objectId' => ['sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0]],
        'action' => ['sql' => ['type' => 'string', 'length' => 8, 'default' => 'change']],
        'origin' => ['sql' => ['type' => 'string', 'length' => 32, 'default' => '']],
        'number' => ['sql' => ['type' => 'bigint', 'unsigned' => true, 'notnull' => false, 'default' => null]],
    ],
];
