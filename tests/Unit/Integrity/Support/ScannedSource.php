<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Integrity\Support;

/**
 * One scanned PHP file: where it is, which module it belongs to, what it names.
 */
final readonly class ScannedSource
{
    /**
     * @param string|null $fqcn the class the file declares, null when it declares no namespace
     * @param string|null $module the module identity, null when it could not be named
     * @param list<string> $references first-party (`Pulsar\*`) names the file references
     * @param list<string> $foreignReferences names under the scanner's foreign prefixes
     */
    public function __construct(
        public string $path,
        public string $relativePath,
        public ?string $fqcn,
        public ?string $module,
        public array $references,
        public array $foreignReferences,
    ) {}
}
