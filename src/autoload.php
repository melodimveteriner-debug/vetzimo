<?php
declare(strict_types=1);

/**
 * Ortak sınıf yükleyici: web isteği, cron ve arka plan görevleri (bin/*.php) aynı kuralla çalışır.
 * Elle yazılmış require listelerinde unutulan bir sınıf (ör. DemoSeed) artık "Class not found" hatası vermez;
 * mevcut require_once satırları aynen kalır, bu yükleyici yalnız eksik kalan sınıfta devreye girer.
 */
if (!defined('VETZIMO_AUTOLOAD')) {
    define('VETZIMO_AUTOLOAD', true);
    spl_autoload_register(static function (string $class): void {
        $prefix = 'VetNet\\Cpanel\\';
        if (!str_starts_with($class, $prefix)) return;
        $name = substr($class, strlen($prefix));
        if ($name === '' || !preg_match('/\A[A-Za-z0-9_]+\z/', $name)) return;
        $file = __DIR__.'/'.$name.'.php';
        if (is_file($file)) require_once $file;
    });
}
