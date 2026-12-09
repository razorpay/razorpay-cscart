<?php
/**
 * Regression test for STRIX-14727: Razorpay processor params must be read and
 * written per payment method, never per processor.
 *
 * Runs the plugin's own SQL against an in-memory SQLite database, with CS-Cart's
 * db_* helpers stubbed to translate ?:, ?i, ?s and ?l the way CS-Cart does.
 *
 * Usage: php tests/ProcessorParamsScopeTest.php
 */

define('BOOTSTRAP', true);

$root = dirname(__DIR__);
$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['runtime_company_id'] = 0;

// --- CS-Cart stubs --------------------------------------------------------

function rzp_test_sql($query, array $args)
{
    $query = str_replace('?:', 'cscart_', $query);

    return preg_replace_callback('/\?([isl])/', function ($m) use (&$args) {
        $value = array_shift($args);
        if ($m[1] === 'i') {
            return (string) (int) $value;
        }
        return $GLOBALS['pdo']->quote((string) $value);
    }, $query);
}

function db_query($query, ...$args)
{
    return $GLOBALS['pdo']->exec(rzp_test_sql($query, $args));
}

function db_get_row($query, ...$args)
{
    $row = $GLOBALS['pdo']->query(rzp_test_sql($query, $args))->fetch(PDO::FETCH_ASSOC);
    return $row === false ? [] : $row;
}

function db_get_field($query, ...$args)
{
    $value = $GLOBALS['pdo']->query(rzp_test_sql($query, $args))->fetchColumn();
    return $value === false ? '' : $value;
}

function db_get_array($query, ...$args)
{
    return $GLOBALS['pdo']->query(rzp_test_sql($query, $args))->fetchAll(PDO::FETCH_ASSOC);
}

function fn_get_runtime_company_id()
{
    return $GLOBALS['runtime_company_id'];
}

// --- Fixture --------------------------------------------------------------

function rzp_test_reset_fixture()
{
    $pdo = $GLOBALS['pdo'];
    $pdo->exec('DROP TABLE IF EXISTS cscart_payment_processors');
    $pdo->exec('DROP TABLE IF EXISTS cscart_payments');
    $pdo->exec('CREATE TABLE cscart_payment_processors (processor_id INTEGER PRIMARY KEY, processor TEXT)');
    $pdo->exec('CREATE TABLE cscart_payments (payment_id INTEGER PRIMARY KEY, company_id INTEGER, processor_id INTEGER, processor_params TEXT)');
    $pdo->exec("INSERT INTO cscart_payment_processors VALUES (3, 'PayPal'), (7, 'Razorpay')");

    $insert = $pdo->prepare('INSERT INTO cscart_payments VALUES (?, ?, ?, ?)');
    $insert->execute([1, 0, 7, serialize(['key_id' => 'rzp_live_MARKETPLACE', 'key_secret' => 'MARKETPLACE_SECRET', 'webhook_secret' => 'MARKETPLACE_WEBHOOK'])]);
    $insert->execute([2, 5, 7, serialize(['key_id' => 'rzp_live_VENDOR', 'key_secret' => 'VENDOR_SECRET', 'webhook_secret' => 'VENDOR_WEBHOOK'])]);
    $insert->execute([3, 5, 3, serialize(['paypal' => 'untouched'])]);
    $GLOBALS['runtime_company_id'] = 0;
}

function rzp_test_params($paymentId)
{
    $raw = $GLOBALS['pdo']->query('SELECT processor_params FROM cscart_payments WHERE payment_id = ' . (int) $paymentId)->fetchColumn();
    return unserialize($raw);
}

// --- Assertions -----------------------------------------------------------

$failures = 0;
$passes = 0;

function check($label, $condition)
{
    global $failures, $passes;
    if ($condition) {
        $passes++;
        echo "  PASS  $label\n";
    } else {
        $failures++;
        echo "  FAIL  $label\n";
    }
}

$common = $root . '/app/payments/razorpay/razorpay_common.inc';
require_once $common;

// --- Helpers scoped to one payment method ---------------------------------

echo "Scoped helpers in razorpay_common.inc\n";
$haveHelpers = function_exists('fn_rzp_get_payment_processor_params')
    && function_exists('fn_rzp_update_payment_processor_params')
    && function_exists('fn_rzp_can_manage_payment');
check('scoped helper functions exist', $haveHelpers);

if ($haveHelpers) {
    rzp_test_reset_fixture();
    $vendor = fn_rzp_get_payment_processor_params(2);
    check('read returns the requested method, not the last Razorpay row', $vendor['key_id'] === 'rzp_live_VENDOR');
    $market = fn_rzp_get_payment_processor_params(1);
    check('read returns the marketplace method when asked for it', $market['webhook_secret'] === 'MARKETPLACE_WEBHOOK');
    check('read of a non-Razorpay method returns nothing', fn_rzp_get_payment_processor_params(3) === []);
    check('read of a missing method returns nothing', fn_rzp_get_payment_processor_params(99) === []);

    rzp_test_reset_fixture();
    fn_rzp_update_payment_processor_params(2, ['key_id' => 'rzp_live_ATTACKER', 'key_secret' => 'X', 'webhook_secret' => 'ATTACKER_WEBHOOK']);
    check('write changes the targeted method', rzp_test_params(2)['key_id'] === 'rzp_live_ATTACKER');
    check('write leaves the other Razorpay method alone', rzp_test_params(1)['key_id'] === 'rzp_live_MARKETPLACE');
    check('write leaves the other webhook secret alone', rzp_test_params(1)['webhook_secret'] === 'MARKETPLACE_WEBHOOK');

    rzp_test_reset_fixture();
    fn_rzp_update_payment_processor_params(3, ['key_id' => 'rzp_live_ATTACKER']);
    check('write refuses a non-Razorpay payment method', rzp_test_params(3) === ['paypal' => 'untouched']);

    rzp_test_reset_fixture();
    check('root admin may manage any Razorpay method', fn_rzp_can_manage_payment(1) && fn_rzp_can_manage_payment(2));
    $GLOBALS['runtime_company_id'] = 5;
    check('company admin may manage its own method', fn_rzp_can_manage_payment(2));
    check('company admin may not manage another company\'s method', fn_rzp_can_manage_payment(1) === false);
    check('nobody may manage a non-Razorpay method', fn_rzp_can_manage_payment(3) === false);
    check('nobody may manage a missing method', fn_rzp_can_manage_payment(0) === false);
}

// --- No processor-wide reads or writes left in the plugin -----------------

echo "Plugin source\n";
$controller = file_get_contents($root . '/app/controllers/backend/razorpay.php');
$storefront = file_get_contents($root . '/app/payments/razorpay.php');
$template   = file_get_contents($root . '/design/backend/templates/views/payments/components/cc_processors/razorpay/razorpay.tpl');

check('admin save no longer updates every row of the processor',
    preg_match('/UPDATE \?:payments SET processor_params=\?s WHERE processor_id = \?i\'/', $controller) === 0);
check('admin read no longer scans the whole payments table',
    strpos($controller, "db_get_array('SELECT * FROM ?:payments')") === false);
check('admin save reads the payment method id from the request',
    preg_match('/\$_REQUEST\[\'payment_id\'\]/', $controller) === 1);
check('checkout no longer picks the first Razorpay row',
    strpos($storefront, 'SELECT payment_id FROM ?:payments WHERE processor_id=?i') === false);
check('checkout writes to the order\'s own payment method',
    strpos($storefront, "\$order_info['payment_id']") !== false);
check('admin form sends the payment method id',
    preg_match('/payment_id\s*:\s*\'\{\$payment_id\}\'/', $template) === 1);

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
