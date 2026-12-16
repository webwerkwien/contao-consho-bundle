<?php declare(strict_types=1);

use Contao\CoreBundle\DataContainer\PaletteManipulator;

/*
 * Consho's own permissions at the user group (block Rechte, RM1); the labels
 * are tl_user's, as with Contao's own permission fields.
 */
$GLOBALS['TL_DCA']['tl_user_group']['fields']['consho_permissions'] = [
    'label' => &$GLOBALS['TL_LANG']['tl_user']['consho_permissions'],
    'exclude' => true,
    'inputType' => 'checkbox',
    'options' => ['aftersales'],
    'reference' => &$GLOBALS['TL_LANG']['tl_user']['consho_permissionOptions'],
    'eval' => ['multiple' => true],
    // Like Contao's own permission fields: a plain BLOB, as the migration
    // creates it (an array without length would become LONGBLOB).
    'sql' => 'blob NULL',
];

PaletteManipulator::create()
    ->addLegend('consho_legend', 'modules_legend', PaletteManipulator::POSITION_AFTER)
    ->addField('consho_permissions', 'consho_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('default', 'tl_user_group')
;
