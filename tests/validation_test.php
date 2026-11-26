<?php
/** CLI unit tests for the password and contact-number policies.  Run: php tests/validation_test.php */
if (PHP_SAPI !== 'cli') { exit('CLI only'); }
$_SERVER['SCRIPT_NAME'] = '/tests/validation_test.php';
require __DIR__ . '/../inc/bootstrap.php';
$pass = 0; $fail = 0;
function t($name, $cond) { global $pass, $fail; if ($cond) { $pass++; echo "  ok   $name\n"; } else { $fail++; echo "  FAIL $name\n"; } }

echo "Password policy\n";
foreach (['Campus@123', 'CampusConnect@1', 'a1!aaaaa', 'Pässw0rd!ñ'] as $p) t("accepts $p", password_error($p) === null);
t('rejects Abcdefg1 (no special)', password_error('Abcdefg1') !== null);
t('rejects Campus@ (short, no digit)', password_error('Campus@') !== null);
t('rejects "Campus@ 123" (whitespace)', password_error('Campus@ 123') !== null);
t('rejects 7 chars Ab1!xyz', password_error('Ab1!xyz') !== null);
t('rejects no digit Campus@@@', password_error('Campus@@@') !== null);
t('rejects empty', password_error('') !== null);
t('rejects tab char', password_error("Camp@1\tus") !== null);
t('rejects trailing newline', password_error("Campus@123\n") !== null);
t('rejects invalid UTF-8', password_error("Camp\xff@123abc") !== null);
t('does not trim (leading space rejected, not stripped)', password_error(' Campus@123') !== null);
t('uppercase/lowercase not required', password_error('campus@123') === null);
t('message: length', str_contains(password_error('A1!'), '8 characters'));
t('message: number', str_contains(password_error('Campus@@@'), 'number'));
t('message: special', str_contains(password_error('Abcdefg1'), 'special'));
t('regex equivalent to spec on samples', (function () {
    foreach (['Campus@123', 'Abcdefg1', 'Campus@', 'CampusConnect@1', 'Campus@ 123'] as $p)
        if ((password_error($p) === null) !== (bool) preg_match('/^(?=.*[0-9])(?=.*[^A-Za-z0-9\s])\S{8,}$/', $p)) return false;
    return true; })());

echo "Contact number (11 digits)\n";
t('accepts 09171234567', contact_error('09171234567') === null);
t('accepts leading zeros 00000000000', contact_error('00000000000') === null);
t('rejects 10 digits 0917123456', contact_error('0917123456') !== null);
t('rejects 12 digits 091712345678', contact_error('091712345678') !== null);
t('rejects letters 09171ABC567', contact_error('09171ABC567') !== null);
t('rejects hyphen 09171-234567', contact_error('09171-234567') !== null);
t('rejects spaces "0917 123 4567"', contact_error('0917 123 4567') !== null);
t('rejects +63 prefix', contact_error('+639171234567') !== null);
t('rejects leading space (not trimmed)', contact_error(' 09171234567') !== null);
t('rejects trailing newline', contact_error("09171234567\n") !== null);
t('rejects trailing space', contact_error('09171234567 ') !== null);
t('rejects empty (caller decides if optional)', contact_error('') !== null);
t('rejects Arabic-Indic digits', contact_error('٠٩١٧١٢٣٤٥٦٧') !== null);
t('rejects fullwidth digits', contact_error('０９１７１２３４５６７') !== null);
t('rejects SQL-ish', contact_error("0917123456'; --") !== null);
t('length message', str_contains(contact_error('0917123456'), '11 digits'));
t('charset message', str_contains(contact_error('09171ABC567'), 'digits only'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
