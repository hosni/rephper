<?php

declare(strict_types=1);

namespace Rephper\Expr;

use Rephper\Cfg\Graph;
use Rephper\Ir\OpArray;

final class ShortCircuit
{
    /**
     * Map each short-circuit jump to the BOOL completing its right operand.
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
            if (!in_array($jump?->opcode, ['JMPZ_EX', 'JMPNZ_EX'], true)
                || $jump->result->kind !== 'tmp' || $jump->result->index === null) {
                continue;
            }

            $right = $blocks[$i + 1];
            if ($right->predecessors !== [$head->id] || $right->exceptionPredecessors !== []
                || $right->exceptions != $head->exceptions || isset($labels[$right->start])) {
                continue;
            }

            $lastIndex = $i + 1;
            $last = $right;
            while (isset($pairs[$last->end - 1])) {
                $lastIndex = $joins[$last->end - 1];
                $last = $blocks[$lastIndex];
            }
            $bool = $opArray->instruction($last->end - 1);
            if ($bool?->opcode !== 'BOOL' || $bool->result->kind !== 'tmp'
                || $bool->result->index !== $jump->result->index || $jump->op2->target !== $last->end) {
                continue;
            }

            $join = $blocks[$lastIndex + 1] ?? null;
            if ($join === null || $join->predecessors !== [$head->id, $last->id]
                || $join->exceptionPredecessors !== [] || $join->exceptions != $head->exceptions
                || isset($labels[$join->start])) {
                continue;
            }

            $pairs[$jump->index] = $bool->index;
            $joins[$jump->index] = $lastIndex + 1;
        }

        return $pairs;
    }
}
