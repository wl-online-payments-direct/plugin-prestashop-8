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

const ACCOUNT_SETTINGS_COLUMN_NAME = 'WORLDLINEOP_ACCOUNT_SETTINGS';

/**
 * Updates module to the version 2.0.14
 * - If 'webhookMode' is missing => set 'manual'
 * - If 'additionalWebhookUrls' is missing => set []
 * - Preserve existing values otherwise
 * Updates module from previous versions to the version 2.0.14
 * Unregisters the deprecated 'customerAccount' hook and registers the new 'displayCustomerAccount' hook.
 *
 * @return bool
 */
function upgrade_module_2_0_14($module)
{
    $previousShopContext = worldlineop_get_shop_context_2_0_14();
    Shop::setContext(Shop::CONTEXT_ALL);

    $sql = 'SELECT id_shop_group, id_shop, value 
            FROM ' . _DB_PREFIX_ . 'configuration 
            WHERE name = "' . pSQL(ACCOUNT_SETTINGS_COLUMN_NAME) . '"';
    $results = Db::getInstance()->executeS($sql);

    if (!is_array($results)) {
        worldlineop_restore_shop_context_2_0_14($previousShopContext, $module);

        return true;
    }

    foreach ($results as $row) {
        if (!isset($row['value']) || $row['value'] === '') {
            continue;
        }

        $acc = json_decode($row['value'], true);
        if (!is_array($acc)) {
            continue;
        }

        $changed = false;

        if (!array_key_exists('webhookMode', $acc)) {
            $acc['webhookMode'] = 'manual';
            $changed = true;
        }

        if (!array_key_exists('additionalWebhookUrls', $acc)) {
            $acc['additionalWebhookUrls'] = [];
            $changed = true;
        } elseif (!is_array($acc['additionalWebhookUrls'])) {
            $acc['additionalWebhookUrls'] = [];
            $changed = true;
        }

        if ($changed) {
            Configuration::updateValue(
                ACCOUNT_SETTINGS_COLUMN_NAME,
                json_encode($acc),
                false,
                (int) $row['id_shop_group'],
                (int) $row['id_shop']
            );
        }
    }

    worldlineop_restore_shop_context_2_0_14($previousShopContext, $module);

    $logger = $module->getLogger()->withName('Upgrade_2_0_14');

    $old_hook_unregistered = $module->unregisterHook('customerAccount');
    $new_hook_registered = $module->registerHook('displayCustomerAccount');

    if (!($old_hook_unregistered && $new_hook_registered)) {
        return false;
    }

    $logger->info('Upgrade to v2.0.14 finished with success');

    return true;
}

/**
 * Captures the current shop context together with the shop and shop group IDs,
 * so it can be fully restored after switching to Shop::CONTEXT_ALL.
 *
 * @return array
 */
function worldlineop_get_shop_context_2_0_14()
{
    return [
        'context' => Shop::getContext(),
        'idShop' => Shop::getContextShopID(),
        'idShopGroup' => Shop::getContextShopGroupID(),
    ];
}

/**
 * Restores a shop context captured by worldlineop_get_shop_context_2_0_14().
 * Shop::setContext(Shop::CONTEXT_SHOP) must never be called with a null ID: on PrestaShop 9
 * it throws a TypeError from Shop::getGroupIdFromShopId().
 *
 * @param array $savedShopContext
 * @param Module $module
 *
 * @return void
 */
function worldlineop_restore_shop_context_2_0_14(array $savedShopContext, Module $module)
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

    Shop::setContext(Shop::CONTEXT_SHOP, worldlineop_resolve_shop_id_2_0_14($savedShopContext['idShop'], $module));
}

/**
 * @param int|null $idShop
 * @param Module $module
 *
 * @return int
 */
function worldlineop_resolve_shop_id_2_0_14($idShop, Module $module)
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
