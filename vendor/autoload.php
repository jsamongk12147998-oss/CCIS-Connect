<?php
/**
 * Minimal PSR-4 autoloader for the bundled dependencies (no Composer needed on XAMPP).
 * If you prefer Composer, run `composer install` in the project root instead: composer.json
 * declares the same packages and Composer's own vendor/autoload.php will replace this file.
 */
spl_autoload_register(static function (string $class): void {
    static $map = [
        'chillerlan\\Authenticator\\' => __DIR__ . '/chillerlan/php-authenticator/src/',
        'chillerlan\\QRCode\\'        => __DIR__ . '/chillerlan/php-qrcode/src/',
        'chillerlan\\Settings\\'      => __DIR__ . '/chillerlan/php-settings-container/src/',
        'ParagonIE\\ConstantTime\\'   => __DIR__ . '/paragonie/constant_time_encoding/src/',
        'PHPMailer\\PHPMailer\\'      => __DIR__ . '/phpmailer/phpmailer/src/',
    ];
    foreach ($map as $prefix => $dir) {
        if (strncmp($class, $prefix, strlen($prefix)) === 0) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
