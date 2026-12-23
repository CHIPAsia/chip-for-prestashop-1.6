<?php
/**
 * CHIP for PrestaShop 1.6 - Callback controller.
 *
 * Receives CHIP webhook (success_callback) with X-Signature header, and is also
 * the success/failure/cancel redirect target. Handles order validation
 * idempotently (no double validation) and redirects the customer to the
 * order-confirmation page (or back to the order page on failure).
 *
 * @author CHIPAsia
 * @license http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class ChipCallbackModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ssl = true;

    /**
     * Verify the webhook signature (X-Signature) against the raw body.
     * Falls back to GET /purchases/{id}/ when the header is missing/invalid.
     *
     * @return array payment data, or false
     */
    protected function getPaymentData()
    {
        $chip = $this->module->getApi();

        $content = file_get_contents('php://input');
        if ($content === false) {
            $content = '';
        }
        $signature = isset($_SERVER['HTTP_X_SIGNATURE']) ? (string) $_SERVER['HTTP_X_SIGNATURE'] : '';

        // Prefer the signed payload; when the signature is missing or fails,
        // fall back to the purchase id (cookie -> query -> webhook body) and
        // fetch the actual status from the API.
        if (!empty($signature) && $chip->verifySignature($content, $signature)) {
            $payment = Tools::jsonDecode($content, true);
            if (is_array($payment) && !empty($payment['id'])) {
                return $payment;
            }
        } elseif (!empty($signature)) {
            PrestaShopLogger::addLog('CHIP: callback signature verification failed - falling back to API', 2, null, 'ChipCallback', null, true);
        }

        $payment_id = (string) $this->context->cookie->chip_purchase_id;
        if ($payment_id === '') {
            $payment_id = (string) Tools::getValue('payment_id', '');
        }
        if ($payment_id === '') {
            $payment_id = (string) Tools::getValue('id', '');
        }
        if ($payment_id === '' && $content !== '') {
            $body = Tools::jsonDecode($content, true);
            if (is_array($body) && !empty($body['id'])) {
                $payment_id = (string) $body['id'];
            }
        }

        // Signature missing or failed -> fallback: fetch actual status from the API
        if ($payment_id) {
            $payment = $chip->getPurchase($payment_id);
            if (is_array($payment) && !empty($payment['id'])) {
                return $payment;
            }
        }

        return false;
    }

    /**
     * Validate the order for a paid purchase (idempotent).
     *
     * @param int $id_cart
     * @param float $total_paid
     * @param string $purchase_id
     * @return bool true when validated (or already validated)
     */
    protected function validatePaidOrder($id_cart, $total_paid, $purchase_id)
    {
        $id_cart = (int) $id_cart;
        if ($id_cart <= 0) {
            return false;
        }

        // Prevent double validation
        $id_order = Order::getOrderByCartId($id_cart);
        if ($id_order !== false) {
            $existing_order = new Order((int) $id_order);
            if (!Validate::isLoadedObject($existing_order) || $existing_order->module !== $this->module->name) {
                PrestaShopLogger::addLog('CHIP: existing order ' . $id_order . ' for cart ' . $id_cart . ' is not a CHIP order', 3, null, 'Cart', $id_cart, true);

                return false;
            }
            PrestaShopLogger::addLog('CHIP: order ' . $id_order . ' already exists for cart ' . $id_cart . ' - skip validateOrder', 1, null, 'Cart', $id_cart, true);

            return true;
        }

        $cart = new Cart($id_cart);
        if (!Validate::isLoadedObject($cart) || !$cart->id_customer) {
            PrestaShopLogger::addLog('CHIP: cannot load cart ' . $id_cart . ' for validation', 3, null, 'Cart', $id_cart, true);

            return false;
        }

        $customer = new Customer((int) $cart->id_customer);
        $secure_key = Validate::isLoadedObject($customer) ? $customer->secure_key : false;

        try {
            $this->module->validateOrder(
                $id_cart,
                (int) Configuration::get('PS_OS_PAYMENT'),
                (float) $total_paid,
                $this->module->displayName,
                null,
                array('transaction_id' => (string) $purchase_id),
                null,
                false,
                $secure_key
            );
        } catch (Exception $e) {
            PrestaShopLogger::addLog('CHIP: validateOrder failed for cart ' . $id_cart . ': ' . $e->getMessage(), 3, null, 'Cart', $id_cart, true);

            return false;
        }

        PrestaShopLogger::addLog('CHIP: order validated for cart ' . $id_cart . ' (purchase ' . $purchase_id . ')', 1, null, 'Cart', $id_cart, true);

        return true;
    }

    /**
     * Read the CHIP brand id from the callback payload.
     *
     * @param array $payment
     * @return string
     */
    protected function getPaymentBrand($payment)
    {
        if (isset($payment['brand_id']) && is_scalar($payment['brand_id'])) {
            return trim((string) $payment['brand_id']);
        }

        return '';
    }

    /**
     * Bind a paid CHIP payload to the local cart: brand, currency and amount.
     *
     * @param array $payment
     * @param Cart  $cart
     * @return bool
     */
    protected function validatePaymentForCart($payment, $cart)
    {
        $configured_brand = trim((string) Configuration::get('CHIP_BRAND_ID'));
        $payment_brand = $this->getPaymentBrand($payment);
        if ($configured_brand === '' || $payment_brand === '' || strtolower($configured_brand) !== strtolower($payment_brand)) {
            PrestaShopLogger::addLog(
                'CHIP: brand mismatch - payment ' . (isset($payment['id']) ? (string) $payment['id'] : '') . ' for brand ' . $payment_brand,
                3,
                null,
                'Cart',
                (int) $cart->id,
                true
            );

            return false;
        }

        $currency = new Currency((int) $cart->id_currency);
        $cart_currency = Validate::isLoadedObject($currency) ? strtoupper((string) $currency->iso_code) : '';
        $cart_total_sen = (int) round((float) $cart->getOrderTotal(true, Cart::BOTH) * 100);
        if ($cart_currency === '' || $cart_total_sen <= 0) {
            PrestaShopLogger::addLog('CHIP: invalid cart currency or total for cart ' . (int) $cart->id, 3, null, 'Cart', (int) $cart->id, true);

            return false;
        }

        $purchase = (isset($payment['purchase']) && is_array($payment['purchase'])) ? $payment['purchase'] : array();
        $paid_currency = (isset($purchase['currency']) && is_scalar($purchase['currency'])) ? strtoupper(trim((string) $purchase['currency'])) : '';
        if ($paid_currency === '' || $paid_currency !== $cart_currency) {
            PrestaShopLogger::addLog(
                'CHIP: currency mismatch - payment ' . $paid_currency . ', cart ' . $cart_currency . ' for cart ' . (int) $cart->id,
                3,
                null,
                'Cart',
                (int) $cart->id,
                true
            );

            return false;
        }

        $candidate_totals = array();
        foreach (array('total_override', 'total') as $field) {
            if (isset($purchase[$field]) && is_numeric($purchase[$field])) {
                $candidate_totals[] = (int) round((float) $purchase[$field]);
            }
        }
        if (count($candidate_totals) === 0 || !in_array($cart_total_sen, $candidate_totals, true)) {
            PrestaShopLogger::addLog(
                'CHIP: amount mismatch - payment ' . implode(',', $candidate_totals) . ', cart ' . $cart_total_sen . ' for cart ' . (int) $cart->id,
                3,
                null,
                'Cart',
                (int) $cart->id,
                true
            );

            return false;
        }

        return true;
    }

    public function postProcess()
    {
        $id_cart = (int) Tools::getValue('id_cart', 0);
        if (!$id_cart) {
            $id_cart = (int) $this->context->cookie->chip_purchase_cart;
        }

        $payment = $this->getPaymentData();

        if ($payment === false) {
            PrestaShopLogger::addLog('CHIP: callback with no valid payment data (cart ' . $id_cart . ')', 3, null, 'Cart', $id_cart, true);
            $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
            $this->context->cookie->write();
            Tools::redirect($this->context->link->getPageLink('order', true));

            return;
        }

        $purchase_id = (isset($payment['id']) && is_scalar($payment['id'])) ? (string) $payment['id'] : '';
        if ($purchase_id === '') {
            PrestaShopLogger::addLog('CHIP: callback with empty purchase id (cart ' . $id_cart . ')', 3, null, 'Cart', $id_cart, true);
            $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
            $this->context->cookie->write();
            Tools::redirect($this->context->link->getPageLink('order', true));

            return;
        }
        $status = isset($payment['status']) ? (string) $payment['status'] : '';

        // Security: the purchase must reference the cart being validated
        $payment_reference = isset($payment['reference']) ? (string) $payment['reference'] : '';
        if ($payment_reference === '') {
            $payment_reference = isset($payment['purchase']['reference']) ? (string) $payment['purchase']['reference'] : '';
        }
        if ($id_cart <= 0 || $payment_reference === '' || $payment_reference !== (string) $id_cart) {
            PrestaShopLogger::addLog('CHIP: reference mismatch - payment ' . $purchase_id . ' is for reference ' . $payment_reference . ', cart ' . $id_cart, 3, null, 'Cart', $id_cart, true);
            $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
            $this->context->cookie->write();
            Tools::redirect($this->context->link->getPageLink('order', true));

            return;
        }

        if ($status === 'paid') {
            $cart = new Cart($id_cart);
            if (!Validate::isLoadedObject($cart) || !$this->validatePaymentForCart($payment, $cart)) {
                $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
                $this->context->cookie->write();
                Tools::redirect($this->context->link->getPageLink('order', true));

                return;
            }
            $total_paid = (float) $cart->getOrderTotal(true, Cart::BOTH);

            if (!$this->validatePaidOrder($id_cart, $total_paid, $purchase_id)) {
                $this->context->cookie->chip_payment_error = $this->module->l('Payment received but the order could not be confirmed. Please contact support.');
                $this->context->cookie->write();
                Tools::redirect($this->context->link->getPageLink('order', true));

                return;
            }

            $id_order = Order::getOrderByCartId($id_cart);
            $secure_key = '';
            if ($id_order !== false) {
                $order = new Order((int) $id_order);
                $secure_key = $order->secure_key;
            }

            // Clear session purchase markers
            unset($this->context->cookie->chip_purchase_id);
            unset($this->context->cookie->chip_purchase_cart);
            unset($this->context->cookie->chip_purchase_total);
            $this->context->cookie->write();

            Tools::redirect($this->context->link->getPageLink('order-confirmation', null, null, 'id_cart=' . (int) $id_cart . '&id_module=' . (int) $this->module->id . '&key=' . $secure_key));

            return;
        }

        PrestaShopLogger::addLog('CHIP: callback status ' . $status . ' for cart ' . $id_cart . ' (purchase ' . $purchase_id . ')', 1, null, 'Cart', $id_cart, true);

        // Not paid -> send the customer back to the payment step with an error
        $this->context->cookie->chip_payment_error = $this->module->l('The payment was not completed. Please try again.');
        $this->context->cookie->write();
        Tools::redirect($this->context->link->getPageLink('order', true));
    }

    public function initContent()
    {
        parent::initContent();
    }
}
