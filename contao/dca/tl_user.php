<?php declare(strict_types=1);

use Contao\CoreBundle\DataContainer\PaletteManipulator;

/*
 * Consho's own permissions (block Rechte, RM1). Contao's pattern for custom
 * rights: a checkbox field registered in TL_PERMISSIONS (config.php), asked
 * through `contao_user.consho_permissions`. Users who inherit only their
 * groups' rights ("group") do not see it, like Contao's own fields.
 */
$GLOBALS['TL_DCA']['tl_user']['fields']['consho_permissions'] = [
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
    ->applyToPalette('extend', 'tl_user')
    ->applyToPalette('custom', 'tl_user')
;
