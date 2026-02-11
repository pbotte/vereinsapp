<?php
error_reporting(E_ALL);
ini_set('display_errors', '1');

header('Content-Type: text/plain; charset=utf-8');

echo "PHP Version: " . PHP_VERSION . "\n";
echo "SAPI: " . PHP_SAPI . "\n";
echo "Loaded php.ini: " . (php_ini_loaded_file() ?: 'none') . "\n";
echo "display_errors: " . ini_get('display_errors') . "\n";
echo "error_reporting: " . ini_get('error_reporting') . "\n";

echo "\nExtensions:\n";
$ext = array('pdo', 'pdo_mysql', 'mbstring', 'json', 'openssl');
foreach ($ext as $name) {
    echo ' - ' . $name . ': ' . (extension_loaded($name) ? 'yes' : 'no') . "\n";
}

echo "\nPaths:\n";
echo 'cwd: ' . getcwd() . "\n";
echo '__DIR__: ' . __DIR__ . "\n";

echo "\nQuick include check:\n";
if (is_file(__DIR__ . '/bootstrap.php')) {
    echo "bootstrap.php exists\n";
} else {
    echo "bootstrap.php missing\n";
}
