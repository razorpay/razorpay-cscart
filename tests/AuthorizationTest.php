<?php
/**
 * Regression test for STRIX-14686: the razorpay.manage controller is not registered in
 * CS-Cart's admin permission schema, so the dispatcher authorises it for every admin.
 * It must require the payment-management privilege itself, before reading any submitted
 * credential.
 *
 * Source-level check (the controller's real behaviour depends on CS-Cart's permission
 * framework, exercised end-to-end separately). Usage: php tests/AuthorizationTest.php
 */

$root = dirname(__DIR__);
$controller = file_get_contents($root . '/app/controllers/backend/razorpay.php');

$failures = 0;
$passes = 0;
function check($label, $condition)
{
    global $failures, $passes;
    if ($condition) { $passes++; echo "  PASS  $label\n"; }
    else            { $failures++; echo "  FAIL  $label\n"; }
}

echo "razorpay.manage authorization\n";

$requiresPrivilege = preg_match(
    '/fn_check_permissions\(\s*[\'"]payments[\'"]\s*,\s*[\'"]manage[\'"]\s*,\s*[\'"]admin[\'"]/',
    $controller) === 1;
check('requires the payment-management privilege', $requiresPrivilege);

check('denies the request when the privilege is absent',
    strpos($controller, 'CONTROLLER_STATUS_DENIED') !== false);

// The privilege must be checked before any submitted credential is read.
$privilegePos = strpos($controller, 'fn_check_permissions');
$keyReadPos   = strpos($controller, "\$_REQUEST['keyid']");
check('privilege check runs before reading the submitted keys',
    $privilegePos !== false && $keyReadPos !== false && $privilegePos < $keyReadPos);

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
