<?php

declare(strict_types=1);

namespace Rephper\Expr;

use Rephper\Cfg\Graph;
use Rephper\Ir\Instruction;
use Rephper\Ir\Literal as IrLiteral;
use Rephper\Ir\OpArray;
use Rephper\Ir\Operand;

/**
 * Reconstructs expressions from basic blocks and short-circuit branches.
 *
 * Only validated short-circuit regions share temporary slots across blocks.
 * A value defined on another path stays unresolved.
 * MatchReconstructor then rebuilds a jump-table match whose arms meet again
 * after the branch. Blocks that contain no MATCH are unchanged.
 */
final class Reconstructor
{
    /** @var array<string, string> */
    private const BINARY = [
        'ADD' => '+',
        'SUB' => '-',
        'MUL' => '*',
        'DIV' => '/',
        'MOD' => '%',
        'CONCAT' => '.',
        'IS_IDENTICAL' => '===',
        'IS_NOT_IDENTICAL' => '!==',
        'IS_EQUAL' => '==',
        'IS_NOT_EQUAL' => '!=',
        'IS_SMALLER' => '<',
        'IS_SMALLER_OR_EQUAL' => '<=',
    ];

    /** @var array<string, string> */
    private const UNARY = [
        'BOOL_NOT' => '!',
        'BW_NOT' => '~',
        'BOOL' => 'bool',
    ];

    /**
     * PHP 8.4 opcode numbers stored in ASSIGN_OP's extended_value.
     *
     * @var array<int, string>
     */
    private const COMPOUND = [
        1 => '+',
        2 => '-',
        3 => '*',
        4 => '/',
        5 => '%',
        8 => '.',
    ];

    /** @var list<string> */
    private const RECORDED = ['RECV', 'RECV_INIT', 'RECV_VARIADIC', 'VERIFY_RETURN_TYPE', 'VERIFY_NEVER_TYPE'];

    private const IDENTIFIER = '/\A[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*\z/';

    /** @var list<string> */
    private const NAMED_INIT = ['INIT_FCALL', 'INIT_FCALL_BY_NAME', 'INIT_NS_FCALL_BY_NAME'];

    /**
     * Call initiators this pass does not turn into a FunctionCall.
     * They still open a frame so their sends are not attached to an outer call.
     *
     * @var list<string>
     */
    private const OPAQUE_INIT = [
        'INIT_DYNAMIC_CALL',
        'INIT_USER_CALL',
    ];

    /** @var list<string> */
    private const EXECUTE = ['DO_ICALL', 'DO_UCALL', 'DO_FCALL', 'DO_FCALL_BY_NAME'];

    private const MEMBER_INIT = ['INIT_METHOD_CALL', 'INIT_STATIC_METHOD_CALL', 'NEW'];

    private const PARENT_HOOK_INIT = 'INIT_PARENT_PROPERTY_HOOK_CALL';

    /** @var list<string> */
    private const VALUE_SEND = ['SEND_VAL', 'SEND_VAR', 'SEND_VAL_EX', 'SEND_VAR_EX', 'SEND_VAR_NO_REF_EX'];

    /**
     * @var list<array{
     *     kind: string,
     *     init: Instruction,
     *     name: string|Expression,
     *     receiver?: string|Expression|null,
     *     checkedSend?: int,
     *     hook: string,
     *     positionalExpected: int,
     *     arguments: list<Argument>,
     *     instructions: list<Instruction>,
     *     checksUndefinedArguments: bool,
     *     sawNamedOrUnpack: bool
     * }>
     */
    private array $calls = [];

    /** @var array<string, Expression> */
    private array $defined = [];

    /** @var list<string> */
    private array $pending = [];

    /** @var list<Expression> */
    private array $roots = [];

    /** @var list<Diagnostic> */
    private array $diagnostics = [];

    private string $blockId = '';

    /** @var array<int, true> Guarded property and method access oplines. */
    private array $nullsafe = [];

    private int $skipIndex = -1;

    public function reconstruct(OpArray $opArray, Graph $graph): Reconstruction
    {
        if ($graph->opArrayId !== $opArray->id) {
            throw new ExpressionException(
                'Graph ' . $graph->opArrayId . ' does not belong to op array ' . $opArray->id
            );
        }

        $pairs = $graph->shortCircuits ?: ShortCircuit::pairs($opArray, $graph);
        $this->nullsafe = [];
        $continuations = [];
        $trueEnds = [];
        $writes = [];
        $assignments = [];
        $guardedUntil = -1;
        foreach ($pairs as $jump => $end) {
            $continuations[$jump + 1] = $continuations[$end + 1] = true;
            $branch = $opArray->instruction($jump);
            if ($branch->opcode === 'COALESCE') {
                $write = CoalescingWrite::find($opArray, $branch, $end);
                if ($write !== null) {
                    $writes[$write] = true;
                    $assignments[$end] = true;
                }
            } elseif ($branch->opcode === 'JMP_NULL') {
                $this->nullsafe[$jump + 1] = true;
            } elseif ($branch->opcode === 'JMP') {
                $trueEnds[$jump - 1] = $end;
            }
        }

        $lastRead = $pairs === [] ? [] : $this->lastTemporaryReads($opArray);
        $blocks = [];
        $this->diagnostics = [];
        $operands = [];
        $trueValues = [];
        foreach ($graph->blocks as $block) {
            if (!isset($continuations[$block->start])) {
                $this->defined = $this->pending = $this->calls = [];
            }
            $this->roots = [];
            $this->blockId = $block->id;
            $this->skipIndex = -1;

            foreach ($block->instructions as $instruction) {
                $index = $instruction->index;
                if ($index === $this->skipIndex) {
                    $this->skipIndex = -1;
                    continue;
                }
                if ($instruction->opcode === 'JMP_NULL' && isset($pairs[$index])) {
                    // The guarded access reads the receiver, exactly once.
                    $guardedUntil = max($guardedUntil, $pairs[$index]);
                    continue;
                }
                $before = count($this->roots);
                if (isset($writes[$index])) {
                    if ($instruction->opcode === 'ASSIGN') {
                        $value = $this->value($opArray, $instruction, $instruction->op2);
                    } else {
                        $data = $opArray->instruction($index + 1);
                        $value = $this->value($opArray, $data, $data->op1);
                        $this->skipIndex = $data->index;
                    }
                    $this->store($instruction, $value);
                } elseif ($index <= $guardedUntil && $instruction->opcode === 'FETCH_DIM_R') {
                    $this->fetchDimension($opArray, $instruction);
                } elseif (isset($trueEnds[$index])) {
                    $trueValues[$trueEnds[$index]] = $this->armValue($opArray, $instruction);
                    $this->defined = [];
                    $this->skipIndex = $index + 1;
                } elseif (isset($pairs[$index])) {
                    $left = $this->value($opArray, $instruction, $instruction->op1);
                    // Only the combined expression escapes the conditional arms.
                    $operands[$pairs[$index]] = [$instruction, $left, $this->defined, $this->pending, $this->calls];
                    $this->defined = $this->pending = $this->calls = [];
                } elseif (isset($operands[$index])) {
                    $right = $this->armValue($opArray, $instruction);
                    [$jump, $left, $this->defined, $this->pending, $this->calls] = $operands[$index];
                    unset($operands[$index]);
                    $used = ($lastRead[$instruction->result->index] ?? -1) > $index;
                    $this->conditional(
                        $instruction, $jump, $left, $trueValues[$index] ?? null, $right, $used, isset($assignments[$index]),
                    );
                    unset($trueValues[$index]);
                } else {
                    $this->instruction($opArray, $instruction);
                }
                if (($operands !== [] || $index < $guardedUntil) && count($this->roots) !== $before) {
                    throw new ExpressionException('Unexpected statement inside short-circuit operand at opline ' . $index);
                }
            }
            if (!isset($continuations[$block->end])) {
                $this->abandonCalls($opArray, 'function call does not finish in this block');
                foreach ($this->pending as $slot) {
                    $this->roots[] = $this->defined[$slot];
                }
            }
            $blocks[] = new BlockExpressions($block->id, $block->start, $block->end, $this->roots);
        }

        return (new MatchReconstructor())->reconstruct(
            $opArray,
            $graph,
            new Reconstruction($blocks, $this->diagnostics),
        );
    }

    /** @return array<int, int> Last read opline by temporary slot. */
    private function lastTemporaryReads(OpArray $opArray): array
    {
        $reads = [];
        foreach ($opArray->instructions as $instruction) {
            foreach ([$instruction->op1, $instruction->op2] as $operand) {
                if ($operand->kind === 'tmp') {
                    $reads[$operand->index] = $instruction->index;
                }
            }
        }

        return $reads;
    }

    private function armValue(OpArray $opArray, Instruction $instruction): Expression
    {
        $value = $this->value($opArray, $instruction, $instruction->op1);
        if ($this->pending !== [] || $this->calls !== []) {
            throw new ExpressionException('Incomplete conditional operand at opline ' . $instruction->index);
        }

        return $value;
    }

    private function conditional(
        Instruction $end,
        Instruction $jump,
        Expression $left,
        ?Expression $ifTrue,
        Expression $right,
        bool $used,
        bool $assignment,
    ): void {
        $expression = match ($jump->opcode) {
            'JMPZ', 'JMP_SET' => new Ternary($jump->index, $jump->line, $left, $ifTrue, $right),
            'COALESCE' => new Binary($jump->index, $jump->line, $assignment ? '??=' : '??', $left, $right),
            'JMPZ_EX' => new Binary($jump->index, $jump->line, '&&', $left, $right),
            'JMPNZ_EX' => new Binary($jump->index, $jump->line, '||', $left, $right),
        };
        if ($used) {
            $this->store($end, $expression);
        } else {
            // Preserve side effects before any following statement in the join.
            $this->roots[] = $expression;
        }
    }

    private function instruction(OpArray $opArray, Instruction $instruction): void
    {
        if ($instruction->opcode === 'FREE' && $this->slot($instruction->op1) !== null) {
            $slot = $this->slot($instruction->op1);
            $value = $this->defined[$slot] ?? null;
            $standalone = $value instanceof PropertyFetch
                || $value instanceof DimensionFetch
                || $value instanceof Ternary
                || ($value instanceof Binary && in_array($value->operator, ['??', '??='], true))
                || ($value instanceof FunctionCall && $value->initOpcode === 'NEW');
            if ($standalone && in_array($slot, $this->pending, true)) {
                $this->roots[] = $this->value($opArray, $instruction, $instruction->op1);

                return;
            }
        }
        if ($instruction->opcode === 'FETCH_CLASS' && $instruction->op1->value === 512) {
            $next = $opArray->instruction($instruction->index + 1);
            if (in_array($next?->opcode, ['NEW', 'INIT_STATIC_METHOD_CALL'], true)
                && $instruction->result->kind === 'var' && $this->slot($instruction->result) === $this->slot($next->op1)
                && in_array($instruction->op2->kind, ['cv', 'var', 'tmp'], true)) {
                $this->store($instruction, $this->value($opArray, $instruction, $instruction->op2));

                return;
            }
        }
        if ($instruction->opcode === 'CALLABLE_CONVERT') {
            $this->releaseCallable($opArray, $instruction);

            return;
        }
        if ($this->isInitiator($instruction->opcode)) {
            $this->openCall($opArray, $instruction);

            return;
        }
        if ($this->calls !== []) {
            if ($instruction->opcode === 'CHECK_FUNC_ARG' && $this->propertyArgument($opArray, $instruction)) {
                return;
            }
            if ($this->isCallStep($instruction->opcode)) {
                $this->continueCall($opArray, $instruction);

                return;
            }
            if ($this->slot($instruction->result) === null) {
                $this->abandonCalls($opArray, 'function call was interrupted by ' . $instruction->opcode);
            }
        }

        $this->ordinary($opArray, $instruction);
    }

    private function ordinary(OpArray $opArray, Instruction $instruction): void
    {
        if (isset(self::BINARY[$instruction->opcode])) {
            $this->store($instruction, new Binary(
                $instruction->index,
                $instruction->line,
                self::BINARY[$instruction->opcode],
                $this->value($opArray, $instruction, $instruction->op1),
                $this->value($opArray, $instruction, $instruction->op2),
            ));

            return;
        }
        if (isset(self::UNARY[$instruction->opcode])) {
            $this->store($instruction, new Unary(
                $instruction->index,
                $instruction->line,
                self::UNARY[$instruction->opcode],
                $this->value($opArray, $instruction, $instruction->op1),
            ));

            return;
        }

        match ($instruction->opcode) {
            'ASSIGN' => $this->assign($opArray, $instruction, null),
            'ASSIGN_OP' => $this->assignOp($opArray, $instruction),
            'FETCH_THIS' => $this->store($instruction, new ThisReference($instruction->index, $instruction->line)),
            'ASSIGN_OBJ' => $this->assignObject($opArray, $instruction),
            'FETCH_DIM_IS' => $this->fetchDimension($opArray, $instruction),
            'FETCH_OBJ_R', 'FETCH_OBJ_W', 'FETCH_OBJ_IS' => $this->fetchObject($opArray, $instruction),
            'RETURN', 'RETURN_BY_REF' => $this->roots[] = new ReturnValue(
                $instruction->index,
                $instruction->line,
                $this->value($opArray, $instruction, $instruction->op1),
            ),
            default => $this->opaque($opArray, $instruction),
        };
    }

    private function assign(OpArray $opArray, Instruction $instruction, ?string $operator): void
    {
        if ($instruction->op1->kind !== 'cv' || $instruction->op1->name === null) {
            $this->opaque($opArray, $instruction, 'assignment target is not a compiled variable');

            return;
        }

        $this->store($instruction, new Assignment(
            $instruction->index,
            $instruction->line,
            $instruction->op1->name,
            $this->value($opArray, $instruction, $instruction->op2),
            $operator,
        ));
    }

    private function assignOp(OpArray $opArray, Instruction $instruction): void
    {
        $operator = self::COMPOUND[$instruction->extendedValue] ?? null;
        if ($operator === null) {
            $this->opaque(
                $opArray,
                $instruction,
                'ASSIGN_OP extended_value ' . $instruction->extendedValue . ' is not a supported compound operator'
            );

            return;
        }

        $this->assign($opArray, $instruction, $operator);
    }

    private function assignObject(OpArray $opArray, Instruction $instruction): void
    {
        $next = $opArray->instruction($instruction->index + 1);
        if ($next === null || $next->opcode !== 'OP_DATA') {
            $this->opaque($opArray, $instruction, 'object assignment has no value');

            return;
        }
        $this->skipIndex = $next->index;
        if ($instruction->op1->kind !== 'this' || $instruction->result->kind !== 'unused') {
            $this->opaque($opArray, $instruction, 'object assignment is not a write to $this');

            return;
        }
        $name = $this->literalString($opArray, $instruction, $instruction->op2);
        if (!is_string($name) || preg_match(self::IDENTIFIER, $name) !== 1) {
            $this->opaque($opArray, $instruction, 'object property name cannot be reconstructed');

            return;
        }

        $this->store($instruction, new PropertyAssignment(
            $instruction->index,
            $instruction->line,
            $name,
            $this->value($opArray, $next, $next->op1),
        ));
    }

    private function fetchDimension(OpArray $opArray, Instruction $instruction): void
    {
        $this->store($instruction, new DimensionFetch(
            $instruction->index,
            $instruction->line,
            $this->value($opArray, $instruction, $instruction->op1),
            $this->value($opArray, $instruction, $instruction->op2),
        ));
    }

    private function fetchObject(OpArray $opArray, Instruction $instruction): void
    {
        // extended_value is a runtime-cache byte offset. The low bits are fetch
        // flags: ZEND_FETCH_REF is 1 and ZEND_FETCH_DIM_WRITE is 2. A later
        // property in the same op array has a non-zero cache slot and is still
        // `$this->name`. A by-reference read, including `&get`, is FETCH_OBJ_W
        // with only the reference flag. A dimension write is a different expression.
        $variable = in_array($instruction->op1->kind, ['cv', 'tmp', 'var'], true) && $instruction->opcode !== 'FETCH_OBJ_W';
        if ((!$variable && $instruction->op1->kind !== 'this') || !$this->plainPropertyFetch($instruction)) {
            $this->opaque($opArray, $instruction, 'unsupported object property read');

            return;
        }
        if ($instruction->result->kind !== 'tmp' && $instruction->result->kind !== 'var') {
            $this->opaque($opArray, $instruction, 'object property fetch has no result');

            return;
        }
        $name = $this->literalString($opArray, $instruction, $instruction->op2);
        if (!is_string($name) || preg_match(self::IDENTIFIER, $name) !== 1) {
            $this->opaque($opArray, $instruction, 'object property name cannot be reconstructed');

            return;
        }

        $this->store($instruction, new PropertyFetch(
            $instruction->index,
            $instruction->line,
            $name,
            $variable ? $this->value($opArray, $instruction, $instruction->op1) : null,
            isset($this->nullsafe[$instruction->index]),
        ));
    }

    private function plainPropertyFetch(Instruction $instruction): bool
    {
        if (in_array($instruction->opcode, ['FETCH_OBJ_R', 'FETCH_OBJ_IS'], true)) {
            return ($instruction->extendedValue & 1) === 0;
        }

        return in_array($instruction->opcode, ['FETCH_OBJ_W', 'FETCH_OBJ_FUNC_ARG'], true) && ($instruction->extendedValue & 3) === 1;
    }

    private function isInitiator(string $opcode): bool
    {
        return in_array($opcode, self::NAMED_INIT, true)
            || in_array($opcode, self::MEMBER_INIT, true)
            || in_array($opcode, self::OPAQUE_INIT, true)
            || $opcode === self::PARENT_HOOK_INIT;
    }

    private function isCallStep(string $opcode): bool
    {
        return str_starts_with($opcode, 'SEND_')
            || $opcode === 'CHECK_UNDEF_ARGS'
            || in_array($opcode, self::EXECUTE, true);
    }

    private function openCall(OpArray $opArray, Instruction $instruction): void
    {
        if ($instruction->opcode === self::PARENT_HOOK_INIT) {
            $this->openParentHook($opArray, $instruction);

            return;
        }
        $name = null;
        $receiver = null;
        $member = in_array($instruction->opcode, self::MEMBER_INIT, true);
        if ($member) {
            $object = $instruction->opcode === 'INIT_METHOD_CALL';
            $constructor = $instruction->opcode === 'NEW';
            $receiver = $object
                ? $this->callOperand($opArray, $instruction, $instruction->op1)
                : $this->classOperand($opArray, $instruction);
            $implicitThis = $object && in_array($instruction->op1->kind, ['unused', 'this'], true);
            if ($receiver !== null || $implicitThis) {
                // PHP omits op2 for an explicit parent::__construct() or self::__construct().
                $explicitConstructor = !$object && $instruction->op2->kind === 'unused';
                $name = $constructor || $explicitConstructor
                    ? '__construct'
                    : $this->callOperand($opArray, $instruction, $instruction->op2);
            }
            if ($constructor ? $instruction->result->kind !== 'var' : $instruction->result->kind !== 'unused') {
                $name = null;
            }
        } elseif (in_array($instruction->opcode, self::NAMED_INIT, true)) {
            $name = $this->literalString($opArray, $instruction, $instruction->op2);
        }
        $named = $name !== null;
        $this->calls[] = [
            'kind' => $named ? ($member ? 'member' : 'named') : 'opaque',
            'receiver' => $receiver,
            'init' => $instruction,
            'name' => $name ?? '',
            'hook' => '',
            'positionalExpected' => $named ? $instruction->extendedValue : 0,
            'arguments' => [],
            'instructions' => [$instruction],
            'checksUndefinedArguments' => false,
            'sawNamedOrUnpack' => false,
        ];
    }

    private function callOperand(OpArray $opArray, Instruction $init, Operand $operand): string|Expression|null
    {
        if ($operand->kind === 'const') {
            return $this->literalString($opArray, $init, $operand);
        }
        if (in_array($operand->kind, ['cv', 'tmp', 'var'], true)) {
            return $this->value($opArray, $init, $operand);
        }

        return null;
    }

    private function classOperand(OpArray $opArray, Instruction $init): string|Expression|null
    {
        if ($init->op1->kind === 'unused') {
            // PHP 8.4 combines ZEND_FETCH_CLASS_EXCEPTION with the relative class kind.
            return match ($init->op1->value) {
                513 => 'self',
                514 => 'parent',
                515 => 'static',
                default => null,
            };
        }

        return $this->callOperand($opArray, $init, $init->op1);
    }

    /**
     * `op2` is the hook kind. The exporter omits the sentinel 0, so a missing
     * value is get. 1 is set. The parent class name is not an operand.
     */
    private function openParentHook(OpArray $opArray, Instruction $instruction): void
    {
        $property = $this->literalString($opArray, $instruction, $instruction->op1);
        $hook = $this->parentHookKind($instruction);
        $reason = null;
        if (!is_string($property) || preg_match(self::IDENTIFIER, $property) !== 1) {
            $reason = 'parent property hook call has no property name';
        } elseif ($hook === null) {
            $reason = 'parent property hook kind is not get or set';
        } elseif ($instruction->result->kind !== 'unused') {
            $reason = 'parent property hook call init has a result';
        }
        if ($reason !== null) {
            $this->rejectParentInit($opArray, $instruction, $reason);

            return;
        }
        $this->calls[] = [
            'kind' => 'parent-hook',
            'init' => $instruction,
            'name' => $property,
            'hook' => $hook,
            'positionalExpected' => $instruction->extendedValue,
            'arguments' => [],
            'instructions' => [$instruction],
            'checksUndefinedArguments' => false,
            'sawNamedOrUnpack' => false,
        ];
    }

    private function parentHookKind(Instruction $instruction): ?string
    {
        if ($instruction->op2->kind !== 'unused') {
            return null;
        }
        if ($instruction->op2->value === null || $instruction->op2->value === 0) {
            return 'get';
        }
        if ($instruction->op2->value === 1) {
            return 'set';
        }

        return null;
    }

    private function rejectParentInit(OpArray $opArray, Instruction $instruction, string $reason): void
    {
        $index = array_key_last($this->calls);
        if ($index !== null) {
            $this->failFrame($opArray, $index, $instruction, $reason);

            return;
        }
        $this->opaque($opArray, $instruction, $reason);
    }

    // PHP decides at runtime whether a property argument is passed by reference.
    // Keep the original property expression so the generated call does the same.
    private function propertyArgument(OpArray $opArray, Instruction $check): bool
    {
        $index = array_key_last($this->calls);
        $fetch = $opArray->instruction($check->index + 1);
        $send = $opArray->instruction($check->index + 2);
        if (!in_array($this->calls[$index]['kind'], ['member', 'named'], true) || $fetch?->opcode !== 'FETCH_OBJ_FUNC_ARG'
            || $send?->opcode !== 'SEND_FUNC_ARG' || $fetch->result->kind !== 'var'
            || $this->slot($fetch->result) !== $this->slot($send->op1)
            || $check->op2->kind !== $send->op2->kind || $check->op2->value !== $send->op2->value
            || $this->literalString($opArray, $check, $check->op2) !== $this->literalString($opArray, $send, $send->op2)) {
            return false;
        }

        $this->calls[$index]['instructions'][] = $check;
        $this->calls[$index]['checkedSend'] = $send->index;
        $this->fetchObject($opArray, $fetch);
        $this->skipIndex = $fetch->index;

        return true;
    }

    private function continueCall(OpArray $opArray, Instruction $instruction): void
    {
        $index = array_key_last($this->calls);
        if ($index === null) {
            $this->ordinary($opArray, $instruction);

            return;
        }
        if (str_starts_with($instruction->opcode, 'SEND_')) {
            if ($this->calls[$index]['kind'] === 'opaque') {
                $this->calls[$index]['instructions'][] = $instruction;

                return;
            }
            $this->namedSend($opArray, $index, $instruction, $this->calls[$index]['kind'] === 'parent-hook');

            return;
        }
        if ($instruction->opcode === 'CHECK_UNDEF_ARGS') {
            if ($this->calls[$index]['checksUndefinedArguments']) {
                $this->failFrame($opArray, $index, $instruction, 'function call has a repeated CHECK_UNDEF_ARGS');

                return;
            }
            $this->calls[$index]['checksUndefinedArguments'] = true;
            $this->calls[$index]['instructions'][] = $instruction;

            return;
        }
        $this->finishFrame($opArray, $index, $instruction);
    }

    private function namedSend(OpArray $opArray, int $index, Instruction $instruction, bool $parentHook = false): void
    {
        $checked = ($this->calls[$index]['checkedSend'] ?? null) === $instruction->index;
        $shape = $this->sendShape($opArray, $instruction, $checked);
        if ($shape === null || !$this->accepts($this->calls[$index], $shape)) {
            $reason = $parentHook
                ? 'parent property hook argument could not be reconstructed'
                : 'function call argument could not be reconstructed';
            $this->failFrame($opArray, $index, $instruction, $reason);

            return;
        }
        $argument = new Argument(
            $instruction->index,
            $instruction->line,
            $instruction->opcode,
            $this->value($opArray, $instruction, $instruction->op1),
            $shape['name'],
            $shape['mode'],
            $shape['unpack'],
            $shape['position'],
        );
        $this->calls[$index]['arguments'][] = $argument;
        $this->calls[$index]['instructions'][] = $instruction;
        if ($argument->name !== null || $argument->unpack) {
            $this->calls[$index]['sawNamedOrUnpack'] = true;
        }
    }

    /**
     * @return array{name: ?string, mode: string, unpack: bool, position: ?int}|null
     */
    private function sendShape(OpArray $opArray, Instruction $instruction, bool $checked): ?array
    {
        $unpack = $instruction->opcode === 'SEND_UNPACK';
        $mode = match (true) {
            $instruction->opcode === 'SEND_REF' => Argument::REFERENCE,
            $unpack, in_array($instruction->opcode, self::VALUE_SEND, true),
            $checked && $instruction->opcode === 'SEND_FUNC_ARG' => Argument::VALUE,
            default => null,
        };
        if ($mode === null) {
            return null;
        }

        if ($unpack) {
            if ($instruction->op2->kind !== 'unused') {
                return null;
            }

            return ['name' => null, 'mode' => $mode, 'unpack' => true, 'position' => null];
        }
        if ($instruction->op2->kind === 'const') {
            $name = $this->literalString($opArray, $instruction, $instruction->op2);
            if ($name === null) {
                return null;
            }

            return ['name' => $name, 'mode' => $mode, 'unpack' => false, 'position' => null];
        }
        if ($instruction->op2->kind === 'unused' && $instruction->op2->value !== null && $instruction->op2->value >= 1) {
            return ['name' => null, 'mode' => $mode, 'unpack' => false, 'position' => $instruction->op2->value];
        }

        return null;
    }

    /**
     * @param array{kind: string, sawNamedOrUnpack: bool, positionalExpected: int, arguments: list<Argument>} $frame
     * @param array{name: ?string, mode: string, unpack: bool, position: ?int} $shape
     */
    private function accepts(array $frame, array $shape): bool
    {
        $namedOrUnpack = $shape['name'] !== null || $shape['unpack'];
        if (!$namedOrUnpack) {
            if ($frame['kind'] !== 'named' && $frame['positionalExpected'] === 0) {
                return false;
            }
            if ($frame['sawNamedOrUnpack'] || $shape['position'] === null) {
                return false;
            }
            $next = $this->positionalCount($frame) + 1;
            if ($shape['position'] !== $next) {
                return false;
            }
            if ($frame['positionalExpected'] > 0 && $shape['position'] > $frame['positionalExpected']) {
                return false;
            }

            return true;
        }

        return $frame['positionalExpected'] === 0
            || $this->positionalCount($frame) === $frame['positionalExpected'];
    }

    /**
     * @param array{arguments: list<Argument>} $frame
     */
    private function positionalCount(array $frame): int
    {
        $count = 0;
        foreach ($frame['arguments'] as $argument) {
            if ($argument->name === null && !$argument->unpack) {
                $count++;
            }
        }

        return $count;
    }

    private function finishFrame(OpArray $opArray, int $index, Instruction $instruction): void
    {
        $frame = $this->calls[$index];
        if ($frame['kind'] === 'parent-hook') {
            $this->finishParentHook($opArray, $index, $instruction);

            return;
        }
        if ($frame['kind'] === 'opaque') {
            $this->failFrame($opArray, $index, $instruction, null);

            return;
        }
        if ($frame['kind'] === 'member' && ($frame['init']->opcode === 'NEW'
            ? $instruction->result->kind !== 'unused'
            : !in_array($instruction->result->kind, ['unused', 'var', 'tmp'], true))) {
            $this->failFrame($opArray, $index, $instruction, 'invalid call result');

            return;
        }
        if (!$this->executorMatches($frame['init']->opcode, $instruction->opcode) || !$this->argumentsComplete($frame)) {
            $this->failFrame($opArray, $index, $instruction, 'function call could not be reconstructed');

            return;
        }
        array_splice($this->calls, $index);
        // NEW writes the object slot before the constructor arguments run.
        $result = $frame['init']->opcode === 'NEW' ? $frame['init'] : $instruction;
        $this->store($result, new FunctionCall(
            $instruction->index,
            $instruction->line,
            $frame['name'],
            $frame['arguments'],
            $frame['init']->opcode,
            $frame['init']->index,
            $frame['init']->extendedValue,
            $instruction->opcode,
            $instruction->extendedValue,
            $frame['checksUndefinedArguments'],
            $frame['receiver'],
            isset($this->nullsafe[$frame['init']->index]),
        ));
    }

    private function finishParentHook(OpArray $opArray, int $index, Instruction $instruction): void
    {
        $frame = $this->calls[$index];
        if ($instruction->opcode !== 'DO_FCALL' || !$this->argumentsComplete($frame)) {
            $this->failFrame($opArray, $index, $instruction, 'parent property hook call could not be reconstructed');

            return;
        }
        if ($instruction->result->kind !== 'unused' && $instruction->result->kind !== 'var' && $instruction->result->kind !== 'tmp') {
            $this->failFrame($opArray, $index, $instruction, 'parent property hook call result cannot be stored');

            return;
        }
        array_splice($this->calls, $index);
        $this->store($instruction, new ParentPropertyHookCall(
            $instruction->index,
            $instruction->line,
            $frame['name'],
            $frame['hook'],
            $frame['arguments'],
            $frame['init']->index,
            $frame['init']->extendedValue,
            $instruction->extendedValue,
            $frame['checksUndefinedArguments'],
        ));
    }

    /**
     * @param array{positionalExpected: int, arguments: list<Argument>} $frame
     */
    private function argumentsComplete(array $frame): bool
    {
        return $frame['positionalExpected'] === 0 || $this->positionalCount($frame) === $frame['positionalExpected'];
    }

    private function executorMatches(string $init, string $execute): bool
    {
        return match ($init) {
            'INIT_METHOD_CALL', 'INIT_STATIC_METHOD_CALL' => in_array($execute, ['DO_FCALL', 'DO_UCALL', 'DO_ICALL'], true),
            'NEW' => $execute === 'DO_FCALL',
            'INIT_FCALL' => $execute === 'DO_ICALL' || $execute === 'DO_UCALL',
            'INIT_FCALL_BY_NAME', 'INIT_NS_FCALL_BY_NAME' => $execute === 'DO_FCALL_BY_NAME',
            default => false,
        };
    }

    private function releaseCallable(OpArray $opArray, Instruction $instruction): void
    {
        $index = array_key_last($this->calls);
        if ($index !== null) {
            $this->failFrame($opArray, $index, null, 'first-class callable is not a function call');
        }
        $this->ordinary($opArray, $instruction);
    }

    private function abandonCalls(OpArray $opArray, string $reason): void
    {
        $frames = $this->calls;
        $this->calls = [];
        foreach ($frames as $frame) {
            $this->flushFrame($opArray, $frame, null, $this->frameReason($frame, $reason));
        }
    }

    /**
     * @param array{instructions: list<Instruction>} $frame
     */
    private function failFrame(OpArray $opArray, int $index, ?Instruction $extra, ?string $reason): void
    {
        $removed = array_splice($this->calls, $index);
        $last = array_key_last($removed);
        foreach ($removed as $position => $frame) {
            $this->flushFrame($opArray, $frame, $position === $last ? $extra : null, $reason);
        }
    }

    /**
     * @param array{instructions: list<Instruction>} $frame
     */
    private function flushFrame(OpArray $opArray, array $frame, ?Instruction $extra, ?string $reason): void
    {
        $reason = $this->frameReason($frame, $reason ?? 'function call could not be reconstructed');
        foreach ($frame['instructions'] as $instruction) {
            $this->opaque($opArray, $instruction, $reason);
        }
        if ($extra !== null) {
            $this->opaque($opArray, $extra, $reason);
        }
    }

    /**
     * @param array{kind: string} $frame
     */
    private function frameReason(array $frame, string $reason): string
    {
        if ($frame['kind'] !== 'parent-hook' || str_starts_with($reason, 'parent property hook ')) {
            return $reason;
        }
        $interrupted = 'function call was interrupted by ';
        if (str_starts_with($reason, $interrupted)) {
            return 'parent property hook call was interrupted by ' . substr($reason, strlen($interrupted));
        }
        if ($reason === 'function call does not finish in this block') {
            return 'parent property hook call does not finish in this block';
        }

        return 'parent property hook call could not be reconstructed';
    }

    private function literal(int $opline, int $line, IrLiteral $literal): Literal
    {
        return new Literal(
            $opline,
            $line,
            $literal->type,
            $literal->value,
            $this->literalElements($opline, $line, $literal),
            $literal->binary,
        );
    }

    /**
     * @return list<array{key: Literal, value: Literal}>|null
     */
    private function literalElements(int $opline, int $line, IrLiteral $literal): ?array
    {
        if ($literal->type !== 'array' || $literal->recursive) {
            return null;
        }

        $elements = [];
        foreach ($literal->elements as $element) {
            $elements[] = [
                'key' => $this->literal($opline, $line, $element['key']),
                'value' => $this->literal($opline, $line, $element['value']),
            ];
        }

        return $elements;
    }

    private function literalString(OpArray $opArray, Instruction $instruction, Operand $operand): ?string
    {
        if ($operand->kind !== 'const') {
            return null;
        }
        if ($operand->index === null) {
            throw new ExpressionException($instruction->opcode . ' at ' . $instruction->index . ' const operand is missing an index');
        }
        $literal = $opArray->literal($operand->index);
        if ($literal === null) {
            throw new ExpressionException(
                $instruction->opcode . ' at ' . $instruction->index . ' const index ' . $operand->index . ' is outside the literal table'
            );
        }
        if ($literal->type !== 'string' || !is_string($literal->value)) {
            return null;
        }

        return $literal->value;
    }

    private function store(Instruction $instruction, Expression $expression): void
    {
        $slot = $this->slot($instruction->result);
        if ($slot === null) {
            $this->roots[] = $expression;

            return;
        }
        if (in_array($slot, $this->pending, true)) {
            $this->roots[] = $this->defined[$slot];
            $this->pending = array_values(array_filter(
                $this->pending,
                static fn (string $pending): bool => $pending !== $slot
            ));
        }
        $this->defined[$slot] = $expression;
        $this->pending[] = $slot;
    }

    private function value(OpArray $opArray, Instruction $instruction, Operand $operand): Expression
    {
        if ($operand->kind === 'const') {
            if ($operand->index === null) {
                throw new ExpressionException($instruction->opcode . ' at ' . $instruction->index . ' const operand is missing an index');
            }
            $literal = $opArray->literal($operand->index);
            if ($literal === null) {
                throw new ExpressionException(
                    $instruction->opcode . ' at ' . $instruction->index . ' const index ' . $operand->index . ' is outside the literal table'
                );
            }

            return $this->literal($instruction->index, $instruction->line, $literal);
        }
        if ($operand->kind === 'cv') {
            if ($operand->name === null || $operand->index === null) {
                throw new ExpressionException($instruction->opcode . ' at ' . $instruction->index . ' compiled variable is missing its name');
            }

            return new VariableRead($instruction->index, $instruction->line, $operand->name, $operand->index);
        }
        if ($operand->kind === 'tmp' || $operand->kind === 'var') {
            if ($operand->index === null) {
                throw new ExpressionException($instruction->opcode . ' at ' . $instruction->index . ' ' . $operand->kind . ' operand is missing an index');
            }
            $slot = $operand->kind . ':' . $operand->index;
            if (!isset($this->defined[$slot])) {
                $reason = $operand->kind . ' ' . $operand->index . ' is not defined in this block';
                $this->diagnostics[] = new Diagnostic(
                    'unresolved',
                    $this->blockId,
                    $instruction->index,
                    $instruction->line,
                    $instruction->opcode,
                    $reason,
                );

                return new Unresolved($instruction->index, $instruction->line, $operand->kind, $operand->index, $reason);
            }
            $this->pending = array_values(array_filter(
                $this->pending,
                static fn (string $pending): bool => $pending !== $slot
            ));

            return $this->defined[$slot];
        }

        throw new ExpressionException(
            $instruction->opcode . ' at ' . $instruction->index . ' has operand kind ' . $operand->kind . ' where a value is required'
        );
    }

    private function opaque(OpArray $opArray, Instruction $instruction, ?string $reason = null): void
    {
        $recorded = in_array($instruction->opcode, self::RECORDED, true);
        $reason ??= $recorded
            ? 'recorded because it is not an expression'
            : 'opcode is not reconstructed as an expression';
        $expression = new Opaque(
            $instruction->index,
            $instruction->line,
            $instruction->opcode,
            $instruction->opcodeNumber,
            $instruction->extendedValue,
            $instruction->jumpTarget,
            $this->operand($opArray, $instruction, $instruction->op1, true),
            $this->operand($opArray, $instruction, $instruction->op2, true),
            $this->operand($opArray, $instruction, $instruction->result, false),
            $instruction->extra,
            $reason,
        );
        if (!$recorded) {
            $this->diagnostics[] = new Diagnostic(
                'unsupported',
                $this->blockId,
                $instruction->index,
                $instruction->line,
                $instruction->opcode,
                $reason,
            );
        }
        $slot = $this->slot($instruction->result);
        if ($slot !== null && !$recorded) {
            $this->store($instruction, $expression);

            return;
        }
        $this->roots[] = $expression;
    }

    private function operand(OpArray $opArray, Instruction $instruction, Operand $operand, bool $resolve): OperandUse
    {
        $resolved = null;
        if ($resolve && in_array($operand->kind, ['const', 'cv', 'tmp', 'var'], true)) {
            $resolved = $this->value($opArray, $instruction, $operand);
        }

        return new OperandUse(
            $operand->kind,
            $operand->index,
            $operand->name,
            $operand->target,
            $operand->value,
            $operand->id,
            $operand->jumpTable,
            $operand->smartBranch,
            $operand->encoded,
            $operand->typeCode,
            $operand->extra,
            $resolved,
        );
    }

    private function slot(Operand $operand): ?string
    {
        if (($operand->kind !== 'tmp' && $operand->kind !== 'var') || $operand->index === null) {
            return null;
        }

        return $operand->kind . ':' . $operand->index;
    }
}
