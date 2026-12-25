<?php

declare(strict_types=1);

/**
 * Fails when a Markdown file that git lists, untracked ones included, states a mutation threshold that
 * infection.json5 does not enforce (ADR-0042). The line is the unit: every percentage on it is judged.
 * Usage: [--root=DIR]. Exit codes: 0 agree, 1 disagree, 2 could not be read, never a pass.
 */

const CONFIG_RELATIVE = 'infection.json5';

/**
 * Paths whose MSI figures are a record of what was true on a date, not a claim
 * about the gate that runs today. A trailing slash means "everything under here".
 */
const RECORDS = ['CHANGELOG.md', 'ROADMAP.md'];

/**
 * @param array<string, list<mixed>|string|false> $options What getopt() returns.
 */
function mutation_gate_option(array $options, string $name, string $default): string
{
    $value = $options[$name] ?? null;

    return is_string($value) ? $value : $default;
}

/**
 * Run a command in the working tree and return its output, or null if it failed.
 *
 * `array_values`, because a variadic is not always a list: a named argument would
 * give it a string key, and proc_open would receive a map it cannot execute.
 */
function mutation_gate_run(string $cwd, string ...$command): ?string
{
    $process = proc_open(
        array_values($command),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
    );

    if (!is_resource($process)) {
        return null;
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($process) === 0 ? $stdout : null;
}

/**
 * Read one integer setting out of infection.json5, matching its key directly: JSON5 is not JSON, and two
 * integers do not earn a parser. A key that appears twice is refused rather than resolved, since two
 * values for one threshold is not a state with a right answer.
 */
function mutation_gate_setting(string $document, string $key): ?int
{
    $found = preg_match_all('/^\s*' . preg_quote($key, '/') . '\s*:\s*(\d+)\s*,?\s*$/mi', $document, $matches);

    if ($found === false || $found === 0) {
        return null;
    }

    if ($found > 1) {
        fwrite(STDERR, sprintf(
            '%s declares %s %d times. Two values for one threshold is not a configuration this '
            . "gate can compare a document against.\n",
            CONFIG_RELATIVE,
            $key,
            $found,
        ));

        exit(2);
    }

    return (int) $matches[1][0];
}

/**
 * Every threshold stated on one line: a number written as a percentage (`80%`) or introduced by a marker
 * (`>= 80`, `at 90`, `minimum: 90`), so "the 3,625 tests that cover them" states none. Neither does a
 * decimal: "the run reported 93.4% MSI" is a measurement somebody recorded, not a floor anybody set.
 *
 * @return list<int>
 */
function mutation_gate_thresholds_on(string $line): array
{
    // After a marker, `(?!\d|\.\d|%)` rejects a longer number and a decimal, but not a full stop:
    // "the gate is set at 70." is a claim. It leaves `80%` to the second alternative, which needs
    // no marker, so `Minimum: 80%` is counted once.
    $pattern = '/(?:>=|\x{2265}|>|at least|at|minimum(?:\s+of)?|min|minmsi|mincoveredmsi)\s*:?\s*(?<![\d.])(\d{1,3})(?!\d|\.\d|%)'
        . '|(?<![\d.])(\d{1,3})\s*%/iu';

    if (preg_match_all($pattern, $line, $matches, PREG_SET_ORDER) === false) {
        return [];
    }

    $thresholds = [];

    foreach ($matches as $match) {
        $value = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');

        if ($value === '') {
            continue;
        }

        $thresholds[] = (int) $value;
    }

    return $thresholds;
}

/**
 * The thresholds infection.json5 sets. One that sets neither is refused: nothing would be enforced.
 *
 * @return array{minCoveredMsi: int|null, minMsi: int|null}
 */
function mutation_gate_configured(string $root): array
{
    $configPath = $root . '/' . CONFIG_RELATIVE;

    if (!is_file($configPath)) {
        fwrite(STDERR, sprintf(
            "%s does not exist, so there is no configured threshold for any document to agree with.\n",
            CONFIG_RELATIVE,
        ));

        exit(2);
    }

    $config = file_get_contents($configPath);

    if ($config === false) {
        fwrite(STDERR, sprintf("Could not read %s.\n", CONFIG_RELATIVE));

        exit(2);
    }

    $minCoveredMsi = mutation_gate_setting($config, 'minCoveredMsi');
    $minMsi = mutation_gate_setting($config, 'minMsi');

    if ($minCoveredMsi === null && $minMsi === null) {
        fwrite(STDERR, sprintf(
            "%s sets neither minCoveredMsi nor minMsi.\n\nInfection then reports a score and exits 0 "
            . 'whatever it is, so `composer mutation` becomes a long way of producing a log file. '
            . 'Every sentence in the documentation describing a mutation gate would be describing '
            . 'nothing, which is the disagreement this gate exists to end -- so an unthresholded '
            . "configuration is refused rather than treated as a corpus with nothing to check.\n",
            CONFIG_RELATIVE,
        ));

        exit(2);
    }

    return ['minCoveredMsi' => $minCoveredMsi, 'minMsi' => $minMsi];
}

/**
 * Refuses an exclusion whose path is gone.
 */
function mutation_gate_require_records(string $root): void
{
    foreach (RECORDS as $record) {
        $path = $root . '/' . rtrim($record, '/');

        if (!file_exists($path)) {
            fwrite(STDERR, sprintf(
                "%s is excluded from this scan as a dated record, and does not exist.\n\nAn exclusion "
                . 'naming a path that is gone grants a permission nobody is using and hides that the '
                . 'list was written once and never revisited -- and the next file to take the name is '
                . "exempt before anyone has read it.\n",
                $record,
            ));

            exit(2);
        }
    }
}

/**
 * Whether RECORDS excludes a path git listed.
 */
function mutation_gate_is_record(string $path): bool
{
    foreach (RECORDS as $record) {
        if ($path === $record || (str_ends_with($record, '/') && str_starts_with($path, $record))) {
            return true;
        }
    }

    return false;
}

/**
 * The Markdown files git lists, sorted, without the dated records.
 *
 * @return list<string>
 */
function mutation_gate_documents(string $root): array
{
    $listing = mutation_gate_run($root, 'git', 'ls-files', '--cached', '--others', '--exclude-standard', '-z', '--', '*.md');

    if ($listing === null) {
        fwrite(STDERR, sprintf(
            "Could not list the Markdown files in %s with git.\n\nThe corpus is not guessed at when git "
            . 'cannot supply it: a partial listing would make this gate pass over the documents it '
            . "could not see, which is indistinguishable from those documents agreeing.\n",
            $root,
        ));

        exit(2);
    }

    $documents = [];

    foreach (explode("\0", $listing) as $entry) {
        $entry = trim($entry);

        if ($entry === '' || mutation_gate_is_record($entry)) {
            continue;
        }

        $documents[] = $entry;
    }

    if ($documents === []) {
        fwrite(STDERR, sprintf(
            'git listed no Markdown files under %s at all, so this gate would pass over an empty '
            . "corpus.\n",
            $root,
        ));

        exit(2);
    }

    sort($documents);

    return $documents;
}

/**
 * What to tell the reader of a line whose threshold is not the configured one.
 */
function mutation_gate_disagreement(string $place, string $line, int $stated, bool $isCovered, ?int $expected): string
{
    return sprintf(
        "%s states a %s MSI threshold of %d.\n      %s\n      %s",
        $place,
        $isCovered ? 'covered' : 'plain',
        $stated,
        trim($line),
        $expected === null
            ? sprintf(
                '%s configures no %s, so nothing enforces that number.',
                CONFIG_RELATIVE,
                $isCovered ? 'minCoveredMsi' : 'minMsi',
            )
            : sprintf(
                '%s configures %s: %d.',
                CONFIG_RELATIVE,
                $isCovered ? 'minCoveredMsi' : 'minMsi',
                $expected,
            ),
    );
}

/**
 * How many lines of a document mention MSI, and the thresholds on them that are not the configured ones.
 *
 * @return array{mentions: int, violations: list<string>}
 */
function mutation_gate_judge(string $root, string $relative, ?int $minCoveredMsi, ?int $minMsi): array
{
    $contents = file_get_contents($root . '/' . $relative);

    if ($contents === false) {
        fwrite(STDERR, sprintf("Could not read %s.\n", $relative));

        exit(2);
    }

    $mentions = 0;
    $violations = [];

    foreach (explode("\n", str_replace("\r\n", "\n", $contents)) as $number => $line) {
        if (preg_match('/\bMSI\b/i', $line) !== 1) {
            continue;
        }

        ++$mentions;

        $isCovered = stripos($line, 'covered') !== false;
        $expected = $isCovered ? $minCoveredMsi : $minMsi;

        foreach (mutation_gate_thresholds_on($line) as $stated) {
            if ($expected === $stated) {
                continue;
            }

            $violations[] = mutation_gate_disagreement($relative . ':' . ($number + 1), $line, $stated, $isCovered, $expected);
        }
    }

    return ['mentions' => $mentions, 'violations' => $violations];
}

$options = getopt('', ['root:']);

if ($options === false) {
    fwrite(STDERR, "Could not parse command-line options.\n");

    exit(2);
}

$root = rtrim(str_replace('\\', '/', mutation_gate_option($options, 'root', dirname(__DIR__, 2))), '/');
['minCoveredMsi' => $minCoveredMsi, 'minMsi' => $minMsi] = mutation_gate_configured($root);
mutation_gate_require_records($root);
$documents = mutation_gate_documents($root);

$violations = [];
$linesMentioningMsi = 0;

foreach ($documents as $relative) {
    $judged = mutation_gate_judge($root, $relative, $minCoveredMsi, $minMsi);
    $linesMentioningMsi += $judged['mentions'];
    $violations = [...$violations, ...$judged['violations']];
}

if ($linesMentioningMsi === 0) {
    fwrite(STDERR, sprintf(
        "No document mentions MSI at all.\n\nThe mutation gate is then configured in %s and "
        . 'described nowhere, and this check passes by having nothing to check -- the same shape '
        . 'as the disagreement it was written to end. Say what the gate enforces in '
        . "docs/testing.md.\n",
        CONFIG_RELATIVE,
    ));

    exit(1);
}

if ($violations !== []) {
    fwrite(STDERR, sprintf(
        "The documentation states mutation thresholds that %s does not enforce:\n\n  - %s\n\n"
        . 'A contributor reading one of these believes a number is being enforced that nothing '
        . "enforces, and reads a green mutation run as evidence for it.\n\nFix the sentence, or "
        . 'set the threshold in %s so the sentence becomes true. Both are legitimate; what is not '
        . 'is leaving the two disagreeing. docs/adr/0042-coverage-and-mutation-are-bounded-by-'
        . "memory.md sets out why plain MSI is deliberately unset.\n\nIf the quoted line states a "
        . 'threshold for something OTHER than MSI -- a coverage floor, say -- split the sentence. '
        . 'Every number on a line that mentions MSI is read as an MSI threshold, because nothing '
        . "in the text says which clause a number belongs to.\n",
        CONFIG_RELATIVE,
        implode("\n\n  - ", $violations),
        CONFIG_RELATIVE,
    ));

    exit(1);
}

fprintf(
    STDOUT,
    "mutation thresholds: OK (%d %s across %d documents agree with %s: minCoveredMsi %s, minMsi %s)\n",
    $linesMentioningMsi,
    $linesMentioningMsi === 1 ? 'line' : 'lines',
    count($documents),
    CONFIG_RELATIVE,
    $minCoveredMsi === null ? 'unset' : (string) $minCoveredMsi,
    $minMsi === null ? 'unset' : (string) $minMsi,
);

exit(0);
