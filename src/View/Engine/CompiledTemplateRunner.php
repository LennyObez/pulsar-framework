<?php

declare(strict_types=1);

namespace Pulsar\View\Engine;

use Error;
use ErrorException;
use Pulsar\Api\Internal;
use Pulsar\View\ViewException;
use Throwable;

use function extract;
use function ob_end_clean;
use function ob_get_clean;
use function ob_start;

use const EXTR_SKIP;

/**
 * Runs compiled templates for the engines.
 *
 * Whoever installs a new version of an application may empty the folder of the compiled templates while visitors come: a
 * file can be gone between the moment when it is found and the one when it is run. It is made again then.
 */
#[Internal(reason: 'Shared by the engines; an application renders through TemplateEngineInterface')]
final class CompiledTemplateRunner
{
    /** A folder that is emptied that often under one visitor is no folder for a cache. */
    private const int MAX_TRIES = 32;

    /**
     * Runs a template, which prints what it has to say.
     *
     * @param array<string, mixed> $data Variables of the template
     *
     * @throws ViewException If the template cannot be found, compiled or run
     */
    public static function run(TemplateCompiler $compiler, string $template, array $data): void
    {
        for ($try = 0; $try < self::MAX_TRIES; ++$try) {
            if (self::execute($compiler->compile($template)->compiledPath, $data)) {
                return;
            }
        }

        throw ViewException::compilationFailed($template, 'its compiled file is removed each time before it can be run');
    }

    /**
     * What a template prints.
     *
     * @param array<string, mixed> $data Variables of the template
     *
     * @throws ViewException If the template cannot be found, compiled or run
     */
    public static function output(TemplateCompiler $compiler, string $template, array $data): string
    {
        ob_start();

        try {
            self::run($compiler, $template, $data);
        } catch (Throwable $e) {
            ob_end_clean();

            throw $e;
        }

        return (string) ob_get_clean();
    }

    /**
     * What a template prints that the caller has compiled.
     *
     * @param array<string, mixed> $data Variables of the template
     *
     * @throws ViewException If the template cannot be run, or is gone
     */
    public static function outputOf(CompiledTemplate $compiled, array $data): string
    {
        ob_start();

        try {
            if (!self::execute($compiled->compiledPath, $data)) {
                throw ViewException::compilationFailed($compiled->compiledPath, 'the compiled file is not there any more');
            }
        } catch (Throwable $e) {
            ob_end_clean();

            throw $e;
        }

        return (string) ob_get_clean();
    }

    /**
     * Runs a file in a scope of its own. The names of its parameters avoid those of the variables of the template.
     *
     * @param array<string, mixed> $_data_
     *
     * @return bool False when the file is gone: nothing of it has run
     *
     * @throws ViewException If the template fails
     */
    private static function execute(string $_path_, array $_data_): bool
    {
        extract($_data_, EXTR_SKIP);

        try {
            // Not include, which goes on without the file: the page would be empty.
            require $_path_;
        } catch (Throwable $e) {
            // An error of this very file is that of the line above: the template has files of its own. It is an ErrorException
            // where the application turns the warnings of PHP into exceptions.
            return ($e instanceof Error || $e instanceof ErrorException) && $e->getFile() === __FILE__
                ? false
                : throw ViewException::compilationFailed($_path_, 'execution failed: ' . $e->getMessage(), $e);
        }

        return true;
    }
}
