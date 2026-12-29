<?php declare(strict_types=1);

/*
 * Which quantity of which order item travelled with this delivery.
 *
 * This table is the reason partial delivery needs no extra field anywhere:
 * summing it per order item against the ordered quantity answers the question
 * on its own.
 */
$GLOBALS['TL_DCA']['tl_consho_delivery_item'] = [
    'config' => [
        'dataContainer' => Contao\DC_Table::class,
        'ptable' => 'tl_consho_delivery',

        // See tl_consho_delivery (D-1).
        'notCopyable' => true,
        'doNotCopyRecords' => true,
        // What was sent stays with its delivery.
        'notSortable' => true,
        'sql' => ['keys' => ['id' => 'primary', 'pid' => 'index', 'orderItem' => 'index']],
    ],

    'list' => [
        'sorting' => [
            'mode' => 4,
            'fields' => ['id'],
            // Sorted by id for a stable order only; grouped, every item had
            // its own id above it as a header.
            'disableGrouping' => true,
            'panelLayout' => 'limit',
            'headerFields' => ['shippedAt', 'trackingNumber'],
        ],
        'label' => ['fields' => ['orderItem', 'quantity'], 'format' => '%s × %s'],
        'operations' => [
            'edit',
            '!delete',
            // As on the delivery list: a reported item is read-only, so
            // "Details" is the only way to look at it.
            'show' => ['href' => 'act=show', 'icon' => 'show.svg', 'primary' => true],
        ],
    ],

    'palettes' => ['default' => '{item_legend},orderItem,quantity'],

    'fields' => [
        'id' => ['sql' => ['type' => 'integer', 'unsigned' => true, 'autoincrement' => true]],
        'pid' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
            // The delivery list's first field is the virtual `kind`; without
            // it "Info" would query that as a column (ParentLabelIsAColumnTest).
            'foreignKey' => 'tl_consho_delivery.shippedAt',
            'relation' => ['type' => 'belongsTo', 'load' => 'lazy', 'table' => 'tl_consho_delivery'],
        ],
        'tstamp' => ['sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0]],
        'orderItem' => [
            'inputType' => 'select',
            'exclude' => true,
            'foreignKey' => 'tl_consho_order_item.productName',
            'eval' => ['mandatory' => true, 'chosen' => true, 'tl_class' => 'w50'],
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
            'relation' => ['type' => 'belongsTo', 'load' => 'lazy'],
        ],
        'quantity' => [
            'inputType' => 'text',
            'exclude' => true,
            'eval' => ['mandatory' => true, 'rgxp' => 'digit', 'tl_class' => 'w50'],
            'sql' => ['type' => 'decimal', 'precision' => 10, 'scale' => 4, 'default' => '0.0000'],
        ],
        // RK-5: what a replacement delivery took out of stock when it was
        // reported. Raises the cap for goods coming back (StockReturn); 0 for
        // ordinary deliveries, whose goods the purchase click booked.
        'stockBooked' => [
            'label' => &$GLOBALS['TL_LANG']['tl_consho_delivery_item']['stockBooked'],
            'sql' => ['type' => 'decimal', 'precision' => 10, 'scale' => 4, 'default' => '0.0000'],
        ],
    ],
];
