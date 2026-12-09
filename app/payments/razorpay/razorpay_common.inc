<?php
use Tygh\Registry;

if (!defined('BOOTSTRAP')) { die('Access denied'); }

function fn_rzp_adjust_amount($price, $payment_currency)
{
    $currencies = Registry::get('currencies');

    if (array_key_exists($payment_currency, $currencies)) {
        if ($currencies[$payment_currency]['is_primary'] != 'Y') {
            $price = fn_format_price($price / $currencies[$payment_currency]['coefficient']);
        }
    } else {
        return false;
    }

    return $price;
}

function fn_rzp_get_processor_id()
{
    return (int) db_get_field('SELECT processor_id FROM ?:payment_processors WHERE processor LIKE ?l OR processor LIKE ?l', 'razorpay', 'Razorpay');
}

/**
 * Processor params of one Razorpay payment method. Each payment method (one per
 * company on multi-vendor / multi-storefront installs) keeps its own keys and
 * webhook secret, so reads and writes are always keyed on payment_id.
 */
function fn_rzp_get_payment_processor_params($payment_id)
{
    $params = db_get_field(
        'SELECT processor_params FROM ?:payments WHERE payment_id = ?i AND processor_id = ?i',
        $payment_id,
        fn_rzp_get_processor_id()
    );
    $params = empty($params) ? array() : unserialize($params);

    return is_array($params) ? $params : array();
}

function fn_rzp_update_payment_processor_params($payment_id, array $params)
{
    db_query(
        'UPDATE ?:payments SET processor_params = ?s WHERE payment_id = ?i AND processor_id = ?i',
        serialize($params),
        $payment_id,
        fn_rzp_get_processor_id()
    );
}

/**
 * Whether the current admin may change this Razorpay payment method: it must use
 * the Razorpay processor and, for an admin bound to a company, belong to that company.
 */
function fn_rzp_can_manage_payment($payment_id)
{
    $payment = db_get_row(
        'SELECT * FROM ?:payments WHERE payment_id = ?i AND processor_id = ?i',
        $payment_id,
        fn_rzp_get_processor_id()
    );
    if (empty($payment)) {
        return false;
    }

    $runtime_company_id = function_exists('fn_get_runtime_company_id') ? (int) fn_get_runtime_company_id() : 0;
    if ($runtime_company_id === 0 || isset($payment['company_id']) === false) {
        return true;
    }

    return (int) $payment['company_id'] === $runtime_company_id;
}

function fn_rzp_place_order($original_order_id)
{
    $cart = & $_SESSION['cart'];
    $auth = & $_SESSION['auth'];

    list($order_id, $process_payment) = fn_place_order($cart, $auth);

    $data = array (
        'order_id' => $order_id,
        'type' => 'S',
        'data' => TIME,
    );
    db_query('REPLACE INTO ?:order_data ?e', $data);

    $data = array (
        'order_id' => $order_id,
        'type' => 'E', // extra order ID
        'data' => $original_order_id,
    );
    db_query('REPLACE INTO ?:order_data ?e', $data);

    return $order_id;
}
