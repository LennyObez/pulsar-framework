<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\View\Engine;

use Error;
use ErrorException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Pulsar\Tests\Support\FilesystemTestCase;
use Pulsar\Tests\Unit\View\Engine\Fixture\EmptiedFolder;
use Pulsar\View\Engine\CompiledTemplate;
use Pulsar\View\Engine\CompiledTemplateRunner;
use Pulsar\View\Engine\ProgressiveStreamingEngine;
use Pulsar\View\Engine\StreamingTemplateEngine;
use Pulsar\View\Engine\TemplateCache;
use Pulsar\View\Engine\TemplateCompiler;
use Pulsar\View\Engine\TemplateEngine;
use Pulsar\View\ViewConfig;
use Pulsar\View\ViewException;

use function error_reporting;
use function file_put_contents;
use function implode;
use function iterator_to_array;
use function mkdir;
use function ob_get_level;
use function restore_error_handler;
use function set_error_handler;
use function stream_wrapper_register;
use function stream_wrapper_unregister;

use const E_ALL;
use const E_WARNING;

/**
 * The folder of the compiled templates is emptied while visitors come, as when a new version of the application is installed.
 */
#[CoversClass(CompiledTemplateRunner::class)]
#[CoversClass(ProgressiveStreamingEngine::class)]
#[CoversClass(StreamingTemplateEngine::class)]
#[CoversClass(TemplateCache::class)]
#[CoversClass(TemplateEngine::class)]
final class CompiledTemplateRunnerTest extends FilesystemTestCase
{
    private const string PAGE = 'a page with a part and its end';

    private TemplateCompiler $compiler;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        stream_wrapper_register(EmptiedFolder::SCHEME, EmptiedFolder::class);
        EmptiedFolder::$beforeRuns = 0;
        EmptiedFolder::$beforeNames = 0;
        mkdir("$this->tempDirectory/views");
        file_put_contents("$this->tempDirectory/views/page.pulse.php", "a page with @include('part') and its end");
        file_put_contents("$this->tempDirectory/views/part.pulse.php", 'a part');
        file_put_contents("$this->tempDirectory/views/wrong.pulse.php", '{{ $fail() }}');
        $cache = EmptiedFolder::SCHEME . "://$this->tempDirectory/cache";
        $this->compiler = new TemplateCompiler(ViewConfig::fromArray(['template_paths' => ["$this->tempDirectory/views"]]), new TemplateCache($cache));
        $this->compiler->registerDirective('include', static fn(string $name): string => "<?php echo \$__env->renderInclude($name); ?>");
        // PHP says in its log which file it did not find.
        set_error_handler(static fn(): bool => true, E_WARNING);
    }

    #[Override]
    protected function tearDown(): void
    {
        restore_error_handler();
        stream_wrapper_unregister(EmptiedFolder::SCHEME);
        parent::tearDown();
    }

    #[Test]
    #[TestWith(['at once'])]
    #[TestWith(['in pieces'])]
    #[TestWith(['in pieces of one size'])]
    #[TestWith(['as it is made'])]
    public function aVisitorGetsTheWholePageAllTheSame(string $engine): void
    {
        self::assertSame(self::PAGE, $this->page($engine));
        EmptiedFolder::$beforeRuns = 3;
        EmptiedFolder::$beforeNames = 3;

        self::assertSame(self::PAGE, $this->page($engine));
        self::assertSame([0, 0], [EmptiedFolder::$beforeRuns, EmptiedFolder::$beforeNames], 'it was emptied under this visitor');
    }

    /**
     * An application may turn each warning of PHP into an exception, that of the missing file too.
     */
    #[Test]
    #[TestWith(['at once'])]
    #[TestWith(['in pieces'])]
    #[TestWith(['in pieces of one size'])]
    #[TestWith(['as it is made'])]
    public function anApplicationWhereWarningsAreExceptionsGivesTheWholePageToo(string $engine): void
    {
        // But for those that the code silences. PHPUnit lowers this level for its own handler.
        $level = error_reporting(E_ALL);
        set_error_handler(static fn(int $level, string $message, string $file, int $line): bool => (error_reporting() & $level) === 0
            ? true
            : throw new ErrorException($message, 0, $level, $file, $line), E_WARNING);
        EmptiedFolder::$beforeRuns = 3;

        try {
            self::assertSame(self::PAGE, $this->page($engine));
            self::assertSame(0, EmptiedFolder::$beforeRuns, 'it was emptied under this visitor');
        } finally {
            restore_error_handler();
            error_reporting($level);
        }
    }

    /**
     * Whoever keeps emptying it gets an error, not visitors who wait for ever or see an empty page.
     */
    #[Test]
    #[TestWith(['at once'])]
    #[TestWith(['in pieces'])]
    #[TestWith(['in pieces of one size'])]
    #[TestWith(['as it is made'])]
    public function aFolderThatIsEmptiedEachTimeIsAnError(string $engine): void
    {
        $level = ob_get_level();
        EmptiedFolder::$beforeRuns = 1_000;

        try {
            $this->page($engine);
            self::fail('A page came out of nothing.');
        } catch (ViewException $error) {
            self::assertStringContainsString('is removed each time before it can be run', $error->getMessage());
        }

        self::assertSame($level, ob_get_level(), 'nothing is left open for the page of the error');
    }

    #[Test]
    public function aTemplateThatCannotBeKeptIsAnError(): void
    {
        EmptiedFolder::$beforeNames = 1_000;

        $this->expectException(ViewException::class);
        $this->expectExceptionMessageIsOrContains('Failed to write compiled template cache');
        $this->page('at once');
    }

    /**
     * Only a template of which nothing has run may run again.
     */
    #[Test]
    #[TestWith(['at once'])]
    #[TestWith(['in pieces'])]
    #[TestWith(['in pieces of one size'])]
    #[TestWith(['as it is made'])]
    public function aTemplateThatFailsRunsOnce(string $engine): void
    {
        $level = ob_get_level();
        $runs = 0;
        $fail = static function () use (&$runs): never {
            ++$runs;

            throw new Error('of the template');
        };

        try {
            $this->page($engine, 'wrong', ['fail' => $fail]);
            self::fail('The error was lost.');
        } catch (ViewException $error) {
            self::assertStringContainsString('execution failed: of the template', $error->getMessage());
        }

        self::assertSame([1, $level], [$runs, ob_get_level()]);
    }

    /**
     * Whoever has compiled a template before cannot be given another one here.
     */
    #[Test]
    public function aCompiledTemplateThatIsGoneIsAnErrorAndNoEmptyPage(): void
    {
        $part = $this->compiler->compile('part');
        self::assertSame('a part', $this->part($part));
        EmptiedFolder::$beforeRuns = 1;

        $this->expectException(ViewException::class);
        $this->expectExceptionMessageIsOrContains('the compiled file is not there any more');
        $this->part($part);
    }

    private function part(CompiledTemplate $part): string
    {
        return implode('', iterator_to_array(new StreamingTemplateEngine($this->compiler)->streamCompiled($part), false));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function page(string $engine, string $page = 'page', array $data = []): string
    {
        return implode('', match ($engine) {
            'at once' => [new TemplateEngine($this->compiler)->render($page, $data)],
            'in pieces' => iterator_to_array(new StreamingTemplateEngine($this->compiler)->stream($page, $data), false),
            'in pieces of one size' => iterator_to_array(new StreamingTemplateEngine($this->compiler)->streamFixed($page, $data, 5), false),
            'as it is made' => iterator_to_array(new ProgressiveStreamingEngine($this->compiler)->stream($page, $data, 5), false),
            default => self::fail("There is no engine that makes a page $engine."),
        });
    }
}
