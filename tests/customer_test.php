<?php
// Checks how phone numbers are matched to customers. Run:  php tests/customer_test.php
declare(strict_types=1);

require __DIR__ . '/../app/lib/http.php';
require __DIR__ . '/../app/lib/validate.php';
require __DIR__ . '/../app/lib/customers.php';

$failures = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "  ok   $name\n";
    } else {
        $failures++;
        echo "  FAIL $name: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
}

check('plain mobile', phone_key('0771234567'), '771234567');
check('with spaces', phone_key('077 123 4567'), '771234567');
check('with dashes', phone_key('077-123-4567'), '771234567');
check('+94 form', phone_key('+94 77 123 4567'), '771234567');
check('94 without plus', phone_key('94771234567'), '771234567');
check('without leading 0', phone_key('771234567'), '771234567');
check('landline', phone_key('011 234 5678'), '112345678');
check('label after number', phone_key('0771234567 (WhatsApp)'), '771234567');
check('two numbers on two lines', phone_keys("0701234567\n0771234567 (WhatsApp)"), ['701234567', '771234567']);
check('two numbers on one line', phone_keys('0701234567 0771234567'), ['701234567', '771234567']);
check('two numbers with slash', phone_keys('070 123 4567 / 077 123 4567'), ['701234567', '771234567']);
check('first number is the key', phone_key("0701234567\n0771234567"), '701234567');
check('same number twice counted once', phone_keys("0771234567\n+94771234567"), ['771234567']);
check('too short = no customer', phone_key('12345'), null);
check('empty = walk-in', phone_key(''), null);
check('null = walk-in', phone_key(null), null);
check('text only = walk-in', phone_key('no phone'), null);

echo $failures === 0 ? "All tests passed.\n" : "$failures test(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
