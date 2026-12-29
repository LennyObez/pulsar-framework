<?php

declare(strict_types=1);

/**
 * Loads every class that the framework ships and refuses any message of PHP while it does: what a new line of
 * PHP deprecates in a declaration shows up here, and not in the log of an application. Usage: [DIR...], by
 * default src and the src of each extension. Exit: 0 silent, 1 a message or a broken class, 2 nothing judged.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

/**
 * The names that a file declares, and whether the file returns an object of a class without a name, as a
 * migration does.
 *
 * @return array{names: list<string>, returnsObject: bool}
 */
function declarationsOf(string $source): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn(PhpToken $token): bool => !$token->isIgnorable()));
    $namespace = '';
    $names = [];
    $returnsObject = false;

    foreach ($tokens as $index => $token) {
        $next = $tokens[$index + 1] ?? null;

        if ($token->is(T_NAMESPACE) && $next !== null && $next->is([T_STRING, T_NAME_QUALIFIED])) {
            $namespace = $next->text . '\\';
        } elseif ($token->is(T_RETURN) && $next !== null && $next->is(T_NEW)) {
            $class = $tokens[$index + 2] ?? null;
            $returnsObject = $returnsObject || ($names === [] && $class !== null && $class->is([T_CLASS, T_READONLY, T_FINAL]));
        } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $next !== null && $next->is(T_STRING)
            && ($index === 0 || !$tokens[$index - 1]->is([T_DOUBLE_COLON, T_NEW]))) {
            $names[] = $namespace . $next->text;
        }
    }

    return ['names' => $names, 'returnsObject' => $returnsObject];
}

/** What PHP says of a parent, an interface or a trait that nobody can load. */
const NOT_FOUND = '/\A(?:Class|Interface|Trait|Enum) "([^"]++)" not found\z/';

$root = dirname(__DIR__, 2);
$directories = array_values(array_filter(array_slice($argv ?? [], 1), is_string(...)));

if ($directories === []) {
    $directories = [
        $root . '/src',
        ...(glob($root . '/extensions/*/src', GLOB_ONLYDIR) ?: []),
        ...(glob($root . '/extensions/*/*/src', GLOB_ONLYDIR) ?: []),
    ];
}

/** @var array<string, string> $classes name => file */
$classes = [];

/** @var list<string> $objects files that return an object */
$objects = [];
$roots = [];

foreach ($directories as $directory) {
    $path = realpath($directory);

    if ($path === false || !is_dir($path)) {
        fwrite(STDERR, sprintf("Not a directory: %s\n", $directory));

        exit(2);
    }

    $roots[] = $path . DIRECTORY_SEPARATOR;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $declared = declarationsOf((string) file_get_contents($file->getPathname()));

        foreach ($declared['names'] as $name) {
            $classes[$name] = $file->getPathname();
        }

        if ($declared['names'] === [] && $declared['returnsObject']) {
            $objects[] = $file->getPathname();
        }
    }
}

if ($classes === [] && $objects === []) {
    fwrite(STDERR, sprintf("No class in %s, so nothing was judged.\n", implode(', ', $directories)));

    exit(2);
}

/** @var list<string> $findings */
$findings = [];

/** @var array<string, string> $lacks file => the name it could not find */
$lacks = [];

error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$findings, $roots): bool {
    // A deprecation that a class announces itself is the framework's word, not PHP's.
    if ($level !== E_USER_DEPRECATED && array_any($roots, static fn(string $root): bool => str_starts_with($file, $root))) {
        $findings[] = sprintf('%s:%d %s', $file, $line, $message);
    }

    return true;
});

/**
 * Runs a file once, and remembers what it could not find: PHP does not run it a second time.
 */
$load = static function (string $file) use (&$lacks): void {
    if (isset($lacks[$file])) {
        throw new Error(sprintf('Class "%s" not found', $lacks[$file]));
    }

    try {
        require_once $file;
    } catch (Error $error) {
        if (preg_match(NOT_FOUND, $error->getMessage(), $parts) === 1) {
            $lacks[$file] = $parts[1];
        }

        throw $error;
    }
};

spl_autoload_register(static function (string $name) use ($classes, $load): void {
    if (isset($classes[$name])) {
        $load($classes[$name]);
    }
}, prepend: true);

/** @var array<string, int> $absent a name from outside the framework => how many classes need it */
$absent = [];

$judge = static function (string $what, Closure $attempt) use (&$findings, &$absent): void {
    try {
        if ($attempt() === false) {
            $findings[] = sprintf('%s is not there once its file is loaded', $what);
        }
    } catch (Throwable $failure) {
        if (preg_match(NOT_FOUND, $failure->getMessage(), $parts) === 1 && !str_starts_with($parts[1], 'Pulsar\\')) {
            $absent[$parts[1]] = ($absent[$parts[1]] ?? 0) + 1;
        } else {
            $findings[] = sprintf('%s does not load: %s', $what, $failure->getMessage());
        }
    }
};

foreach ($classes as $name => $file) {
    $judge($name, static fn(): bool => class_exists($name) || interface_exists($name, false) || trait_exists($name, false));
}

foreach ($objects as $file) {
    $judge($file, static function () use ($file, $load): bool {
        $load($file);

        return true;
    });
}

restore_error_handler();
$count = count($classes) + count($objects);

foreach ($absent as $name => $users) {
    printf("%d class(es) need %s, which is not installed here, and were not judged.\n", $users, $name);
}

if ($findings !== []) {
    fwrite(STDERR, sprintf(
        "PHP %s has something to say about %d of the %d classes that the framework ships:\n  - %s\n",
        PHP_VERSION,
        count($findings),
        $count,
        implode("\n  - ", $findings),
    ));

    exit(1);
}

if (array_sum($absent) === $count) {
    fwrite(STDERR, "Not one class could be loaded, so nothing was judged.\n");

    exit(2);
}

printf("OK: %d classes load on PHP %s without a message.\n", $count - array_sum($absent), PHP_VERSION);

exit(0);
