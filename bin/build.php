<?php

/**
 * Builds the installable module: build/odooconnector.zip
 *
 * Usage: php bin/build.php [path/to/php-scoper.phar]
 * Needs Composer. php-scoper is downloaded to .cache/ when no path is given.
 */

declare(strict_types=1);

const SCOPER_URL = 'https://github.com/humbug/php-scoper/releases/download/0.18.18/php-scoper.phar';

$root = dirname(__DIR__);
$work = $root . '/build/work';
$scoped = $root . '/build/scoped';
$zipFile = $root . '/build/odooconnector.zip';

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function run(string $command, string $directory): void
{
    echo '> ', $command, PHP_EOL;
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $directory);
    if (!is_resource($process) || 0 !== proc_close($process)) {
        fail('Command failed.');
    }
}

function remove(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            remove($path . '/' . $entry);
        }
        rmdir($path);
    } elseif (file_exists($path)) {
        unlink($path);
    }
}

/**
 * @return list<string> paths relative to $directory
 */
function files(string $directory, array $skip = []): array
{
    $files = [];
    foreach (array_diff(scandir($directory) ?: [], ['.', '..', ...$skip]) as $entry) {
        if (is_dir($directory . '/' . $entry)) {
            foreach (files($directory . '/' . $entry) as $file) {
                $files[] = $entry . '/' . $file;
            }
        } else {
            $files[] = $entry;
        }
    }

    return $files;
}

$scoper = $argv[1] ?? $root . '/.cache/php-scoper.phar';
if (!is_file($scoper)) {
    @mkdir(dirname($scoper), 0777, true);
    echo 'Downloading php-scoper...', PHP_EOL;
    copy(SCOPER_URL, $scoper) || fail('Download failed.');
}

// 1. Clean copy of the module.
remove($work);
remove($scoped);
foreach (files($root . '/module/odooconnector', ['vendor', 'composer.lock']) as $file) {
    @mkdir(dirname($work . '/' . $file), 0777, true);
    copy($root . '/module/odooconnector/' . $file, $work . '/' . $file) || fail('Copy failed: ' . $file);
}
copy($root . '/LICENSE', $work . '/LICENSE') || fail('LICENSE is missing.');
$composer = json_decode((string) file_get_contents($work . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$composer['repositories'][0]['url'] = $root . '/packages/*';
$composer['config']['autoloader-suffix'] = 'OdooConnectorModule';
file_put_contents($work . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

// 2. Production dependencies, prefixed.
run('composer install --no-dev --no-interaction --no-progress --quiet', $work);
remove($work . '/composer.lock');
foreach (glob($work . '/vendor/appdezigner/*/tests') ?: [] as $tests) {
    remove($tests);
}
run(sprintf(
    '%s %s add-prefix --force --quiet --no-interaction --working-dir=%s --config=%s --output-dir=%s',
    escapeshellarg(PHP_BINARY),
    escapeshellarg($scoper),
    escapeshellarg($work),
    escapeshellarg($root . '/scoper.inc.php'),
    escapeshellarg($scoped),
), $work);

// php-scoper reprints the code it reads. The module's own files are restored as written, formatting
// and comments included: only the names of the prefixed libraries change.
foreach (files($work, ['vendor']) as $file) {
    $content = (string) file_get_contents($work . '/' . $file);
    if (str_ends_with($file, '.php')) {
        $content = (string) preg_replace('/(?<![\w\\\\])(\\\\?)(AppDezigner|Psr)\\\\/', '$1OdooConnectorVendor\\\\$2\\\\', $content);
        // The new names change the alphabetical order of the imports.
        $content = (string) preg_replace_callback('/(?:^use [^\n]+;\n)+/m', static function (array $block): string {
            $lines = explode("\n", rtrim($block[0]));
            usort($lines, static fn (string $a, string $b): int => strcasecmp(strtr($a, '\\;', '  '), strtr($b, '\\;', '  ')));

            return implode("\n", $lines) . "\n";
        }, $content);
    }
    // Also brings back the files php-scoper leaves out, such as .htaccess.
    file_put_contents($scoped . '/' . $file, $content);
}
run('composer dump-autoload --no-dev --classmap-authoritative --no-interaction --quiet', $scoped);

// Build-time data: it describes this machine, and nothing reads it once installed.
remove($scoped . '/vendor/composer/installed.json');
copy($root . '/module/odooconnector/composer.json', $scoped . '/composer.json');
$published = json_decode((string) file_get_contents($scoped . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
unset($published['require']['appdezigner/connector-core'], $published['require']['appdezigner/odoo-client'], $published['repositories']);
file_put_contents($scoped . '/composer.json', json_encode($published, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

// 3. PrestaShop asks for an index.php in every folder.
$index = <<<'PHP'
    <?php
    /**
     * Odoo Connector for PrestaShop.
     *
     * @author    AppDezigner <https://appdezigner.com>
     * @copyright AppDezigner
     * @license   https://opensource.org/licenses/MIT MIT
     */
    header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');

    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');

    header('Location: ../');
    exit;

    PHP;
$directories = ['.' => true];
foreach (files($scoped) as $file) {
    for ($directory = dirname($file); '.' !== $directory; $directory = dirname($directory)) {
        $directories[$directory] = true;
    }
}
foreach (array_keys($directories) as $directory) {
    if (!is_file("$scoped/$directory/index.php")) {
        file_put_contents("$scoped/$directory/index.php", $index);
    }
}

// 4. Zip.
remove($zipFile);
$zip = new ZipArchive();
true === $zip->open($zipFile, ZipArchive::CREATE) || fail('The zip cannot be created.');
$count = 0;
foreach (files($scoped) as $file) {
    $zip->addFile($scoped . '/' . $file, 'odooconnector/' . $file);
    ++$count;
}
$zip->close() || fail('The zip cannot be written.');
remove($work);
remove($scoped);
printf('build/odooconnector.zip: %d files, %d KB' . PHP_EOL, $count, filesize($zipFile) / 1024);
