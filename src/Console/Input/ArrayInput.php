<?php

declare(strict_types=1);

namespace Pulsar\Console\Input;

use Override;
use Pulsar\Api\Api;
use Pulsar\Console\InputInterface;

use function array_key_exists;
use function is_bool;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;

/**
 * Input from an array (useful for testing).
 * @api
 */
#[Api(since: '1.0.0')]
final class ArrayInput implements InputInterface
{
    /** @var list<string> */
    public private(set) array $arguments;

    /** @var array<string, mixed> */
    public private(set) array $options;

    /** @var list<string> */
    public array $tokens {
        get {
            $tokens = [];

            if ($this->commandName !== null) {
                $tokens[] = $this->commandName;
            }

            $tokens = [...$tokens, ...$this->arguments];

            /** @var mixed $value */
            foreach ($this->options as $name => $value) {
                if ($value === true) {
                    $tokens[] = '--' . $name;
                } elseif (is_scalar($value)) {
                    $tokens[] = '--' . $name . '=' . $value;
                }
            }

            return $tokens;
        }
    }

    /**
     * @param string|null $commandName The command to execute
     * @param list<string> $arguments Positional arguments
     * @param array<string, mixed> $options Options (--name=value pairs)
     */
    public function __construct(
        public readonly ?string $commandName = null,
        array $arguments = [],
        array $options = [],
    ) {
        $this->arguments = $arguments;
        $this->options = $options;
    }

    #[Override]
    public function getArgument(int|string $key, mixed $default = null): mixed
    {
        if (is_int($key)) {
            return $this->arguments[$key] ?? $default;
        }

        return $default;
    }

    #[Override]
    public function hasOption(string $name): bool
    {
        return array_key_exists($name, $this->options);
    }

    #[Override]
    public function getOption(string $name, mixed $default = null): mixed
    {
        return $this->options[$name] ?? $default;
    }

    #[Override]
    public function getStringOption(string $name, string $default = ''): string
    {
        /** @var mixed $value */
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : $default;
    }

    #[Override]
    public function getNullableStringOption(string $name): ?string
    {
        /** @var mixed $value */
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    #[Override]
    public function getIntOption(string $name, int $default = 0): int
    {
        /** @var mixed $value */
        $value = $this->options[$name] ?? null;

        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && is_numeric($value) ? (int) $value : $default;
    }

    #[Override]
    public function getBoolOption(string $name, bool $default = false): bool
    {
        /** @var mixed $value */
        $value = $this->options[$name] ?? null;

        return is_bool($value) ? $value : $default;
    }
}
