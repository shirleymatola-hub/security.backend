<?php
$raw = file_get_contents('.env');
foreach (preg_split("/\r\n|\n|\r/", $raw) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
    [$k, $v] = explode('=', $line, 2);
    $k = trim($k); $v = trim($v);
    if (strlen($v) >= 2 && (($v[0] === '"' && str_ends_with($v, '"')) || ($v[0] === "'" && str_ends_with($v, "'")))) $v = substr($v, 1, -1);
    if (in_array($k, ['DB_HOST','DB_PORT','DB_USERNAME','DB_PASSWORD'], true)) { putenv($k.'='.$v); $_ENV[$k]=$v; $_SERVER[$k]=$v; }
}
putenv('APP_ENV=testing'); $_ENV['APP_ENV']='testing'; $_SERVER['APP_ENV']='testing';
putenv('DB_CONNECTION=pgsql'); $_ENV['DB_CONNECTION']='pgsql'; $_SERVER['DB_CONNECTION']='pgsql';
putenv('DB_DATABASE=smp_55a_descartavel_rw'); $_ENV['DB_DATABASE']='smp_55a_descartavel_rw'; $_SERVER['DB_DATABASE']='smp_55a_descartavel_rw';
putenv('SMP_TEST_DISPOSABLE_DB=1'); $_ENV['SMP_TEST_DISPOSABLE_DB']='1'; $_SERVER['SMP_TEST_DISPOSABLE_DB']='1';
$args = array_values(array_filter(array_slice($argv,1), fn($a) => $a !== '--' && $a !== '--disposable'));
$_SERVER['argv'] = array_merge(['vendor/bin/phpunit'], $args);
$_SERVER['argc'] = count($_SERVER['argv']);
require 'vendor/bin/phpunit';
