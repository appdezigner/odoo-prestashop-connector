<?php

/**
 * Local rehearsal of the PrestaShop validator (https://validator.prestashop.com) on build/odooconnector.zip.
 *
 * Covers the checks listed in its public changelog that need no PrestaShop sources. Code style and
 * compatibility are checked by PHP-CS-Fixer (.php-cs-fixer.module.php) and PHPStan (phpstan-module.neon.dist).
 *
 * Usage: php bin/validate.php [file.zip]
 */

declare(strict_types=1);

$file = $argv[1] ?? dirname(__DIR__) . '/build/odooconnector.zip';
$zip = new ZipArchive();
if (true !== $zip->open($file)) {
    fwrite(STDERR, "Cannot open $file\n");
    exit(1);
}

$name = basename($file, '.zip');
$files = [];
for ($i = 0; $i < $zip->numFiles; ++$i) {
    $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
}

$errors = [];
$error = static function (string $path, string $message) use (&$errors): void {
    $errors[] = "$path: $message";
};

// --- Structure ---
foreach (["$name.php", 'logo.png', 'index.php', '.htaccess', 'composer.json', 'config/index.php'] as $required) {
    isset($files["$name/$required"]) || $error($required, 'missing');
}
$directories = [];
foreach (array_keys($files) as $path) {
    str_starts_with($path, "$name/") || $error($path, "outside of the $name folder");
    for ($directory = dirname($path); '.' !== $directory; $directory = dirname($directory)) {
        $directories[$directory] = true;
    }
    1 === preg_match('#(^|/)(\.git|\.idea|__MACOSX|\.DS_Store|Thumbs\.db|node_modules|tests?)(/|$)#i', $path) && $error($path, 'development file');
}
foreach (array_keys($directories) as $directory) {
    isset($files["$directory/index.php"]) || $error($directory, 'no index.php');
}
$main = $files["$name/$name.php"] ?? '';
foreach (['name', 'tab', 'version', 'author', 'need_instance', 'bootstrap', 'ps_versions_compliancy', 'displayName', 'description', 'confirmUninstall'] as $property) {
    str_contains($main, "\$this->$property") || $error("$name.php", "\$this->$property is not set");
}

// --- Every file of the module itself ---
foreach ($files as $path => $content) {
    // A path of the build machine has no place in a public archive.
    1 === preg_match('#[A-Z]:[\\\\/]+(Program Files|Users)|/(home|Users)/[a-z]#', $content) && $error($path, 'contains a local path');
    if (str_starts_with($path, "$name/vendor/")) {
        continue;
    }
    $isPhp = str_ends_with($path, '.php');
    $isPhp && !str_starts_with($content, "<?php\n/**") && $error($path, 'the header must start on the second line');
    if ($isPhp || str_ends_with($path, '.twig')) {
        foreach (['@author', '@copyright', '@license'] as $tag) {
            str_contains(substr($content, 0, 1200), $tag) || $error($path, "no $tag in the header");
        }
    }
    if (!$isPhp || str_ends_with($path, '/index.php')) {
        continue;
    }
    str_contains($content, "defined('_PS_VERSION_')") || $error($path, 'no _PS_VERSION_ check');
    $code = '';
    foreach (token_get_all($content) as $token) {
        if (is_array($token) && T_INLINE_HTML === $token[0]) {
            $error($path, 'HTML outside of PHP');
        }
        // Comments and strings are not calls.
        $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING], true) ? ' ' : $token[1]) : $token;
    }
    foreach ([
        '/(?<![\w>:])(eval|serialize|unserialize|var_dump|print_r|var_export|die|shell_exec|passthru|system|popen|proc_open|base64_decode|create_function)\s*\(/' => 'forbidden function',
        '/\$_(GET|POST|REQUEST|COOKIE|SERVER)\b/' => 'superglobal, use Tools::getValue()',
        '/(?<!&)@\s*[a-z_\\\\$]/i' => 'error suppression',
        '/GuzzleHttp|Swift_|League\\\\Tactician|FrameworkExtraBundle|PrestaShopBundle\\\\Security\\\\Annotation/' => 'library removed in PrestaShop 9',
        '/(?<![\w$])\\\\?Context::getContext/' => 'class Context, use LegacyContext',
        '/\bFrameworkBundleAdminController\b/' => 'deprecated in PrestaShop 9',
        '/(?<![\w\'])_NEW_COOKIE_KEY_(?![\w\'])/' => 'constant unknown to static analysis',
        '/_THEME_NAME_|PS_LEGACY_IMAGES|PS_HIGHT_DPI|displaySearch\b/' => 'removed in PrestaShop 9',
    ] as $pattern => $message) {
        1 === preg_match($pattern, $code, $match) && $error($path, $message . ' (' . trim($match[0]) . ')');
    }
}

sort($errors);
echo implode(PHP_EOL, $errors), $errors ? PHP_EOL : '';
printf('%d files checked, %d problem(s)' . PHP_EOL, count($files), count($errors));
exit($errors ? 1 : 0);
