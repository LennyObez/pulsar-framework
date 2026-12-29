<?php

declare(strict_types=1);

/**
 * Compiles every PHP file that the framework ships, without running any, and refuses any message of PHP while it does:
 * templates, settings and scripts are read by no analyser. The files of a scaffolding pack are filled in by its installer
 * first. Usage: [DIR...], by default the whole package. Exit: 0 silent, 1 a message, 2 nothing judged.
 */

use Pulsar\Console\Command\NewProject\PackInstaller;
use Pulsar\Console\Command\NewProject\PackLoader;
use Pulsar\Console\Output\BufferedOutput;

require_once __DIR__ . '/../../vendor/autoload.php';

/** What is no part of the package, or holds files that are wrong on purpose. So is every hidden folder. */
const LEFT_OUT = ['node_modules', 'tests', 'var', 'vendor'];

/** Files for one process: their names fit in a command line of Windows. */
const FILES_AT_A_TIME = 150;

/**
 * @return Generator<int, string>
 */
function phpFilesIn(string $directory): Generator
{
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => !$file->isLink()
            && !in_array($file->getFilename(), LEFT_OUT, true)
            && !($file->isDir() && str_starts_with($file->getFilename(), '.')),
    ));

    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            yield $file->getPathname();
        }
    }
}

/**
 * Compiles files in a process of their own. Short tags are on, as they are in a PHP without settings: a template must not
 * change its meaning with them.
 *
 * @param list<string> $files
 *
 * @return list<string> What PHP says of them
 */
function messagesOf(array $files): array
{
    $settings = ['-d', 'error_reporting=-1', '-d', 'display_errors=1', '-d', 'log_errors=0', '-d', 'html_errors=0', '-d', 'short_open_tag=1'];
    $output = tmpfile();
    $process = $output === false ? false : proc_open([PHP_BINARY, '-n', ...$settings, '-l', ...$files], [1 => $output, 2 => $output], $pipes);

    if ($output === false || $process === false) {
        return ['PHP cannot be started'];
    }

    proc_close($process);
    rewind($output);

    $messages = [];
    $silent = 0;

    foreach (preg_split('/\R/', (string) stream_get_contents($output)) ?: [] as $line) {
        if (str_starts_with($line, 'No syntax errors detected in ')) {
            $silent++;
        } elseif (trim($line) !== '' && !str_starts_with($line, 'Errors parsing ') && $line !== 'Stack trace:' && $line !== '#0 {main}') {
            $messages[] = $line;
        }
    }

    // PHP that stops half way says nothing of the files that it did not reach.
    if ($messages === [] && $silent !== count($files)) {
        $messages[] = sprintf('PHP judged %d of %d files, from %s on', $silent, count($files), $files[$silent] ?? $files[0]);
    }

    return $messages;
}

$root = dirname(__DIR__, 2);
$directories = array_values(array_filter(array_slice($argv ?? [], 1), is_string(...)));
$isWholePackage = $directories === [];
$packs = $root . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'packs' . DIRECTORY_SEPARATOR;
$files = [];

foreach ($isWholePackage ? [$root] : $directories as $directory) {
    if (!is_dir($directory)) {
        fwrite(STDERR, sprintf("Not a directory: %s\n", $directory));

        exit(2);
    }

    foreach (phpFilesIn($directory) as $file) {
        // A pack is a template: its files are judged below, as its installer writes them.
        if (!$isWholePackage || !str_starts_with($file, $packs)) {
            $files[] = $file;
        }
    }
}

$projects = null;

if ($isWholePackage) {
    $projects = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pulsar-packs-' . bin2hex(random_bytes(6));
    $loader = new PackLoader();

    foreach ($loader->available() as $pack) {
        $project = $projects . DIRECTORY_SEPARATOR . $pack;
        mkdir($project, 0o700, true);
        new PackInstaller($loader)->install($pack, 'My Project', $project, new BufferedOutput());
        $written = [...phpFilesIn($project)];

        if ($written === []) {
            fwrite(STDERR, sprintf("The pack %s writes no PHP file, so it was not judged.\n", $pack));

            exit(2);
        }

        $files = [...$files, ...$written];
    }
}

if ($files === []) {
    fwrite(STDERR, sprintf("No PHP file in %s, so nothing was judged.\n", implode(', ', $directories)));

    exit(2);
}

/** @var list<string> $findings */
$findings = [];

foreach (array_chunk($files, FILES_AT_A_TIME) as $some) {
    $findings = [...$findings, ...messagesOf($some)];
}

if ($projects !== null) {
    $written = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($projects, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($written as $entry) {
        if ($entry instanceof SplFileInfo) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
    }

    rmdir($projects);
}

if ($findings !== []) {
    fwrite(STDERR, sprintf(
        "PHP %s has something to say about the %d files that the framework ships:\n  - %s\n",
        PHP_VERSION,
        count($files),
        implode("\n  - ", $findings),
    ));

    exit(1);
}

printf("OK: %d files compile on PHP %s without a message.\n", count($files), PHP_VERSION);

exit(0);
