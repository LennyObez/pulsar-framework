<?php

declare(strict_types=1);

use Pulsar\View\Engine\TemplateCache;

require __DIR__ . '/../../../../../vendor/autoload.php';

/**
 * One of several visitors who come first to the same pages at the same moments:
 * first-visits.php <folder> <number of pages> <when the first one is asked for, by hrtime()>
 *
 * @var list<string> $argv
 */
[, $folder, $pages, $when] = $argv;
$text = str_repeat("a line of the page\n", 900);
$compiled = "<?php echo 'start'; ?>\n{$text}<?php echo 'end';";
$whole = 0;

for ($page = 0; $page < (int) $pages; ++$page) {
    while (hrtime(true) < (int) $when + $page * 5_000_000) {
        // The others wait for the same moment.
    }

    $cache = new TemplateCache("{$folder}/site-{$page}/cache");
    $kept = $cache->get('theme.parts.page', 'a page') ?? $cache->put('theme.parts.page', 'a page', $compiled);
    ob_start();
    include $kept->compiledPath;
    $whole += ob_get_clean() === "start{$text}end" ? 1 : 0;
}

echo $whole, " whole pages\n";
