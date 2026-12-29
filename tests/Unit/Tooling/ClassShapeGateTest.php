<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Tooling\Support\PlantsDefectsForGates;

use function array_filter;
use function array_values;
use function chmod;
use function count;
use function file_get_contents;
use function json_decode;
use function json_encode;
use function preg_grep;
use function preg_replace;
use function str_contains;
use function str_replace;

use const JSON_THROW_ON_ERROR;

/**
 * Plants what `composer class-shape` exists to refuse, and observes the refusal.
 *
 * tools/ci/assert-substitutability-and-immutability.php asks two questions of every
 * class in the repository — can a consumer substitute what the framework depends on,
 * and is every property as immutable as it could be — and the answers it dislikes go
 * into tools/php/substitutability-baseline.json. That baseline holds over twelve
 * hundred entries, which is exactly the situation in which a gate can stop working
 * without anyone noticing: it reports nothing new, and reporting nothing new is also
 * what success looks like.
 *
 * Both questions are planted here, in one fixture, against the real script:
 *
 *   Q1  a class whose constructor takes a `final` concrete class, so no consumer can
 *       decorate, spy on or tenant-scope that dependency;
 *   Q2  a property written only during construction and never again, left mutable.
 *
 * The baseline is then generated over the same fixture and the run repeated, because
 * a gate that refuses everything unconditionally is as useless as one that refuses
 * nothing, and an exit code alone cannot tell the two apart. Removing the entry must
 * re-arm it — that is the ratchet the baseline is supposed to be.
 *
 * `--index=` and `--baseline=` are the script's own options, documented in its
 * header; no change to the gate was needed to drive it from here.
 */
#[GuardsGate(gate: 'composer class-shape', plants: 'a constructor dependency on a final concrete class, a property written only during construction and left mutable, a baseline entry nothing produces, a property and its filling parameter under one key, and a line-keyed baseline')]
final class ClassShapeGateTest extends TestCase
{
    use PlantsDefectsForGates;

    private const string SCRIPT = 'tools/ci/assert-substitutability-and-immutability.php';

    /** A final concrete class: nothing a consumer can implement or extend. */
    private const string SEALED = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class SealedClock
        {
            public function now(): int
            {
                return 0;
            }
        }
        PHP;

    /**
     * Depends on the sealed class (question 1) and keeps a construction-time-only
     * property mutable (question 2).
     */
    private const string CONSUMER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Consumer
        {
            private string $name;

            public function __construct(private SealedClock $clock, string $name)
            {
                $this->name = $name;
            }

            public function describe(): string
            {
                return $this->name . (string) $this->clock->now();
            }
        }
        PHP;

    /** A property and the non-promoted constructor parameter that fills it, both sealed. */
    private const string HOLDER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Holder
        {
            public readonly SealedClock $clock;

            public function __construct(SealedClock $clock)
            {
                $this->clock = $clock;
            }
        }
        PHP;

    /** The same function declared on both branches of a condition: one key, two sites. */
    private const string TWINS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        if (PHP_OS_FAMILY === 'Windows') {
            function clock(): SealedClock { return new SealedClock(); }
        } else {
            function clock(): SealedClock { return new SealedClock(); }
        }
        PHP;

    /** Two anonymous classes, both depending on the sealed class, on one line. */
    private const string ANONYMOUS_PAIR = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Pair
        {
            /** @return list<object> */
            public static function make(): array
            {
                return [new class (new SealedClock()) { public function __construct(public readonly SealedClock $a) {} }, new class (new SealedClock()) { public function __construct(public readonly SealedClock $b) {} }];
            }
        }
        PHP;

    /** A value object rebuilt through its constructor on unserialize, and a class holding it. */
    private const string SETTINGS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final readonly class Settings
        {
            public function __construct(public int $size) {}

            /** @return array<string, mixed> */
            public function __serialize(): array
            {
                return ['size' => $this->size];
            }

            /** @param array<string, mixed> $data */
            public function __unserialize(array $data): void
            {
                $this->size = (int) $data['size'];
            }
        }

        final readonly class Holder
        {
            public function __construct(public Settings $settings) {}
        }
        PHP;

    /** An anonymous class with a promoted parameter typed by the sealed class. */
    private const string ANONYMOUS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Factory
        {
            public static function make(): object
            {
                return new class (new SealedClock()) {
                    public function __construct(public readonly SealedClock $clock) {}
                };
            }
        }
        PHP;

    /**
     * A property whose only post-construction write goes through a by-reference
     * argument — the shape the gate could not see.
     *
     * `parse_str()` and every libsodium streaming primitive write through their
     * argument. Until the gate asked reflection instead of consulting two hand-written
     * lists of thirty-two names, none of them counted, so this property came back
     * "written only during construction and never again" with the recommendation
     * `readonly` — which PHP rejects for a by-reference argument at runtime.
     */
    private const string ACCUMULATOR = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Accumulator
        {
            /** @var array<string, mixed> */
            private array $parsed = [];

            public function absorb(string $query): void
            {
                \parse_str($query, $this->parsed);
            }
        }
        PHP;

    /** A first-party callee that takes its first parameter by reference. */
    private const string FILLER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        class Filler
        {
            /**
             * @param list<string> $rows
             */
            public function fill(array &$rows, string $value): void
            {
                $rows[] = $value;
            }
        }
        PHP;

    /** The same call shape, by value: nothing comes back. */
    private const string FORMATTER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        class Formatter
        {
            /**
             * @param list<string> $rows
             */
            public function render(array $rows): string
            {
                return \implode(',', $rows);
            }
        }
        PHP;

    private const string LEDGER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Ledger
        {
            /** @var list<string> */
            private array $rows = [];

            public function __construct(private readonly Filler $filler) {}

            public function add(string $value): void
            {
                $this->filler->fill($this->rows, $value);
            }
        }
        PHP;

    private const string REPORT = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Report
        {
            /** @var list<string> */
            private array $rows = [];

            /**
             * @param list<string> $rows
             */
            public function __construct(private readonly Formatter $formatter, array $rows)
            {
                $this->rows = $rows;
            }

            public function render(): string
            {
                return $this->formatter->render($this->rows);
            }
        }
        PHP;

    /** One property for each way an argument reaches a global function that writes one. */
    private const string BUILTIN_CALLS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class BuiltinCalls
        {
            private array $named = [];
            private array $afterAPlaceholder = [];
            private int $firstOfMany = 0;
            private int $secondOfMany = 0;
            private array $misnamed = [];
            private array $insideALiteral = [];
            private array $spread = [];

            public function absorb(string $query): void
            {
                \parse_str(result: $this->named, string: $query);
                \parse_str(?, $this->afterAPlaceholder);
                \sscanf($query, '%d %d', $this->firstOfMany, $this->secondOfMany);
                \parse_str(string: $query, nope: $this->misnamed);
                \extract(['page' => $this->insideALiteral]);
                \parse_str(...$this->spread);
            }

            public function reader(): \Closure
            {
                return \parse_str(...);
            }
        }
        PHP;

    /** The same for a method declared in the tree, and two calls whose callee is unknown. */
    private const string DECLARED_CALLS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class DeclaredCalls
        {
            private array $named = [];
            private array $beforeAPlaceholder = [];
            private array $insideALiteral = [];
            private array $spread = [];
            private string $onlyRead = '';
            private array $toAnyMethod = [];

            public function __construct(private readonly Filler $filler) {}

            public function call(string $value, string $method, object $other): void
            {
                $this->filler->fill(value: $value, rows: $this->named);
                $this->filler->fill($this->beforeAPlaceholder, ?);
                $this->filler->fill([$this->insideALiteral], $value);
                $this->filler->fill(...$this->spread);
                $other->mystery(\trim($this->onlyRead));
                $this->filler->{$method}($this->toAnyMethod);
                $this->filler->{$method}($value);
            }

            public function filling(): \Closure
            {
                return $this->filler->fill(...);
            }
        }
        PHP;

    /** Each verdict here depends on a parent or an interface declared in the tree. */
    private const string HERITAGE = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        interface Named
        {
            public string $name { get; set; }
        }

        interface Titled extends Named {}

        final class Badge implements Titled
        {
            public function __construct(public string $name) {}
        }

        final class Refused extends \DomainException {}

        final class Refusal
        {
            public function __construct(public readonly Refused $reason) {}
        }

        interface Fills
        {
            public function fill(array &$rows): void;
        }

        enum Suit: string implements Fills
        {
            use \Elsewhere\FillsRows;

            case Hearts = 'hearts';
        }

        final class Copies
        {
            public function fill(array $rows): void {}
        }

        final class Hand
        {
            private array $rows = [];

            public function __construct(private readonly Suit $suit) {}

            public function deal(): void
            {
                $this->suit->fill($this->rows);
            }
        }
        PHP;

    /** A property assigned again only in __clone(), and one assigned only by the static factory. */
    private const string LATE_CONSTRUCTION = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Snapshot
        {
            public function __construct(private \DateTimeImmutable $at) {}

            public function __clone()
            {
                $this->at = new \DateTimeImmutable();
            }
        }

        final class Draft
        {
            private string $title = '';

            public static function of(string $title): self
            {
                $draft = new self();
                $draft->title = $title;

                return $draft;
            }
        }
        PHP;

    /** A property that only its default fills, one that a copy changes, and one that the constructor fills again. */
    private const string DEFAULTS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Limits
        {
            private int $rows = 100;
            private int $copies = 0;
            private int $columns = 10;

            public function __construct(int $columns)
            {
                $this->columns = $columns;
            }

            public function copied(): self
            {
                return clone($this, ['copies' => $this->copies + 1]);
            }

            public function cells(): int
            {
                return $this->rows * $this->columns;
            }
        }
        PHP;

    protected function tearDown(): void
    {
        $this->assertNothingWasLeftBehind();
    }

    /**
     * The blind spot, measured: before the gate asked reflection for a global
     * function's signature, this fixture produced one finding and the finding was wrong.
     */
    #[Test]
    public function aPropertyWrittenThroughAByReferenceArgumentIsNotToldToBecomeReadonly(): void
    {
        $tree = $this->plantTree('class-shape-by-ref-builtin');
        $this->plantFile($tree, 'Accumulator.php', self::ACCUMULATOR);

        [$status, $stdout, $stderr] = $this->analyse($tree, $tree . '/no-baseline.json');

        self::assertSame(
            0,
            $status,
            "the gate reports a finding against a property that parse_str() writes on every call.\n"
            . "Its recommendation is `readonly`, and PHP refuses a readonly property as a\n"
            . "by-reference argument at runtime, so the advice cannot be taken.\n" . $stdout . $stderr,
        );
        self::assertSame(
            ['should-be-private-set'],
            $this->propertyVerdicts($this->report($tree, $tree . '/no-baseline.json')),
            'the property is not reported as written after construction, so a by-reference argument '
            . 'still reads as a call that touches nothing',
        );
    }

    /**
     * The same question for a callee declared in the tree being analysed, whose
     * signature the index holds and no list could.
     */
    #[Test]
    public function aPropertyPassedToAFirstPartyByReferenceParameterIsSeenAsWritten(): void
    {
        $tree = $this->plantTree('class-shape-by-ref-method');
        $this->plantFile($tree, 'Filler.php', self::FILLER);
        $this->plantFile($tree, 'Ledger.php', self::LEDGER);

        [$status, $stdout, $stderr] = $this->analyse($tree, $tree . '/no-baseline.json');

        self::assertSame(
            0,
            $status,
            "the gate reports a finding against a property that `fill(array &\$rows)` appends to.\n" . $stdout . $stderr,
        );
        self::assertContains(
            'should-be-private-set',
            $this->propertyVerdicts($this->report($tree, $tree . '/no-baseline.json')),
            'a property handed to a by-reference parameter of a class in the same tree is still not '
            . 'seen as written',
        );
    }

    /**
     * The control, and the more important half: the same call shape with a by-value
     * parameter must still be refused.
     *
     * Without this, "every argument is a write" would pass both tests above and would
     * silence the immutability question wholesale — a fix indistinguishable from
     * deleting the rule.
     */
    #[Test]
    #[GuardsGate(
        gate: 'composer class-shape',
        plants: 'a write-once property handed to a by-value parameter of a class in the same tree, which must still be reported',
    )]
    public function aPropertyPassedByValueIsStillReportedAsWriteOnce(): void
    {
        $tree = $this->plantTree('class-shape-by-value');
        $this->plantFile($tree, 'Formatter.php', self::FORMATTER);
        $this->plantFile($tree, 'Report.php', self::REPORT);

        [$status, $stdout, $stderr] = $this->analyse($tree, $tree . '/no-baseline.json');

        self::assertSame(
            1,
            $status,
            "a property that nothing writes after construction is accepted as long as it is passed to\n"
            . "a method somewhere, so modelling by-reference arguments has turned into treating every\n"
            . 'argument as a write.' . $stdout . $stderr,
        );
        self::assertContains(
            'should-be-readonly',
            $this->propertyVerdicts($this->report($tree, $tree . '/no-baseline.json')),
            'the by-value call is credited as a write, so the two parameter kinds are no longer '
            . 'distinguished',
        );
    }

    /**
     * What counts is the parameter an argument lands on, by position, by name or in a variadic tail. A literal
     * is a value, and a spread lands where no one reading the call can tell.
     */
    #[Test]
    public function anArgumentIsAWriteWhenItLandsOnAByReferenceParameterOfAGlobalFunction(): void
    {
        $tree = $this->plantTree('class-shape-builtin-calls');
        $this->plantFile($tree, 'BuiltinCalls.php', self::BUILTIN_CALLS);

        $report = $this->report($tree, $tree . '/no-baseline.json');

        self::assertSame(
            [
                '$named' => 'should-be-private-set',
                '$afterAPlaceholder' => 'should-be-private-set',
                '$firstOfMany' => 'should-be-private-set',
                '$secondOfMany' => 'should-be-private-set',
                '$misnamed' => 'should-be-readonly',
                '$insideALiteral' => 'should-be-readonly',
                '$spread' => 'should-be-readonly',
            ],
            $this->verdictsByProperty($report),
        );
        self::assertStringContainsString('a property is spread into a call', (string) json_encode($report['undecidable'] ?? null));
    }

    /**
     * The same for a method of the tree. A callee named at runtime is reported, and an argument that only
     * reads the property is not.
     */
    #[Test]
    public function anArgumentIsAWriteWhenItLandsOnAByReferenceParameterOfADeclaredMethod(): void
    {
        $tree = $this->plantTree('class-shape-declared-calls');
        $this->plantFile($tree, 'Filler.php', self::FILLER);
        $this->plantFile($tree, 'DeclaredCalls.php', self::DECLARED_CALLS);

        $report = $this->report($tree, $tree . '/no-baseline.json');

        self::assertSame(
            [
                '$named' => 'should-be-private-set',
                '$beforeAPlaceholder' => 'should-be-private-set',
                '$insideALiteral' => 'should-be-readonly',
                '$spread' => 'should-be-readonly',
                '$onlyRead' => 'should-be-readonly',
                '$toAnyMethod' => 'should-be-readonly',
                '$filler' => 'already-immutable',
            ],
            $this->verdictsByProperty($report),
        );

        $undecidable = (string) json_encode($report['undecidable'] ?? null);
        self::assertStringContainsString('whose callee is named at runtime', $undecidable);
        self::assertStringNotContainsString('mystery()', $undecidable, 'an argument that is only read was reported');
    }

    /**
     * An interface requiring `set` forbids readonly, an exception is one through its parent, and an enum takes
     * a method's signature from the interface it implements.
     */
    #[Test]
    public function aVerdictFollowsTheParentAndTheInterfacesOfAClass(): void
    {
        $tree = $this->plantTree('class-shape-heritage');
        $this->plantFile($tree, 'Heritage.php', self::HERITAGE);

        $report = $this->report($tree, $tree . '/no-baseline.json');

        self::assertSame(
            [
                '$name' => 'should-be-private-set',
                '$reason' => 'already-immutable',
                '$rows' => 'should-be-private-set',
                '$suit' => 'already-immutable',
            ],
            $this->verdictsByProperty($report),
        );
        self::assertSame(['data', 'data'], $this->siteVerdicts($report));
    }

    /**
     * readonly may be initialised in __clone(), and by a static factory on the object it has just made.
     */
    #[Test]
    public function aWriteInCloneOrInAStaticFactoryIsConstruction(): void
    {
        $tree = $this->plantTree('class-shape-late-construction');
        $this->plantFile($tree, 'LateConstruction.php', self::LATE_CONSTRUCTION);

        self::assertSame(
            ['$at' => 'should-be-readonly', '$title' => 'should-be-readonly'],
            $this->verdictsByProperty($this->report($tree, $tree . '/no-baseline.json')),
        );
    }

    /**
     * A default value is the initialisation of a readonly property: it goes only when something else fills it.
     */
    #[Test]
    public function aDefaultValueStaysUnlessTheConstructorWritesThePropertyAgain(): void
    {
        $tree = $this->plantTree('class-shape-defaults');
        $this->plantFile($tree, 'Limits.php', self::DEFAULTS);

        $report = $this->report($tree, $tree . '/no-baseline.json');

        self::assertSame(
            ['$rows' => 'readonly', '$copies' => 'readonly', '$columns' => 'readonly, after clearing the note(s) below'],
            $this->byProperty($report, 'recommendation'),
        );
    }

    /**
     * An open concrete class can be decorated by inheritance only: accepted by default, refused by --strict.
     */
    #[Test]
    public function aStrictRunAlsoRefusesADependencyOnAnOpenConcreteClass(): void
    {
        $tree = $this->plantTree('class-shape-strict');
        $this->plantFile($tree, 'Filler.php', self::FILLER);
        $this->plantFile($tree, 'Ledger.php', self::LEDGER);

        [$default, $stdout, $stderr] = $this->analyse($tree, $tree . '/no-baseline.json');
        self::assertSame(0, $default, $stdout . $stderr);

        [$strict, , $stderr] = $this->runGate(['-d', 'memory_limit=2G', self::SCRIPT, '--index=' . $tree, '--baseline=' . $tree . '/no-baseline.json', '--strict', $tree]);
        self::assertSame(1, $strict, $stderr);
        self::assertStringContainsString('FAIL: 1 unbaselined finding(s)', $stderr);
    }

    #[Test]
    public function itRefusesADependencyNoConsumerCanSubstituteAndAPropertyLeftMutable(): void
    {
        $tree = $this->plantFixture();

        [$status, $stdout, $stderr] = $this->analyse($tree, $tree . '/no-baseline.json');

        self::assertSame(
            1,
            $status,
            "composer class-shape accepted a class that depends on a final concrete class and keeps a\n"
            . "write-once property mutable. Had it stayed silent, both would ship: the dependency is a\n"
            . "seam a consumer of this framework cannot reach — no decorator, no spy, no tenant-scoped\n"
            . "variant — and the property is state the owner does not control.\n" . $stdout . $stderr,
        );

        // Exactly three: one substitutability site and two properties. A count is what
        // separates "the gate blocks on these verdicts" from "the gate happens to be red";
        // dropping final-concrete from the blocking list would leave the exit code at 1 and
        // change only this number.
        self::assertStringContainsString(
            'FAIL: 3 unbaselined finding(s)',
            $stderr,
            'the gate no longer blocks on all three planted findings, so one of its two questions '
            . 'reports without refusing and its verdicts have become advisory',
        );

        $report = $this->report($tree, $tree . '/no-baseline.json');

        self::assertSame(
            ['final-concrete'],
            $this->siteVerdicts($report),
            'question 1 no longer reports a dependency on a final concrete class, so the substitutability '
            . 'half of the gate has stopped asking its question',
        );
        self::assertContains(
            'should-be-readonly',
            $this->propertyVerdicts($report),
            'question 2 no longer reports a property written only during construction, so the immutability '
            . 'half of the gate has stopped asking its question',
        );
    }

    /**
     * The baseline half. Without this, the refusal above would also be produced by a
     * script that fails on every input, and the baselined findings would be evidence
     * of nothing.
     */
    #[Test]
    public function theBaselineSilencesExactlyWhatItRecordsAndNothingMore(): void
    {
        $tree = $this->plantFixture();
        $baseline = $tree . '/baseline.json';

        [$generated] = $this->runGate([
            '-d',
            'memory_limit=2G',
            self::SCRIPT,
            '--index=' . $tree,
            '--baseline=' . $baseline,
            '--generate-baseline',
            $tree,
        ]);

        self::assertSame(0, $generated, 'the gate could not record its own findings');

        [$withBaseline, $stdout, $stderr] = $this->analyse($tree, $baseline);

        self::assertSame(
            0,
            $withBaseline,
            "the gate still refuses findings it has just recorded as accepted, so the baseline it reads\n"
            . "is not the baseline it writes and nobody can ever get the tree green.\n" . $stdout . $stderr,
        );

        // Removing an entry must re-arm the gate for that site: that is the whole
        // difference between a baseline and a permanent exemption.
        $recorded = json_decode((string) file_get_contents($baseline), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($recorded);
        self::assertIsArray($recorded['entries'] ?? null);
        self::assertNotSame([], $recorded['entries'], 'the generated baseline is empty, so it silences nothing');

        $shortened = $recorded;
        $shortened['entries'] = [];
        $this->plantFile($tree, 'shortened.json', (string) json_encode($shortened));

        [$reArmed] = $this->analyse($tree, $tree . '/shortened.json');

        self::assertSame(
            1,
            $reArmed,
            "emptying tools/php/substitutability-baseline.json's entries left the gate green, so the\n"
            . "baseline is not what suppresses the findings — something else is, and shrinking the\n"
            . 'baseline would no longer re-arm the gate for the sites it stops naming.',
        );
    }

    /**
     * Keys name the member, so an edit above a baselined site leaves it baselined.
     */
    #[Test]
    public function aBaselinedSiteStaysBaselinedWhenLinesAreInsertedAboveIt(): void
    {
        $tree = $this->plantFixture();
        $baseline = $this->generateBaseline($tree);

        $this->plantFile($tree, 'Consumer.php', self::shifted(self::CONSUMER));

        [$status, $stdout, $stderr] = $this->analyse($tree, $baseline);

        self::assertSame(0, $status, "three blank lines re-armed a baselined site, so the key still carries its line:\n" . $stdout . $stderr);
    }

    /**
     * A property and the non-promoted constructor parameter that fills it are two
     * sites; one key for both would let recording one silence the other.
     */
    #[Test]
    public function aPropertyAndTheParameterFillingItAreKeyedApart(): void
    {
        $tree = $this->plantTree('class-shape-collision');
        $this->plantFile($tree, 'SealedClock.php', self::SEALED);
        $this->plantFile($tree, 'Holder.php', self::HOLDER);
        $baseline = $this->generateBaseline($tree);

        $recorded = $this->entries($baseline);
        $propertyOnly = array_values(array_filter(
            $recorded,
            static fn(string $entry): bool => !str_contains($entry, '|constructor-parameter|'),
        ));

        self::assertCount(count($recorded) - 1, $propertyOnly, 'the fixture no longer produces exactly one constructor-parameter site');

        $this->plantFile($tree, 'property-only.json', (string) json_encode(['entries' => $propertyOnly]));
        [$status, $stdout, $stderr] = $this->analyse($tree, $tree . '/property-only.json');

        self::assertSame(1, $status, "recording the property silenced the parameter that fills it:\n" . $stdout . $stderr);
        self::assertStringContainsString('FAIL: 1 unbaselined finding(s)', $stderr);
    }

    /**
     * An entry nothing produces is a permission waiting for the next finding that
     * takes its key.
     */
    #[Test]
    public function aBaselineEntryNothingProducesIsRefused(): void
    {
        $tree = $this->plantFixture();
        $baseline = $this->generateBaseline($tree);
        $entries = $this->entries($baseline);
        $ghost = (string) preg_replace('/::\$clock\|/', '::$ghost|', $entries[0], 1);

        self::assertNotSame($entries[0], $ghost, 'the first entry no longer names $clock; update the planted entry');

        $this->plantFile($tree, 'stale.json', (string) json_encode(['entries' => [...$entries, $ghost]]));
        [$status, , $stderr] = $this->analyse($tree, $tree . '/stale.json');

        self::assertSame(1, $status, 'a baseline entry for a site that does not exist was accepted: ' . $stderr);
        self::assertStringContainsString('1 baseline entry is no longer produced', $stderr);
        self::assertStringContainsString($ghost, $stderr);
    }

    /**
     * An anonymous class is named by its ordinal in its file, not by its line.
     */
    #[Test]
    public function anAnonymousClassStaysBaselinedWhenLinesAreInsertedAboveIt(): void
    {
        $tree = $this->plantTree('class-shape-anonymous');
        $this->plantFile($tree, 'SealedClock.php', self::SEALED);
        $this->plantFile($tree, 'Factory.php', self::ANONYMOUS);
        $baseline = $this->generateBaseline($tree);

        self::assertNotSame([], preg_grep('/class@anonymous#1::/', $this->entries($baseline)), 'the anonymous class is not keyed by its ordinal');

        $this->plantFile($tree, 'Factory.php', self::shifted(self::ANONYMOUS));
        [$status, $stdout, $stderr] = $this->analyse($tree, $baseline);

        self::assertSame(0, $status, "three blank lines re-armed an anonymous class's baselined site:\n" . $stdout . $stderr);
    }

    /**
     * A baseline written in the line-keyed form cannot be read as member keys.
     */
    #[Test]
    public function aLineKeyedBaselineIsRefusedRatherThanMisread(): void
    {
        $tree = $this->plantFixture();
        $this->plantFile($tree, 'line-keyed.json', (string) json_encode(['entries' => ['q1|Consumer.php|14|PulsarGateProbe\SealedClock']]));

        [$status, , $stderr] = $this->analyse($tree, $tree . '/line-keyed.json');

        self::assertSame(2, $status, $stderr);
        self::assertStringContainsString('line-keyed entry', $stderr);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function unreadableEntries(): iterable
    {
        yield 'duplicate' => ['duplicate', 'duplicate entry'];
        yield 'unknown prefix' => ['q3|Consumer.php|Foo::$x', 'entry of no known shape'];
        yield 'upper-case prefix' => ['Q2|Consumer.php|Foo::$x', 'entry of no known shape'];
        yield 'not a string' => [42, 'non-string entry'];
    }

    #[Test]
    #[DataProvider('unreadableEntries')]
    public function anEntryTheGateCannotMatchIsRefused(mixed $entry, string $reason): void
    {
        $tree = $this->plantFixture();
        $entries = $this->entries($this->generateBaseline($tree));
        $planted = $entry === 'duplicate' ? [...$entries, $entries[0]] : [...$entries, $entry];
        $this->plantFile($tree, 'unreadable.json', (string) json_encode(['entries' => $planted]));

        [$status, , $stderr] = $this->analyse($tree, $tree . '/unreadable.json');

        self::assertSame(2, $status, $stderr);
        self::assertStringContainsString($reason, $stderr);
    }

    /**
     * A baseline file that lists no entries accepts nothing.
     */
    #[Test]
    public function aBaselineWithoutAListOfEntriesAcceptsNothing(): void
    {
        $tree = $this->plantFixture();
        $this->plantFile($tree, 'no-entries.json', '{"note": "nothing was recorded"}');

        [$status, $stdout, $stderr] = $this->analyse($tree, $tree . '/no-entries.json');

        self::assertSame(1, $status, $stdout . $stderr);
        self::assertStringContainsString('FAIL: 3 unbaselined finding(s)', $stderr);
        self::assertStringNotContainsString('Warning', $stdout . $stderr);
    }

    /**
     * Two findings under one key would let one recorded entry silence both.
     */
    #[Test]
    public function twoFindingsSharingAKeyAreRefused(): void
    {
        $tree = $this->plantFixture();
        $this->plantFile($tree, 'Twins.php', self::TWINS);

        [$status, , $stderr] = $this->analyse($tree, $tree . '/no-baseline.json');

        self::assertSame(1, $status, $stderr);
        self::assertStringContainsString('share one baseline key', $stderr);
    }

    /**
     * An entry is judged stale only by a run that analysed its file and asked its question.
     */
    #[Test]
    public function aNarrowerRunJudgesOnlyTheEntriesItCouldHaveProduced(): void
    {
        $tree = $this->plantFixture();
        $baseline = $this->generateBaseline($tree);
        $elsewhere = $this->plantTree('class-shape-elsewhere');
        $this->plantFile($elsewhere, 'SealedClock.php', self::SEALED);

        [$narrowIndex, , $stderr] = $this->runGate(['-d', 'memory_limit=2G', self::SCRIPT, '--index=' . $elsewhere, '--baseline=' . $baseline]);
        self::assertSame(0, $narrowIndex, 'entries for files outside --index were judged stale: ' . $stderr);

        [$questionOne, , $stderr] = $this->runGate(['-d', 'memory_limit=2G', self::SCRIPT, '--index=' . $tree, '--baseline=' . $baseline, '--question=1', $tree]);
        self::assertSame(0, $questionOne, 'q2 entries were judged stale by a run that asked only question 1: ' . $stderr);

        [$questionTwo, , $stderr] = $this->runGate(['-d', 'memory_limit=2G', self::SCRIPT, '--index=' . $tree, '--baseline=' . $baseline, '--question=2', $tree]);
        self::assertSame(0, $questionTwo, 'q1 entries were judged stale by a run that asked only question 2: ' . $stderr);

        [$narrowReport, , $stderr] = $this->runGate(['-d', 'memory_limit=2G', self::SCRIPT, '--index=' . $tree, '--baseline=' . $baseline, $tree . '/SealedClock.php']);
        self::assertSame(0, $narrowReport, 'entries for a file that was analysed but not reported were judged stale: ' . $stderr);
    }

    /**
     * An entry for a deleted file would silence whatever next takes the path.
     */
    #[Test]
    public function anEntryForADeletedFileIsStale(): void
    {
        $tree = $this->plantFixture();
        $entries = $this->entries($this->generateBaseline($tree));
        $ghost = str_replace('Consumer.php', 'Deleted.php', $entries[0]);
        self::assertNotSame($entries[0], $ghost);
        $this->plantFile($tree, 'deleted.json', (string) json_encode(['entries' => [...$entries, $ghost]]));

        [$status, , $stderr] = $this->analyse($tree, $tree . '/deleted.json');

        self::assertSame(1, $status, $stderr);
        self::assertStringContainsString($ghost, $stderr);
    }

    /**
     * A relative path is read from the repository root, whatever directory the gate runs in: a file that is
     * there and was not analysed is not judged, and the two that are not there are stale.
     */
    #[Test]
    public function anEntryNamesItsFileFromTheRepositoryRoot(): void
    {
        $tree = $this->plantFixture();
        $entries = [
            ...$this->entries($this->generateBaseline($tree)),
            'q2|src/Core/Version.php|Pulsar\Core\Version::$absent',
            'q2|src/Core/NoSuchFile.php|Pulsar\Core\NoSuchFile::$absent',
            'q1|src/Core/NoOtherFile.php|Pulsar\Core\NoOtherFile::$absent|property|Pulsar\Core\Version',
        ];
        $this->plantFile($tree, 'relative.json', (string) json_encode(['entries' => $entries]));

        [$status, , $stderr] = $this->runGate(
            ['-d', 'memory_limit=2G', $this->repositoryRoot() . '/' . self::SCRIPT, '--index=' . $tree, '--baseline=' . $tree . '/relative.json'],
            $tree,
        );

        self::assertSame(1, $status, $stderr);
        self::assertStringContainsString('2 baseline entries are no longer produced: remove them from', $stderr);
        self::assertStringContainsString('src/Core/NoSuchFile.php', $stderr);
        self::assertStringContainsString('src/Core/NoOtherFile.php', $stderr);
        self::assertStringNotContainsString('src/Core/Version.php', $stderr);
    }

    /**
     * Narrowing a run into the committed baseline is refused however the path is spelled.
     */
    #[Test]
    public function aNarrowedRunCannotOverwriteTheCommittedBaselineUnderAnotherSpelling(): void
    {
        $tree = $this->plantFixture();
        $committed = $this->repositoryRoot() . '/tools/php/substitutability-baseline.json';
        $before = (string) file_get_contents($committed);
        // Read-only for the run: a guard that failed could still not rewrite the committed file.
        chmod($committed, 0o444);

        try {
            [$status, , $stderr] = $this->runGate(['-d', 'memory_limit=2G', self::SCRIPT, '--index=' . $tree, '--baseline=./tools/php/../php/substitutability-baseline.json', '--generate-baseline', $tree]);
        } finally {
            chmod($committed, 0o644);
            $after = (string) file_get_contents($committed);
        }

        self::assertSame($before, $after, 'a narrowed run overwrote the committed baseline');
        self::assertSame(2, $status, $stderr);
        self::assertStringContainsString('narrow the scope only with --baseline=', $stderr);
    }

    #[Test]
    public function aStrictBaselineIsRefused(): void
    {
        $tree = $this->plantFixture();

        [$status, , $stderr] = $this->runGate(['-d', 'memory_limit=2G', self::SCRIPT, '--index=' . $tree, '--baseline=' . $tree . '/strict.json', '--generate-baseline', '--strict', $tree]);

        self::assertSame(2, $status, $stderr);
        self::assertStringContainsString('drop --strict', $stderr);
    }

    /**
     * Two anonymous classes on one line are two classes, each with its own key.
     */
    #[Test]
    public function twoAnonymousClassesOnOneLineAreKeyedApart(): void
    {
        $tree = $this->plantTree('class-shape-one-line');
        $this->plantFile($tree, 'SealedClock.php', self::SEALED);
        $this->plantFile($tree, 'Pair.php', self::ANONYMOUS_PAIR);

        $entries = $this->entries($this->generateBaseline($tree));

        self::assertNotSame([], preg_grep('/class@anonymous#1::/', $entries));
        self::assertNotSame([], preg_grep('/class@anonymous#2::/', $entries));
    }

    /**
     * readonly may be initialised in __unserialize(), so a value object rebuilding
     * itself there is still a value object and a dependency on it is not a finding.
     */
    #[Test]
    public function aWriteInUnserializeIsConstruction(): void
    {
        $tree = $this->plantTree('class-shape-unserialize');
        $this->plantFile($tree, 'Settings.php', self::SETTINGS);

        [$status, $stdout, $stderr] = $this->analyse($tree, $tree . '/no-baseline.json');

        self::assertSame(0, $status, "a write in __unserialize() made a value object a collaborator:\n" . $stdout . $stderr);
    }

    /**
     * The source with three blank lines inserted after its `declare`.
     */
    private static function shifted(string $source): string
    {
        return str_replace("declare(strict_types=1);\n", "declare(strict_types=1);\n\n\n\n", $source);
    }

    private function generateBaseline(string $tree): string
    {
        $baseline = $tree . '/baseline.json';

        [$status, $stdout, $stderr] = $this->runGate([
            '-d',
            'memory_limit=2G',
            self::SCRIPT,
            '--index=' . $tree,
            '--baseline=' . $baseline,
            '--generate-baseline',
            $tree,
        ]);

        self::assertSame(0, $status, 'the gate could not record its own findings: ' . $stdout . $stderr);

        return $baseline;
    }

    /**
     * @return list<string>
     */
    private function entries(string $baseline): array
    {
        $recorded = json_decode((string) file_get_contents($baseline), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($recorded);
        self::assertIsArray($recorded['entries'] ?? null);
        self::assertNotSame([], $recorded['entries'], 'the generated baseline is empty');

        /** @var list<string> */
        return $recorded['entries'];
    }

    private function plantFixture(): string
    {
        $tree = $this->plantTree('class-shape');

        $this->plantFile($tree, 'SealedClock.php', self::SEALED);
        $this->plantFile($tree, 'Consumer.php', self::CONSUMER);

        return $tree;
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    private function analyse(string $tree, string $baseline): array
    {
        return $this->runGate([
            '-d',
            'memory_limit=2G',
            self::SCRIPT,
            '--index=' . $tree,
            '--baseline=' . $baseline,
            $tree,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $tree, string $baseline): array
    {
        [, $stdout] = $this->runGate([
            '-d',
            'memory_limit=2G',
            self::SCRIPT,
            '--index=' . $tree,
            '--baseline=' . $baseline,
            '--json',
            $tree,
        ]);

        /** @var mixed $decoded */
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded, 'the gate no longer emits a JSON report: ' . $stdout);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<string>
     */
    private function propertyVerdicts(array $report): array
    {
        return $this->verdictsIn($report, 'mutability', 'properties');
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, string> property => its verdict, in the order the gate reports them
     */
    private function verdictsByProperty(array $report): array
    {
        return $this->byProperty($report, 'verdict');
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, string> property => what the gate says of it under this key, in its order
     */
    private function byProperty(array $report, string $key): array
    {
        $body = $report['mutability'] ?? null;
        self::assertIsArray($body);
        $rows = $body['properties'] ?? null;
        self::assertIsArray($rows);

        $said = [];

        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertArrayHasKey('property', $row);
            self::assertArrayHasKey($key, $row);
            self::assertIsString($row['property']);
            self::assertIsString($row[$key]);
            $said[$row['property']] = $row[$key];
        }

        return $said;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<string>
     */
    private function siteVerdicts(array $report): array
    {
        return $this->verdictsIn($report, 'substitutability', 'sites');
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<string>
     */
    private function verdictsIn(array $report, string $section, string $collection): array
    {
        $body = $report[$section] ?? null;

        self::assertIsArray($body, 'the JSON report has no ' . $section . ' section');

        $rows = $body[$collection] ?? null;

        self::assertIsArray($rows, 'the ' . $section . ' section has no ' . $collection . ' list');
        self::assertNotSame([], $rows, $section . ' judged nothing at all, so its verdicts prove nothing');

        $verdicts = [];

        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertArrayHasKey('verdict', $row);
            self::assertIsString($row['verdict']);
            $verdicts[] = $row['verdict'];
        }

        return $verdicts;
    }
}
