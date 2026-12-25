<?php

declare(strict_types=1);

namespace Rephper\Expr;

use Rephper\Cfg\Block;
use Rephper\Cfg\Graph;
use Rephper\Ir\OpArray;

final class ShortCircuit
{
    /**
     * Map internal jumps to the final BOOL or QM_ASSIGN. A full ternary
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
