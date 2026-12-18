<?php

/**
 * PHPStan bootstrap: PrestaShop constants and class aliases ("Product" is really "ProductCore").
 */

declare(strict_types=1);

$root = dirname(__DIR__) . '/.cache/prestashop';
foreach ([
    '_PS_VERSION_' => '8.1.7',
    '_PS_ROOT_DIR_' => $root,
    '_PS_MODULE_DIR_' => $root . '/modules/',
    '_PS_MAIL_DIR_' => $root . '/mails/',
    '_DB_PREFIX_' => 'ps_',
    '_DB_NAME_' => 'prestashop',
    '_MYSQL_ENGINE_' => 'InnoDB',
    '_PS_ADMIN_PROFILE_' => 1,
    '_PS_CORE_DIR_' => $root,
    '_PS_CACHE_DIR_' => $root . '/var/cache/',
] as $name => $value) {
    defined($name) || define($name, $value);
}

require_once $root . '/vendor/autoload.php';

// PrestaShop generates these empty subclasses at runtime.
spl_autoload_register(static function (string $class) use ($root): void {
    static $files = null;
    if (str_contains($class, '\\')) {
        return;
    }
    if (null === $files) {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/classes', FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[$file->getBasename('.php')] = $file->getPathname();
        }
    }
    $name = str_ends_with($class, 'Core') ? substr($class, 0, -4) : $class;
    if (!isset($files[$name])) {
        return;
    }
    require_once $files[$name];
    if ($name === $class && !class_exists($class, false) && class_exists($class . 'Core', false)) {
        $abstract = (new ReflectionClass($class . 'Core'))->isAbstract() ? 'abstract ' : '';
        eval($abstract . 'class ' . $class . ' extends ' . $class . 'Core {}');
    }
});
