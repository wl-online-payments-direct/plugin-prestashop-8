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

namespace WorldlineOP\PrestaShop\Presenter;

if (!defined('_PS_VERSION_')) {
    exit;
}
use WorldlineOP\PrestaShop\Configuration\Entity\AccountSettings;
use WorldlineOP\PrestaShop\Configuration\Entity\PaymentSettings;
use WorldlineOP\PrestaShop\Configuration\Loader\SettingsLoader;
use WorldlineOP\PrestaShop\Utils\Tools;

/**
 * Class ModuleConfigurationPresenter
 */
class ModuleConfigurationPresenter implements PresenterInterface
{
    public const PENDING_CRON = '*/30 * * * * wget -O /dev/null ';
    public const CAPTURE_CRON = '0 */6 * * * wget -O /dev/null ';

    /** @var string[] */
    private const HIDDEN_FIELDS = [
        'testApiSecret',
        'testWebhooksSecret',
        'prodApiSecret',
        'prodWebhooksSecret',
    ];

    private const TEST_FIELDS = [
        'testPspid',
        'testApiKey',
        'testApiSecret',
        'testWebhooksKey',
        'testWebhooksSecret',
    ];

    private const PROD_FIELDS = [
        'prodPspid',
        'prodApiKey',
        'prodApiSecret',
        'prodWebhooksKey',
        'prodWebhooksSecret',
    ];

    /** @var SettingsLoader */
    private $settingsLoader;

    /** @var \Worldlineop */
    private $module;

    /**
     * ModuleConfigurationPresenter constructor.
     *
     * @param \Worldlineop $module
     * @param SettingsLoader $settingsLoader
     */
    public function __construct(\Worldlineop $module, SettingsLoader $settingsLoader)
    {
        $this->module = $module;
        $this->settingsLoader = $settingsLoader;
    }

    /**
     * @return array
     *
     * @throws \PrestaShopException
     */
    public function present()
    {
        $settings = $this->settingsLoader->normalize();
        $this->hideSecrets($settings);
        $settings['extra'] = [
            'moduleVersion' => $this->module->version,
            'advancedSettingsEnabled' => \Configuration::getGlobalValue('WORLDLINEOP_SHOW_ADVANCED_SETTINGS'),
            'path' => [
                'module' => sprintf(__PS_BASE_URI__ . 'modules/%s/', $this->module->name),
                'img' => sprintf(__PS_BASE_URI__ . 'modules/%s/views/img/', $this->module->name),
                'controllers' => [
                    'webhooks' => $this->module->getContext()->link->getModuleLink($this->module->name, 'webhook', []),
                    'captureCron' => self::CAPTURE_CRON . $this->module->getContext()->link->getModuleLink(
                        $this->module->name,
                        'croncapture',
                        ['secure_key' => Tools::hash($this->module->getLocalPath()), 'ajax' => 1, 'action' => 'runcron']
                    ),
                    'pendingCron' => self::PENDING_CRON . $this->module->getContext()->link->getModuleLink(
                        $this->module->name,
                        'cronpending',
                        ['secure_key' => Tools::hash($this->module->getLocalPath()), 'ajax' => 1, 'action' => 'runcron']
                    ),
                ],
            ],
            'const' => [
                'ACCOUNT_MODE_TEST' => AccountSettings::ACCOUNT_MODE_TEST,
                'ACCOUNT_MODE_PROD' => AccountSettings::ACCOUNT_MODE_PROD,
                'TRANSACTION_TYPE_IMMEDIATE' => PaymentSettings::TRANSACTION_TYPE_IMMEDIATE,
                'TRANSACTION_TYPE_AUTH' => PaymentSettings::TRANSACTION_TYPE_AUTH,
                'CAPTURE_DELAY_MIN' => PaymentSettings::CAPTURE_DELAY_MIN,
                'CAPTURE_DELAY_MAX' => PaymentSettings::CAPTURE_DELAY_MAX,
                'RETENTION_DELAY_MIN' => PaymentSettings::RETENTION_DELAY_MIN,
                'RETENTION_DELAY_MAX' => PaymentSettings::RETENTION_DELAY_MAX,
                'SAFETY_DELAY_MIN' => PaymentSettings::SAFETY_DELAY_MIN,
                'SAFETY_DELAY_MAX' => PaymentSettings::SAFETY_DELAY_MAX,
            ],
            'statuses' => \OrderState::getOrderStates($this->module->getContext()->employee->id_lang),
            'defaultStatuses' => \Configuration::getMultiple([
                'PS_OS_PAYMENT',
                'WOP_PENDING_ORDER_STATUS_ID',
                'PS_OS_ERROR',
            ]),
        ];

        return $settings;
    }

    /**
     * @param array $postedData
     *
     * @return array
     *
     * @throws \PrestaShopException
     */
    public function presentWithPostedData(array $postedData): array
    {
        $settings = $this->present();
        $settings = array_replace_recursive($settings, $postedData);
        if (!$this->areFieldsEmpty($settings)) {
            $this->hideSecrets($settings);
        }

        return $settings;
    }

    /**
     * @param array $settings
     *
     * @return bool
     */
    private function areFieldsEmpty(array $settings): bool
    {
        $fields = $settings['accountSettings']['environment'] === 'test'
            ? self::TEST_FIELDS
            : self::PROD_FIELDS;

        foreach ($fields as $field) {
            if (empty($settings['accountSettings'][$field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array $settings
     *
     * @return void
     */
    private function hideSecrets(array &$settings): void
    {
        if (!array_key_exists('accountSettings', $settings)) {
            return;
        }

        foreach (self::HIDDEN_FIELDS as $field) {
            if (array_key_exists($field, $settings['accountSettings'])) {
                $settings['accountSettings'][$field] = $this->maskString($settings['accountSettings'][$field]);
            }
        }
    }

    /**
     * Mask a secret field
     *
     * @param string|null $input Null when the current shop has no saved account settings
     *
     * @return string
     */
    private function maskString(?string $input): string
    {
        if (empty($input)) {
            return '';
        }

        return substr($input, 0, 6) . str_repeat('*', 10);
    }
}
