<?php

declare(strict_types=1);

namespace Rephper\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rephper\Application\OpArrayPipeline;
use Rephper\Application\PhpFileGenerator;
use Rephper\CodeGen\PhpSourceGenerator;
use Rephper\CodeGen\SourceGenerationException;
use Rephper\Ir\Document;
use Rephper\Ir\OpArray;
use Rephper\Ir\Reader;
use Rephper\Tests\Support\Process;

final class SourceGeneratorTest extends TestCase
{
    #[DataProvider('bodies')]
    public function testGeneratedBodyLintsAndIsDeterministic(string $fixture, string $opArray): void
    {
        $source = $this->generate($fixture, $opArray);
        $again = $this->generate($fixture, $opArray);

        $this->assertSame($source, $again);
        $this->assertStringStartsWith("<?php\n", $source);
        $this->assertStringNotContainsString("?>", $source);
        $this->assertStringNotContainsString("\r", $source);
        $this->lint($source);
    }

    public function testShortCircuitEvaluationSurvivesAFileRoundTrip(): void
    {
        $source = <<<'PHP'
<?php
function logical($a, $b, $c, $d)
{
    $a && recordHit(1);
    $b || recordHit(2);
    $x = ($a || $b) && ($c || $d);
    if ($x && recordHit(3)) {
        return $a || $b && recordHit(4);
    }
    return $a && ($b || $c) && $d;
}

function repeatWhile($a, $n)
{
    $i = 0;
    while ($a && $i < $n) {
        $i += 1;
    }
    return $i;
}
PHP;
        $runner = <<<'PHP'
function recordHit($n) { echo $n; return true; }
foreach (range(0, 15) as $bits) {
    var_dump(logical($bits & 1, $bits & 2, $bits & 4, $bits & 8));
}
var_dump(repeatWhile(false, 2), repeatWhile(true, 2));
PHP;

        $generated = $this->roundTrip($source, $runner);
        $this->assertStringContainsString('($a || $b) && ($c || $d)', $generated);
        $this->assertStringContainsString('while ($a && $i < $n)', $generated);
    }

    public function testMemberCallsAndConstructorsSurviveAFileRoundTrip(): void
    {
        $source = <<<'PHP'
<?php
namespace Example;
class Base
{
    public function __construct($n) {}
    public static function twice($n) { return $n * 2; }
}
class Box extends Base
{
    public $value;
    public function __construct($value) { parent::__construct($value); $this->value = $value; }
    private function same() { return $this; }
    public function read() { return $this->value; }
    public function copy() { return new self(value: $this->value); }
    public function plus($n) { return new self($this->same()->read() + $n); }
    public static function make($n) { return new static(parent::twice($n)); }
    public static function run($n) { return self::make($n)->plus(n: $n)->read(); }
}
function calls($class, $method, $args, $ok)
{
    new Recorder(1);
    $x = new $class(2);
    $y = $x->{$method}(...$args);
    $factory = 'make';
    $z = $class::{$factory}($y->copy()->read());
    $ok && $z->read();
    return (new Box(Box::run($z->read())))->plus($x->read())->read();
}
PHP;
        $runner = <<<'PHP'
class Recorder
{
    public function __construct($n) { echo $n; }
}
var_dump(calls(Box::class, 'plus', [3], true));
PHP;
        $generated = $this->roundTrip($source, $runner);
        $this->assertStringContainsString('parent::__construct($value);', $generated);
        $this->assertStringContainsString('new static(parent::twice($n))', $generated);
        $this->assertStringContainsString('new self(value: $this->value)', $generated);
        $this->assertStringContainsString('self::make($n)->plus(n: $n)->read()', $generated);
        $this->assertStringContainsString('$this->same()->read()', $generated);
        $this->assertStringContainsString('$x->{$method}(...$args)', $generated);
        $this->assertStringContainsString('$class::{$factory}($y->copy()->read())', $generated);
        $this->assertStringContainsString('new \\Example\\Recorder(1);', $generated);
    }

    public function testTernariesAndCoalescingPreserveLazyEvaluation(): void
    {
        $source = <<<'PHP'
<?php
function choose($a, $b, $c, $items, $obj)
{
    $left = mark($a) ?: mark($b);
    $right = $obj->missing ?? $items['key'] ?? mark($c);
    $a ? mark(1) : mark(2);
    return mark($a && $b ? ($left ? mark(3) : mark(4)) : ($right ?? mark(5)));
}
PHP;
        $runner = <<<'PHP'
function mark($x) { var_dump($x); return $x; }
foreach ([null, false, 0, 1, 'yes'] as $a) {
    foreach ([null, false, 2] as $b) {
        var_dump(choose($a, $b, null, [], new stdClass()));
        var_dump(choose($a, $b, 9, ['key' => $a], (object) ['missing' => $b]));
    }
}
PHP;
        $generated = $this->roundTrip($source, $runner);
        $this->assertStringContainsString('mark($a) ?: mark($b)', $generated);
        $this->assertStringContainsString('$obj->missing ?? $items[\'key\'] ?? mark($c)', $generated);
        $this->assertStringContainsString('$a && $b ? ($left ? mark(3) : mark(4))', $generated);
    }

    public function testNullsafeChainsAndCoalescingWritesPreserveSideEffects(): void
    {
        $source = <<<'PHP'
<?php
function inspectNode($node, $other)
{
    $node?->child?->record(mark(1));
    $item = $node?->child?->items['key'];
    $value = lookup($node)?->child?->read($other?->value, mark(2)) ?? mark(3);
    return $node ? $node?->child->value ?? $value : $item;
}

function fill($a, $b, $items, $obj, $key)
{
    $a ??= $b ??= mark(4);
    $items['fixed'] ??= mark(5);
    $items[$key] ??= mark(6);
    $obj->value ??= mark(7);
    $other = $a ?? ($b = mark(8));
    return report($a, $b, $items, $obj->value, $other);
}
PHP;
        $runner = <<<'PHP'
class Node
{
    public $items = ['key' => 10];
    public $value = 11;
    public $child;
    public function record($x) { echo 'record', $x; }
    public function read($x, $y) { echo 'read', $x; return $y; }
}
function lookup($node) { echo 'lookup'; return $node; }
function mark($n) { echo 'mark', $n; return $n; }
function report(...$args) { return $args; }
$node = new Node();
var_dump(inspectNode(null, null), inspectNode($node, null));
$node->child = new Node();
var_dump(inspectNode($node, null), inspectNode($node, $node));
foreach ([null, 0, false, '', 42] as $v) {
    var_dump(fill($v, null, ['fixed' => $v], (object) ['value' => $v], 'key'));
}
var_dump(fill(null, false, [], new stdClass(), 'fixed'));
PHP;
        $generated = $this->roundTrip($source, $runner);
        $this->assertStringContainsString('lookup($node)?->child?->read($other?->value, mark(2))', $generated);
        $this->assertStringContainsString('$node?->child->value ?? $value', $generated);
        $this->assertStringContainsString('$a ??= $b ??= mark(4);', $generated);
        $this->assertStringContainsString('$items[$key] ??= mark(6);', $generated);
        $this->assertStringContainsString('$obj->value ??= mark(7);', $generated);
        $this->assertStringContainsString('$a ?? ($b = mark(8))', $generated);
    }

    private function roundTrip(string $source, string $runner): string
    {
        $php = getenv('REPHPER_PHP') ?: PHP_BINARY;
        $extension = getenv('REPHPER_EXTENSION') ?: dirname(__DIR__, 2) . '/extension/modules/rephper.so';
        if (!is_file($extension)) {
            $this->markTestSkipped('Rephper extension is not built.');
        }

        $file = tempnam(sys_get_temp_dir(), 'rephper-round-trip-');
        $ir = tempnam(sys_get_temp_dir(), 'rephper-ir-');
        try {
            file_put_contents($file, $source);
            $command = ['env', 'REPHPER_IR=' . $ir, $php, '-n', '-d', 'zend_extension=' . $extension, '-l', $file];
            $compile = Process::run($command);
            $this->assertSame(0, $compile['exit'], $compile['stderr']);
            $json = file_get_contents($ir);
            $this->assertSame($compile, Process::run($command));
            $this->assertSame($json, file_get_contents($ir));
            $generated = (new PhpFileGenerator())->generate((new Reader())->readString($json));

            $outputs = [];
            foreach ([$source, $generated] as $program) {
                file_put_contents($file, $program . "\n" . $runner);
                $run = Process::run([$php, '-n', $file]);
                $this->assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
                $outputs[] = $run['stdout'];
            }
            $this->assertSame($outputs[0], $outputs[1], $generated);

            return $generated;
        } finally {
            unlink($file);
            unlink($ir);
        }
    }

    public function testScalarBodyKeepsLiteralValues(): void
    {
        $source = $this->generate('Common/Scalars.json', 'main');

        $this->assertStringContainsString('-0.0', $source);
        $this->assertStringContainsString('NAN', $source);
        $this->assertStringContainsString('INF', $source);
        $this->assertStringContainsString("['inner' => [1, 2]]", $source);
        $this->lint($source);
    }

    public function testAGenerationFailureDoesNotLeaveASourceFile(): void
    {
        $output = tempnam(sys_get_temp_dir(), 'rephper-partial-');
        $this->assertNotFalse($output);
        unlink($output);

        try {
            $source = $this->generate('Common/Expressions.json', 'callThenAdd');
            file_put_contents($output, $source);
            $this->fail('Generated source for an unsupported expression.');
        } catch (SourceGenerationException $exception) {
            $this->assertStringContainsString('STRLEN', $exception->getMessage());
            $this->assertSame(2, $exception->opline);
            $this->assertFileDoesNotExist($output);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bodies(): array
    {
        $cases = [
            'Common/Arithmetic.json' => ['calculate', 'main'],
            'Common/Scalars.json' => ['scale', 'main'],
            'Common/Expressions.json' => ['arithmetic', 'precedence', 'strings', 'calledSideEffect'],
            'Common/Calls.json' => ['namedArgs', 'unpacked', 'referenced', 'callsByReference', 'methodCall', 'constructed', 'withNew'],
            'Common/Conditionals.json' => ['plainIf', 'ifElseIf', 'nestedIf', 'andCond', 'orCond'],
            'Common/WhileDo.json' => ['emptyWhile', 'emptyDo'],
            'Common/ForLoops.json' => ['check', 'step'],
            'Common/ForeachLoops.json' => ['simple', 'withKey', 'breakTwo'],
            'Common/Switches.json' => ['fallthrough', 'sharedLabels', 'continueOnly', 'defaultFirst'],
            'Common/MatchExpressions.json' => ['withDefault', 'withoutDefault', 'nested', 'defaultFirst', 'boolArms'],
            'Common/TryCatch.json' => ['union', 'noVar', 'tryFinally', 'tryCatchFinally', 'nested'],
            'Common/Finally.json' => ['simple', 'breakTwo', 'nested'],
            'Common/Statements.json' => ['echoValue', 'returnExpression', 'throwLiteral'],
            'PHP/8.0/MatchExpression.json' => ['classify'],
        ];
        $provider = [];
        foreach ($cases as $fixture => $names) {
            foreach ($names as $name) {
                $provider[$fixture . ' ' . $name] = [$fixture, $name];
            }
        }

        return $provider;
    }

    private function generate(string $fixture, string $name): string
    {
        $document = $this->document($fixture);
        $opArray = $name === 'main' ? $document->opArrayNamed(null) : $document->opArrayNamed($name);
        $this->assertInstanceOf(OpArray::class, $opArray);

        return (new PhpSourceGenerator())->generate((new OpArrayPipeline())->structure($document, $opArray));
    }

    private function document(string $fixture): Document
    {
        $json = (string) file_get_contents(dirname(__DIR__, 2) . '/tests/Expected/PHP/8.4/' . $fixture);
        $json = str_replace('"version": "PHP_VERSION"', '"version": "8.4.27"', $json);
        $json = str_replace('"version_id": 0', '"version_id": 80427', $json);

        return (new Reader())->readString($json);
    }

    private function lint(string $source): void
    {
        $file = tempnam(sys_get_temp_dir(), 'rephper-generated-');
        $this->assertNotFalse($file);
        $php = $file . '.php';
        rename($file, $php);
        file_put_contents($php, $source);
        $result = Process::run(['php8.4', '-n', '-l', $php]);
        unlink($php);
        $this->assertSame(0, $result['exit'], $source . "\n" . $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('No syntax errors detected', $result['stdout']);
    }
}
