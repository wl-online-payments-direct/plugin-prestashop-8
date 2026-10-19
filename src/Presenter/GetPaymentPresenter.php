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
use OnlinePayments\Sdk\Domain\AmountOfMoney;
use OnlinePayments\Sdk\Domain\CardPaymentMethodSpecificOutput;
use OnlinePayments\Sdk\Domain\MobilePaymentMethodSpecificOutput;
use OnlinePayments\Sdk\Domain\PaymentOutput;
use OnlinePayments\Sdk\Domain\PaymentResponse;
use OnlinePayments\Sdk\Domain\RedirectPaymentMethodSpecificOutput;
use OnlinePayments\Sdk\Domain\RefundRequest;
use OnlinePayments\Sdk\Merchant\Products\GetPaymentProductParams;
use WorldlineOP\PrestaShop\Configuration\Loader\SettingsLoader;
use WorldlineOP\PrestaShop\Logger\LoggerFactory;
use WorldlineOP\PrestaShop\Repository\TransactionRepository;
use WorldlineOP\PrestaShop\Sdk\ClientFactory;
use WorldlineOP\PrestaShop\Utils\Tools;

/**
 * Class GetPaymentPresenter
 */
class GetPaymentPresenter
{
    public const PAYMENT_METHODS_TOKEN = ['card', 'redirect'];
    public const PAYMENT_METHOD_CARD = 'card';

    public const STATUS_ACCEPTED = ['CAPTURED'];
    public const STATUS_AUTHORIZED = ['PENDING_CAPTURE'];
    public const STATUS_PENDING = ['AUTHORIZATION_REQUESTED', 'CAPTURE_REQUESTED', 'PENDING_COMPLETION'];
    public const STATUS_CANCELLED = ['CANCELLED'];
    public const STATUS_REJECTED = ['REJECTED'];

    public const MAX_DELAY_BEFORE_REFUND = 7;

    /** @var \Worldlineop */
    private $module;

    /** @var ClientFactory */
    private $merchantClientFactory;

    /** @var SettingsLoader */
    private $settingsLoader;

    /** @var \Monolog\Logger */
    private $logger;

    /** @var TransactionPresented */
    protected $presentedData;

    /** @var \Cart */
    private $cart;

    /**
     * GetPaymentPresenter constructor.
     *
     * @param \Worldlineop $module
     * @param ClientFactory $merchantClientFactory
     * @param SettingsLoader $settingsLoader
     * @param LoggerFactory $loggerFactory
     */
    public function __construct(
        \Worldlineop $module,
        ClientFactory $merchantClientFactory,
        SettingsLoader $settingsLoader,
        LoggerFactory $loggerFactory
    ) {
        $this->module = $module;
        $this->merchantClientFactory = $merchantClientFactory;
        $this->settingsLoader = $settingsLoader;
        $this->logger = $loggerFactory->setChannel('GetPaymentPresenter');
        $this->presentedData = new TransactionPresented();
    }

    /**
     * @param PaymentResponse $paymentResponse
     * @param int $idShop
     *
     * @return TransactionPresented
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \PrestaShop\Decimal\Exception\DivisionByZeroException
     * @throws \Exception
     */
    public function present($paymentResponse, $idShop)
    {
        $merchantReferenceFull = $paymentResponse->getPaymentOutput()->getReferences()->getMerchantReference();
        $merchantReferenceParts = explode('-', $merchantReferenceFull);
        $this->cart = new \Cart((int) $merchantReferenceParts[0]);
        if (!\Validate::isLoadedObject($this->cart)) {
            $this->logger->error('Cart cannot be loaded', ['merchantReference' => $merchantReferenceFull]);

            return $this->presentedData;
        }
        if ($this->cart->id_shop != $idShop) {
            $this->logger->error('Cart shop does not match webhook event shop', ['id_shop' => $idShop]);

            return $this->presentedData;
        }
        $idShop = $this->cart->id_shop;
        $settings = $this->settingsLoader->setContext($idShop);
        $this->merchantClientFactory->setSettings($settings);
        $idOrder = \Order::getIdByCartId($this->cart->id);
        $order = new \Order((int) $idOrder);

        $paymentStatus = $paymentResponse->getStatus();
        if (in_array($paymentStatus, self::STATUS_ACCEPTED)) {
            $idOrderState = $settings->advancedSettings->paymentSettings->successOrderStateId;
        } elseif (in_array($paymentStatus, self::STATUS_AUTHORIZED)) {
            $idOrderState = \Configuration::getGlobalValue('WOP_AWAITING_CAPTURE_STATUS_ID');
        } elseif (in_array($paymentStatus, self::STATUS_PENDING)) {
            $idOrderState = $settings->advancedSettings->paymentSettings->pendingOrderStateId;
        } elseif (in_array($paymentStatus, self::STATUS_CANCELLED)) {
            $idOrderState = \Configuration::getGlobalValue('PS_OS_CANCELED');
        } elseif (in_array($paymentStatus, self::STATUS_REJECTED)) {
            $idOrderState = $settings->advancedSettings->paymentSettings->errorOrderStateId;
        } else {
            return $this->presentedData;
        }

        $totalReceived = $paymentResponse->getPaymentOutput()->getAmountOfMoney()->getAmount();
        $totalPrestaShop = Tools::getRoundedAmountInCents($this->cart->getOrderTotal(true, \Cart::BOTH, null, null, false, true), $paymentResponse->getPaymentOutput()->getAmountOfMoney()->getCurrencyCode());
        $amountsNotMatching = false;

        if ($totalPrestaShop != $totalReceived) {
            $this->logger->debug('Amounts received/calculated does not match', ['received' => $totalReceived, 'calculated' => $totalPrestaShop]);
            $amountsNotMatching = true;
        }

        if (\Validate::isLoadedObject($order)) {
            $this->logger->debug('Order already exists', ['id_order' => $order->id]);
            $this->presentExistingOrder($order, $idOrderState, $paymentResponse, $amountsNotMatching);
        } else {
            $this->logger->debug('Order does not exist', ['merchantReference' => $merchantReferenceFull]);
            if (in_array($paymentStatus, array_merge(self::STATUS_CANCELLED, self::STATUS_REJECTED))) {
                $this->logger->debug('Cancellation or rejection without order');

                return $this->presentedData;
            }

            if ($amountsNotMatching) {
                $idOrderState = $settings->advancedSettings->paymentSettings->errorOrderStateId;
            }

            $this->presentNewOrder($idOrderState, $paymentResponse);
        }

        return $this->presentedData;
    }

    /**
     * @param $idOrderState
     * @param PaymentResponse $paymentResponse
     *
     * @return void
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \PrestaShop\Decimal\Exception\DivisionByZeroException
     */
    private function presentNewOrder($idOrderState, $paymentResponse)
    {
        $merchantClient = $this->merchantClientFactory->getMerchant();
        $paymentOutput = $paymentResponse->getPaymentOutput();
        $order = new \Order();
        $merchantReference = $paymentOutput->getReferences()->getMerchantReference();
        $currencyCode = $paymentOutput->getAmountOfMoney()->getCurrencyCode();
        $paymentSpecificOutput = $this->getPaymentSpecificOutput($paymentOutput->getPaymentMethod(), $paymentOutput);
        $productId = $paymentSpecificOutput->getPaymentProductId();

        try {
            $paymentDetails = $merchantClient->payments()->getPaymentDetails($paymentResponse->getId());
            $operations = $paymentDetails->getOperations();
            if (!empty($operations) && count($operations) > 1) {
                $firstOperation = $operations[0];
                $firstPayment = $merchantClient->payments()->getPayment($firstOperation->getId());
                $firstPaymentOutput = $firstPayment->getPaymentOutput();
                $firstSpecificOutput = $this->getPaymentSpecificOutput(
                    $firstPaymentOutput->getPaymentMethod(),
                    $firstPaymentOutput
                );
                $productId = $firstSpecificOutput->getPaymentProductId();
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not determine initiating payment product', ['message' => $e->getMessage()]);
        }
        $paymentProductParams = new GetPaymentProductParams();
        $paymentProductParams->setCurrencyCode($currencyCode);
        $paymentProductParams->setCountryCode(
            \Country::getIsoById((new \Address($this->cart->id_address_invoice))->id_country)
        );
        $paymentMethodText = $this->module->l('Worldline Online Payments', 'GetPaymentPresenter');
        try {
            $paymentProduct = $merchantClient->products()->getPaymentProduct($productId, $paymentProductParams);
            $paymentMethodText .= ' [' . $paymentProduct->getDisplayHints()->getLabel() . ']';
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage());
        }
        $token = ['needSave' => false];
        /** @var \WorldlineOP\PrestaShop\Repository\HostedCheckoutRepository $hostedCheckoutRepository */
        $hostedCheckoutRepository = $this->module->getService('worldlineop.repository.hosted_checkout');
        /** @var \WorldlineOP\PrestaShop\Repository\CreatedPaymentRepository $createdPaymentRepository */
        $createdPaymentRepository = $this->module->getService('worldlineop.repository.created_payment');

        /** @var \HostedCheckout|false $hostedCheckout */
        $hostedCheckout = $hostedCheckoutRepository->findByMerchantReference($merchantReference);
        /** @var \CreatedPayment|false $createdPayment */
        $createdPayment = $createdPaymentRepository->findByMerchantReference($merchantReference);

        if (!$hostedCheckout && !$createdPayment) {
            $this->logger->debug(sprintf('Merchant reference %s not found', $merchantReference));

            return;
        }
        if ($hostedCheckout) {
            $this->logger->debug('Payment has been made through Hosted Checkout Page');
            $this->logger->debug('Checkout Session found');
            $token = $this->getTokenData($paymentOutput, $paymentSpecificOutput);
        } else {
            $this->logger->debug('Payment has been made through Tokenization Page');
            $this->logger->debug('CreatedPayment found');
        }
        $transactionId = strstr($paymentResponse->getId(), '_', true);
        if (false === $transactionId) {
            $transactionId = $paymentResponse->getId();
        }
        $pow = Tools::getCurrencyDecimalByIso($currencyCode);
        $this->presentedData->validateOrder = true;
        $this->presentedData->token = $token;
        $this->presentedData->cardDetails['idCart'] = $this->cart->id;
        $this->presentedData->cardDetails['total'] = Tools::getRoundedAmountFromCents($paymentOutput->getAmountOfMoney()->getAmount(), $paymentOutput->getAmountOfMoney()->getCurrencyCode());
        $this->presentedData->cardDetails['secureKey'] = $this->cart->secure_key;
        $this->presentedData->cardDetails['idCustomer'] = $this->cart->id_customer;
        $this->presentedData->transaction['productId'] = $productId;
        $this->presentedData->transaction['paymentMethod'] = $paymentMethodText;
        $this->presentedData->transaction['details']['transaction_id'] = $transactionId;
        $this->presentedData->transaction['idCurrency'] = \Currency::getIdByIsoCode($currencyCode);
        $this->presentedData->transaction['merchantReference'] = $paymentResponse->getId();
        $this->presentedData->order['ids'] = Tools::getOrderIdsByIdCart($order->id_cart);
        $this->presentedData->idOrderState = $idOrderState;
        $this->presentedData->sendMail = \Configuration::getGlobalValue('WOP_AWAITING_CAPTURE_STATUS_ID') == $idOrderState;
    }

    /**
     * @param \Order $order
     * @param int $idOrderState
     * @param PaymentResponse $paymentResponse
     * @param bool $amountsNotMatching
     *
     * @return void
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \PrestaShop\Decimal\Exception\DivisionByZeroException
     */
    private function presentExistingOrder($order, $idOrderState, $paymentResponse, $amountsNotMatching)
    {
        $merchantClient = $this->merchantClientFactory->getMerchant();
        /** @var TransactionRepository $transactionRepository */
        $transactionRepository = $this->module->getService('worldlineop.repository.transaction');
        /** @var \WorldlineopTransaction|false $transaction */
        $transaction = $transactionRepository->findByIdOrder($order->id);
        if (false === $transaction) {
            $this->logger->error('Cannot find transaction for order ' . $order->id);

            return;
        }
        $merchantReference = strstr($paymentResponse->getId(), '_', true);
        if (false === $merchantReference) {
            $merchantReference = $paymentResponse->getId();
        }
        $idShop = $this->cart->id_shop;

        // Initialize context for proper tax calculation (especially important for webhooks)
        $context = $this->module->getContext();
        if (!isset($context->cart) || $context->cart->id != $this->cart->id) {
            $context->cart = $this->cart;
            $context->currency = new \Currency($this->cart->id_currency);

            $customer = new \Customer($this->cart->id_customer);
            if (\Validate::isLoadedObject($customer)) {
                $context->customer = $customer;
            }

            if ($this->cart->id_address_invoice) {
                $invoiceAddress = new \Address($this->cart->id_address_invoice);
                if (\Validate::isLoadedObject($invoiceAddress)) {
                    $context->country = new \Country($invoiceAddress->id_country);
                }
            }
        }

        $settings = $this->settingsLoader->setContext($idShop);
        $transactionReference = strstr($transaction->reference, '_', true);
        if (false === $transactionReference) {
            $transactionReference = $transaction->reference;
        }
        if ($transactionReference !== $merchantReference && false !== $merchantReference) {
            $this->logger->error('Cannot find transaction for order ' . $order->id);

            return;
        }

        try {
            $paymentDetails = $merchantClient->payments()->getPaymentDetails($transaction->reference);
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage());

            return;
        }

        if (\Configuration::getGlobalValue('PS_OS_CANCELED') == $order->current_state) {
            $cancelState = $order->getHistory((int) $this->module->getContext()->language->id, $order->current_state);
            $cancelledDate = $cancelState[0]['date_add'];
            $now = date('Y-m-d H:i:s');
            $datetime1 = new \DateTime($cancelledDate);
            $datetime2 = new \DateTime($now);
            $interval = $datetime1->diff($datetime2);
            if ($interval->format('%a') >= self::MAX_DELAY_BEFORE_REFUND) {
                if ($paymentDetails->getStatusOutput()->getIsRefundable()) {
                    $refundRequest = new RefundRequest();
                    $amountOfMoney = new AmountOfMoney();
                    $amount = $paymentDetails->getPaymentOutput()->getAmountOfMoney();
                    $amountOfMoney->setAmount($amount->getAmount());
                    $amountOfMoney->setCurrencyCode($amount->getCurrencyCode());
                    $refundRequest->setAmountOfMoney($amountOfMoney);
                    try {
                        $merchantClient->payments()->refundPayment($transaction->reference, $refundRequest);
                    } catch (\Exception $e) {
                        $this->logger->error($e->getMessage());

                        return;
                    }
                } else {
                    $this->logger->error('Transaction cannot be refunded');

                    return;
                }
            }
        }

        if ($amountsNotMatching && $this->getCapturableAmount($paymentDetails) != 0) {
            $idOrderState = $order->getCurrentState();
        }

        if (!count($order->getHistory($this->cart->id_lang, $idOrderState))
            && !in_array($paymentResponse->getStatus(), self::STATUS_PENDING)
        ) {
            /** @var TransactionRepository $transactionRepository */
            $transactionRepository = $this->module->getService('worldlineop.repository.transaction');
            /** @var \WorldlineopTransaction|false $transaction */
            $transaction = $transactionRepository->findByIdOrder($order->id);

            if (false === $transaction) {
                $this->logger->error('Transaction cannot be retrieved');

                return;
            }
            if (false === strpos($paymentResponse->getId(), '_')) {
                $transactionId = $paymentResponse->getId();
                $receivedIteration = (int) substr($transactionId, -3);
            } else {
                $receivedIteration = substr($paymentResponse->getId(), strpos($paymentResponse->getId(), '_') + 1);
            }
            if (false === strpos($transaction->reference, '_')) {
                $transactionReference = $transaction->reference;
                $storedIteration = (int) substr($transactionReference, -3);
            } else {
                $storedIteration = substr($transaction->reference, strpos($transaction->reference, '_') + 1);
            }
            if (in_array($paymentResponse->getStatus(), self::STATUS_REJECTED) && (int) $receivedIteration < (int) $storedIteration) {
                $this->logger->error('Event received is older than last processed');

                return;
            }
            if ($order->current_state == $settings->advancedSettings->paymentSettings->errorOrderStateId) {
                $transaction->reference = pSQL($paymentResponse->getId());
                $transactionRepository->save($transaction);
            }

            $paymentOutput = $paymentResponse->getPaymentOutput();

            if (in_array($paymentResponse->getStatus(), array_merge(self::STATUS_ACCEPTED, self::STATUS_AUTHORIZED))) {
                $this->presentedData->token = $this->getTokenData($paymentOutput, $this->getPaymentSpecificOutput($paymentOutput->getPaymentMethod(), $paymentOutput));
                $this->presentedData->cardDetails['secureKey'] = $this->cart->secure_key;
            }
            if (in_array($paymentResponse->getStatus(), self::STATUS_ACCEPTED)) {
                /** @var \OnlinePayments\Sdk\Domain\SurchargeSpecificOutput|null $surchargeOutput */
                $surchargeOutput = $paymentOutput->getSurchargeSpecificOutput();
                if (($paymentOutput->getAcquiredAmount()->getAmount() !== $paymentOutput->getAmountOfMoney()->getAmount()) && $surchargeOutput === null) {
                    $this->logger->debug('Captured event for an incomplete partial payment');

                    return;
                }
            }

            $merchantReference = strstr($transaction->reference, '_', true);

            if (false === $merchantReference) {
                $merchantReference = $transaction->reference;
            }

            $this->presentedData->updateStatus = true;
            $this->presentedData->order['ids'] = Tools::getOrderIdsByIdCart($order->id_cart);
            $this->presentedData->idOrderState = $idOrderState;
            $this->presentedData->sendMail = \Configuration::getGlobalValue('WOP_AWAITING_CAPTURE_STATUS_ID') == $idOrderState;
            $this->presentedData->payments['hasPayments'] = $order->getOrderPayments();
            $this->presentedData->payments['merchantReference'] = $merchantReference;
            $this->logger->debug('Update order state to ID ' . $idOrderState);
        }
    }

    /**
     * @param PaymentOutput $paymentOutput
     * @param CardPaymentMethodSpecificOutput|MobilePaymentMethodSpecificOutput|RedirectPaymentMethodSpecificOutput $paymentSpecificOutput
     *
     * @return array
     */
    public function getTokenData($paymentOutput, $paymentSpecificOutput)
    {
        $token = ['needSave' => false];
        if (in_array($paymentOutput->getPaymentMethod(), self::PAYMENT_METHODS_TOKEN)) {
            if ($paymentSpecificOutput->getToken()) {
                $this->logger->debug('Token field is not empty.');
                /** @var \OnlinePayments\Sdk\Merchant\MerchantClient $merchantClient */
                $merchantClient = $this->module->getService('worldlineop.sdk.client');
                try {
                    /** @var \OnlinePayments\Sdk\Domain\TokenResponse $tokenResponse */
                    $tokenResponse = $merchantClient->tokens()
                        ->getToken($paymentSpecificOutput->getToken());
                } catch (\Exception $e) {
                    $this->logger->error(
                        'Could not fetch token',
                        ['message' => $e->getMessage(), 'tokenValue' => $paymentSpecificOutput->getToken()]
                    );
                }
                if (isset($tokenResponse)
                    && $tokenResponse->getId()
                    && false === $tokenResponse->getIsTemporary()
                ) {
                    $this->logger->debug('Token is not temporary. Need save.');
                    $token = [
                        'needSave' => true,
                        'value' => $paymentSpecificOutput->getToken(),
                        'idShop' => $this->cart->id_shop,
                    ];
                    if (self::PAYMENT_METHOD_CARD === $paymentOutput->getPaymentMethod()) {
                        $token['cardNumber'] = $paymentSpecificOutput->getCard()->getCardNumber();
                        $token['expiryDate'] = $paymentSpecificOutput->getCard()->getExpiryDate();
                    }
                }
            }
        }

        return $token;
    }

    /**
     * @param $paymentDetails
     *
     * @return float|string
     *
     * @throws \PrestaShop\Decimal\Exception\DivisionByZeroException
     */
    public function getCapturableAmount($paymentDetails)
    {
        if (!$paymentDetails) {
            return 0.0;
        }

        if (!$paymentDetails->getStatusOutput()->getIsAuthorized()) {
            return 0.0;
        }

        $merchantClient = $this->merchantClientFactory->getMerchant();

        try {
            $captures = $merchantClient->captures()->getCaptures($paymentDetails->getId());
        } catch (\Exception $e) {
            throw new \Exception('Could not retrieve capture details');
        }

        $totalCaptured = 0;
        $totalPendingCapture = 0;

        if (!empty($captures->getCaptures())) {
            foreach ($captures->getCaptures() as $capture) {
                if (TransactionPresenter::STATUS_CAPTURE_REQUESTED === $capture->getStatus()) {
                    $totalPendingCapture += $capture->getCaptureOutput()->getAmountOfMoney()->getAmount();
                }
                if (TransactionPresenter::STATUS_PAYMENT_CAPTURED === $capture->getStatus()) {
                    $totalCaptured += $capture->getCaptureOutput()->getAmountOfMoney()->getAmount();
                }
            }
        }

        $masterAmount = $paymentDetails->getPaymentOutput()->getAmountOfMoney()->getAmount();
        $currencyCode = $paymentDetails->getPaymentOutput()->getAmountOfMoney()->getCurrencyCode();

        $capturableAmount = Tools::getRoundedAmountFromCents(
            $masterAmount - $totalCaptured - $totalPendingCapture,
            $currencyCode
        );

        return max(0, $capturableAmount);
    }

    /**
     * @param string $paymentMethod
     * @param PaymentOutput $paymentOutput
     *
     * @return CardPaymentMethodSpecificOutput|MobilePaymentMethodSpecificOutput|RedirectPaymentMethodSpecificOutput
     */
    private function getPaymentSpecificOutput($paymentMethod, PaymentOutput $paymentOutput)
    {
        switch ($paymentMethod) {
            case 'card':
            default:
                return $paymentOutput->getCardPaymentMethodSpecificOutput();
            case 'redirect':
                return $paymentOutput->getRedirectPaymentMethodSpecificOutput();
            case 'mobile':
                return $paymentOutput->getMobilePaymentMethodSpecificOutput();
        }
    }
}
