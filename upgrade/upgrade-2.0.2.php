<?php
/**
 * 2021 Worldline Online Payments
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License 3.0 (AFL-3.0).
 * It is also available through the world-wide-web at this URL: https://opensource.org/licenses/AFL-3.0
 *
 * @author    PrestaShop partner
 * @copyright 2021 Worldline Online Payments
 * @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

const ADVANCED_SETTINGS_COLUMN_NAME = 'WORLDLINEOP_ADVANCED_SETTINGS';
const THREE_DS_EXEMPTED_DEFAULT_TYPE = 'low-value';
const THREE_DS_EXEMPTED_DEFAULT_VALUE = '30';

/**
 * Updates module from previous versions to the version 2.0.2
 * Modify database: Update threeDS advanced settings
 */
function upgrade_module_2_0_2($module)
{
    $previousShopContext = worldlineop_get_shop_context_2_0_2();
    Shop::setContext(Shop::CONTEXT_ALL);

    $sql = 'SELECT * FROM ' . _DB_PREFIX_ . 'configuration WHERE name = "WORLDLINEOP_ADVANCED_SETTINGS"';
    $results = Db::getInstance()->executeS($sql);

    foreach ($results as $result) {
        if (!array_key_exists('value', $result) || empty($result['value'])) {
            continue;
        }
        $advancedSettingsArray = json_decode($result['value'], true);

        if (shouldUpdateThreeDSConfiguration($advancedSettingsArray)) {
            $advancedSettingsArray['threeDSExemptedType'] = THREE_DS_EXEMPTED_DEFAULT_TYPE;
            $advancedSettingsArray['threeDSExemptedValue'] = THREE_DS_EXEMPTED_DEFAULT_VALUE;
        }

        Configuration::updateValue(
            ADVANCED_SETTINGS_COLUMN_NAME,
            json_encode($advancedSettingsArray),
            false,
            $result['id_shop_group'],
            $result['id_shop']
        );
    }
    worldlineop_restore_shop_context_2_0_2($previousShopContext, $module);

    return true;
}

/**
 * Sets the default exemption type/value only for settings created before the exemption type was configurable
 * (worldlineop < 1.4.4 / 2.0.2, cawlop < 1.0.3 / 2.0.3). Values chosen by the merchant are kept.
 *
 * @param array $advancedSettingsArray
 *
 * @return bool
 */
function shouldUpdateThreeDSConfiguration($advancedSettingsArray)
{
    if (empty($advancedSettingsArray['threeDSExempted'])) {
        return false;
    }

    return empty($advancedSettingsArray['threeDSExemptedType']);
}

/**
 * Captures the current shop context together with the shop and shop group IDs,
 * so it can be fully restored after switching to Shop::CONTEXT_ALL.
 *
 * @return array
 */
function worldlineop_get_shop_context_2_0_2()
{
    return [
        'context' => Shop::getContext(),
        'idShop' => Shop::getContextShopID(),
        'idShopGroup' => Shop::getContextShopGroupID(),
    ];
}

/**
 * Restores a shop context captured by worldlineop_get_shop_context_2_0_2().
 * Shop::setContext(Shop::CONTEXT_SHOP) must never be called with a null ID: on PrestaShop 9
 * it throws a TypeError from Shop::getGroupIdFromShopId().
 *
 * @param array $savedShopContext
 * @param Module $module
 *
 * @return void
 */
function worldlineop_restore_shop_context_2_0_2(array $savedShopContext, Module $module)
{
    $context = (int) $savedShopContext['context'];

    if ($context === Shop::CONTEXT_ALL) {
        Shop::setContext(Shop::CONTEXT_ALL);

        return;
    }

    if ($context === Shop::CONTEXT_GROUP && !empty($savedShopContext['idShopGroup'])) {
        Shop::setContext(Shop::CONTEXT_GROUP, (int) $savedShopContext['idShopGroup']);

        return;
    }

    Shop::setContext(Shop::CONTEXT_SHOP, worldlineop_resolve_shop_id_2_0_2($savedShopContext['idShop'], $module));
}

/**
 * @param int|null $idShop
 * @param Module $module
 *
 * @return int
 */
function worldlineop_resolve_shop_id_2_0_2($idShop, Module $module)
{
    if (!empty($idShop)) {
        return (int) $idShop;
    }

    $contextShop = $module->context->shop ?? null;
    if (Validate::isLoadedObject($contextShop)) {
        return (int) $contextShop->id;
    }

    return (int) Configuration::get('PS_SHOP_DEFAULT');
}
