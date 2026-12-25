<?php

use classes\CraftgatePayment;

class CraftgatePaymentService
{
    private static ?float $pendingInstallmentFee = null;
    private PaymentModule $module;

    public function __construct($module)
    {
        $this->module = $module;
    }

    public function handleCheckoutPaymentCallbackResult(Cart $cart, Customer $customer, $checkoutToken): void
    {
        if (!$this->checkIfContextIsValid($cart, $customer)) {
            throw new Exception("Context is not valid!");
        }

        $craftgatePayment = $this->retrieveCraftgatePayment($checkoutToken);
        if ($craftgatePayment) {
            $order = new Order((int)$craftgatePayment->getIdOrder());
            // The cart id comes from the request, so it must belong to the order that was paid with this token.
            if (!Validate::isLoadedObject($order) || (int)$order->id_cart !== (int)$cart->id) {
                PrestaShopLogger::addLog("Cart " . (int)$cart->id . " does not match the order of the given checkout token", 3);
                throw new Exception("Unknown error occurred!");
            }

            $this->redirectOrderConfirmationPage($order);
            exit();
        }

        $checkoutFormResult = self::craftgateClient()->retrieveCheckoutFormResult($checkoutToken);
        $checkoutFormResult->checkoutToken = $checkoutToken;

        if (!isset($checkoutFormResult->conversationId) || $checkoutFormResult->conversationId != $cart->id) {
            PrestaShopLogger::addLog("Conversation ID is not matched cart id " . $cart->id . $checkoutFormResult->conversationId);
            throw new Exception("Unknown error occurred!");
        }

        if (!isset($checkoutFormResult->paymentError) && $checkoutFormResult->paymentStatus === 'SUCCESS') {
            try {
                $this->createOrder($cart, $customer, $checkoutFormResult);
            } catch (Exception $e) {
                // The webhook may have created the order for this cart in the meantime.
                if (!$cart->orderExists()) {
                    throw $e;
                }
                PrestaShopLogger::addLog("Order already exists for cart " . $cart->id . ", skipping order creation. Error: " . $e->getMessage(), 2);
            }
        } else {
            throw new CraftgatePaymentErrorException(
                $checkoutFormResult->paymentError->errorDescription
                ?? $this->module->l('Payment could not be completed. Please try again.', 'CraftgatePaymentService')
            );
        }
    }

    public function handleCheckoutPaymentWebhookResult($checkoutToken): void
    {
        if ($this->retrieveCraftgatePayment($checkoutToken))
            return;


        $checkoutFormResult = self::craftgateClient()->retrieveCheckoutFormResult($checkoutToken);
        $checkoutFormResult->checkoutToken = $checkoutToken;

        $cartId = $checkoutFormResult->conversationId;
        $cart = new Cart($cartId);
        $customer = new Customer($cart->id_customer);

        if ($this->checkIfContextIsValid($cart, $customer) && !isset($checkoutFormResult->paymentError) && $checkoutFormResult->paymentStatus === 'SUCCESS') {
            $this->createOrder($cart, $customer, $checkoutFormResult);
        }
    }

    private function createOrder(Cart $cart, Customer $customer, $checkoutFormResult): void
    {
        $paymentCurrencyId = $this->alignCartCurrencyWithPayment($cart, $checkoutFormResult);

        self::$pendingInstallmentFee = $checkoutFormResult->installment > 1
            ? $checkoutFormResult->paidPrice - $checkoutFormResult->price
            : null;

        $this->module->validateOrder(
            (int)$cart->id,
            (int)Configuration::get('PS_OS_PAYMENT'),
            (float)$checkoutFormResult->price,
            $this->module->displayName,
            null,
            ['transaction_id' => $checkoutFormResult->id],
            $paymentCurrencyId,
            false,
            $customer->secure_key,
        );

        $orderCore = Order::getByCartId($cart->id);
        $craftgatePayment = new CraftgatePayment();
        $craftgatePayment->setPaymentId($checkoutFormResult->id);
        $craftgatePayment->setCheckoutToken($checkoutFormResult->checkoutToken);
        $craftgatePayment->setIdOrder($orderCore->id);
        $craftgatePayment->setMetaData([
            'paidPrice' => $checkoutFormResult->paidPrice,
            'installment' => $checkoutFormResult->installment,
            'installmentFee' => $checkoutFormResult->paidPrice - $checkoutFormResult->price,
            'orderId' => $checkoutFormResult->orderId,
            'environment' => Configuration::get(Craftgate_Payment_Orchestration::CONFIG_IS_SANDBOX_ACTIVE) ? "Sandbox" : "Production"
        ]);

        $craftgatePayment->save();

    }

    /**
     * The shopper can switch the storefront currency while the payment form is open. validateOrder compares the
     * paid amount with the cart total as plain numbers, so the cart is put back into the currency that was paid.
     * If the totals still differ, PrestaShop creates the order in the payment error state.
     */
    private function alignCartCurrencyWithPayment(Cart $cart, $checkoutFormResult): int
    {
        $paymentCurrencyId = empty($checkoutFormResult->currency)
            ? 0
            : (int)Currency::getIdByIsoCode($checkoutFormResult->currency, (int)$cart->id_shop);

        if (!$paymentCurrencyId) {
            throw new Exception("Currency of payment " . $checkoutFormResult->id . " could not be resolved for cart " . $cart->id);
        }

        if ((int)$cart->id_currency !== $paymentCurrencyId) {
            PrestaShopLogger::addLog("Currency of cart " . $cart->id . " differs from the currency of payment " . $checkoutFormResult->id, 2);

            $cart->id_currency = $paymentCurrencyId;
            if (!$cart->update()) {
                throw new Exception("Currency of cart " . $cart->id . " could not be updated");
            }

            // Totals cached earlier in this request are in the previous currency.
            Cart::resetStaticCache();
            Cache::clean('getPackageShippingCost_' . (int)$cart->id . '_*');
        }

        // A parallel request can switch the currency again before validateOrder loads the cart. Loading it here
        // keeps the checked cart in PrestaShop's object cache, and validateOrder reads that copy.
        $reloadedCart = new Cart((int)$cart->id);
        if ((int)$reloadedCart->id_currency !== $paymentCurrencyId) {
            throw new Exception("Currency of cart " . $cart->id . " changed while the order was being created");
        }

        return $paymentCurrencyId;
    }

    public function addInstallmentFee(Order $order): void
    {
        $installmentFee = self::$pendingInstallmentFee;
        if (!$installmentFee || $order->module !== $this->module->name) {
            return;
        }

        self::$pendingInstallmentFee = null;

        $orderDetail = new OrderDetail();
        $orderDetail->id_order = $order->id;
        $orderDetail->product_name = $this->module->l('Installment Fee', 'CraftgatePaymentService');
        $orderDetail->product_quantity = 1;
        $orderDetail->product_price = $installmentFee;
        $orderDetail->unit_price_tax_excl = $installmentFee;
        $orderDetail->unit_price_tax_incl = $installmentFee;
        $orderDetail->total_price_tax_incl = $installmentFee;
        $orderDetail->total_price_tax_excl = $installmentFee;
        $orderDetail->id_warehouse = 0;
        $orderDetail->id_shop = $order->id_shop;
        $orderDetail->add();

        $orderPayment = $order->getOrderPayments()[0];
        $orderPayment->amount += $installmentFee;
        $orderPayment->save();

        $order->total_paid_real += $installmentFee;
        $order->total_paid += $installmentFee;
        $order->total_paid_tax_incl += $installmentFee;
        $order->total_paid_tax_excl += $installmentFee;
        $order->update();
    }

    private function retrieveCraftgatePayment($checkoutToken): false|CraftgatePayment
    {
        return CraftgatePayment::getByCheckoutToken($checkoutToken);
    }

    private function checkIfContextIsValid($cart, $customer): bool
    {
        return true === Validate::isLoadedObject($cart)
            && true === Validate::isLoadedObject($customer);
    }

    public static function craftgateClient(): CraftgateClient
    {
        $isSandboxActive = Configuration::get(Craftgate_Payment_Orchestration::CONFIG_IS_SANDBOX_ACTIVE);
        if ($isSandboxActive) {
            $apiKey = Configuration::get(Craftgate_Payment_Orchestration::CONFIG_SANDBOX_API_KEY);
            $secretKey = Configuration::get(Craftgate_Payment_Orchestration::CONFIG_SANDBOX_SECRET_KEY);
            return CraftgateClient::getInstance($apiKey, $secretKey, "https://sandbox-api.craftgate.io");
        }

        $apiKey = Configuration::get(Craftgate_Payment_Orchestration::CONFIG_LIVE_API_KEY);
        $secretKey = Configuration::get(Craftgate_Payment_Orchestration::CONFIG_LIVE_SECRET_KEY);
        return CraftgateClient::getInstance($apiKey, $secretKey, "https://api.craftgate.io");
    }


    public function redirectOrderConfirmationPage(Order $order): void
    {
        $link = new Link();
        $redirect_url = $link->getPageLink('order-confirmation', true, null, [
            'id_cart' => $order->id_cart,
            'id_module' => $this->module->id,
            'id_order' => $order->id,
            'key' => $order->secure_key,
        ]);
        Tools::redirect($redirect_url);
    }
}
