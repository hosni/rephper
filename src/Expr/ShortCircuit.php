<?php

declare(strict_types=1);

namespace Rephper\Expr;

use Rephper\Cfg\Block;
use Rephper\Cfg\Graph;
use Rephper\Ir\OpArray;

final class ShortCircuit
{
    /**
     * Map internal jumps to the last instruction of each expression. A full ternary
     * includes both its JMPZ and the JMP that skips the false arm.
     * Walk backwards so a nested expression can be skipped as one unit.
     *
     * @return array<int, int>
     */
    public static function pairs(OpArray $opArray, Graph $graph): array
    {
        $labels = [];
        foreach ($opArray->labels ?? [] as $label) {
            $labels[$label->opline] = true;
        }

        $pairs = [];
        $joins = [];
        $blocks = $graph->blocks;
        for ($i = count($blocks) - 3; $i >= 0; --$i) {
            $head = $blocks[$i];
            $jump = $opArray->instruction($head->end - 1);
            if ($jump?->opcode === 'JMP_NULL') {
                $chain = self::nullsafeChain($blocks, $i, $labels, $joins);
                if ($chain !== null) {
                    [$guards, $exit] = $chain;
                    foreach ($guards as $guard) {
                        $pairs[$guard] = $blocks[$exit]->start - 1;
                    }
                    $joins[$jump->index] = $exit;
                }
                continue;
            }
            $finish = match ($jump?->opcode) {
                'JMPZ_EX', 'JMPNZ_EX' => 'BOOL',
                'COALESCE', 'JMP_SET', 'JMPZ' => 'QM_ASSIGN',
                default => null,
            };
            if ($finish === null) {
                continue;
            }

            // Each arm has one entry and can contain nested, verified expressions.
            $entry = $i + 1;
            $target = $jump->op2->target;
            $result = $jump->result;
            $first = $head;
            if ($jump->opcode === 'JMPZ') {
                $trueEnd = self::armEnd($blocks, $entry, $head, $labels, $joins);
                if ($trueEnd === null || $blocks[$trueEnd]->end !== $target) {
                    continue;
                }
                $first = $blocks[$trueEnd];
                $skip = $opArray->instruction($first->end - 1);
                $value = $opArray->instruction($first->end - 2);
                if ($skip?->opcode !== 'JMP' || $value?->opcode !== 'QM_ASSIGN'
                    || $value->index < $first->start || $jump->result->kind !== 'unused') {
                    continue;
                }
                $entry = $trueEnd + 1;
                $target = $skip->op1->target;
                $result = $value->result;
            }

            $end = self::armEnd($blocks, $entry, $head, $labels, $joins);
            if ($end === null || $blocks[$end]->end !== $target || $result->kind !== 'tmp' || $result->index === null) {
                continue;
            }
            $last = $blocks[$end];
            $value = $opArray->instruction($last->end - 1);
            if ($value?->opcode !== $finish || $value->result->kind !== 'tmp' || $value->result->index !== $result->index) {
                continue;
            }

            $join = $blocks[$end + 1] ?? null;
            if ($join === null || $join->predecessors !== [$first->id, $last->id]
                || $join->exceptionPredecessors !== [] || $join->exceptions != $head->exceptions
                || isset($labels[$join->start])) {
                continue;
            }

            $pairs[$jump->index] = $value->index;
            if ($first !== $head) {
                $pairs[$first->end - 1] = $value->index;
            }
            $joins[$jump->index] = $end + 1;
        }

        return $pairs;
    }

    /**
     * Guards on the same chain skip to one exit and write the final result.
     * Independent expressions in method arguments have their own exits.
     *
     * @param list<Block> $blocks
     * @param array<int, true> $labels
     * @param array<int, int> $joins
     * @return array{list<int>, int}|null
     */
    private static function nullsafeChain(array $blocks, int $index, array $labels, array $joins): ?array
    {
        $guards = [];
        $predecessors = [];
        $first = $blocks[$index];
        $start = $first->instructions[array_key_last($first->instructions)];
        $target = $start->op2->target;
        if ($target <= $first->end || !in_array($start->result->kind, ['var', 'tmp'], true)) {
            return null;
        }
        do {
            $head = $blocks[$index];
            $guard = $head->instructions[array_key_last($head->instructions)];
            $access = $blocks[$index + 1]->instructions[0] ?? null;
            if ($guard->opcode !== 'JMP_NULL' || $guard->op2->target !== $target
                || !in_array($guard->extendedValue, [0, 4], true)
                || $guard->result != $start->result || $access?->op1 != $guard->op1
                || !in_array($access->opcode, ['FETCH_OBJ_R', 'FETCH_OBJ_IS', 'INIT_METHOD_CALL'], true)) {
                return null;
            }
            $guards[] = $guard->index;
            $predecessors[] = $head->id;
            $index = self::armEnd($blocks, $index + 1, $head, $labels, $joins);
            if ($index === null) {
                return null;
            }
            $last = $blocks[$index];
        } while ($last->end < $target);

        $exit = $blocks[$index + 1] ?? null;
        $predecessors[] = $last->id;
        if ($exit === null || $exit->start !== $target || $exit->predecessors !== $predecessors
            || $exit->exceptionPredecessors !== [] || $exit->exceptions != $first->exceptions || isset($labels[$target])) {
            return null;
        }
        $end = $last->instructions[array_key_last($last->instructions)];
        $call = in_array($end->opcode, ['DO_FCALL', 'DO_UCALL', 'DO_ICALL'], true);
        if (!$call && !in_array($end->opcode, ['FETCH_OBJ_R', 'FETCH_OBJ_IS', 'FETCH_DIM_R', 'FETCH_DIM_IS'], true)) {
            return null;
        }
        if ($end->result != $start->result && !($call && $end->result->kind === 'unused')) {
            return null;
        }

        return [$guards, $index + 1];
    }

    /**
     * @param list<Block> $blocks
     * @param array<int, true> $labels
     * @param array<int, int> $joins
     */
    private static function armEnd(array $blocks, int $index, Block $head, array $labels, array $joins): ?int
    {
        $entry = $blocks[$index] ?? null;
        if ($entry === null || $entry->predecessors !== [$head->id] || $entry->exceptionPredecessors !== []
            || $entry->exceptions != $head->exceptions || isset($labels[$entry->start])) {
            return null;
        }
        while (isset($joins[$blocks[$index]->end - 1])) {
            $index = $joins[$blocks[$index]->end - 1];
        }

        return $index;
    }
}
