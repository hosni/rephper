<?php

declare(strict_types=1);

namespace Rephper\Expr;

use Rephper\Ir\Instruction;
use Rephper\Ir\OpArray;

/** Recognize the write back to the same lvalue in a COALESCE fallback. */
final class CoalescingWrite
{
    public static function find(OpArray $opArray, Instruction $jump, int $end): ?int
    {
        $last = $opArray->instruction($end - 1);
        $result = $opArray->instruction($end)->op1;
        if ($last->opcode === 'ASSIGN' && $jump->op1->kind === 'cv'
            && $last->op1 == $jump->op1 && $last->result == $result && $result->kind === 'tmp') {
            return $last->index;
        }
        if ($last->opcode !== 'OP_DATA' || $end - 2 <= $jump->index
            || $opArray->instruction($jump->index - 2)?->opcode === 'JMP_NULL') {
            return null;
        }

        $write = $opArray->instruction($end - 2);
        $read = $opArray->instruction($jump->index - 1);
        $expected = match ($write->opcode) {
            'ASSIGN_DIM' => 'FETCH_DIM_IS',
            'ASSIGN_OBJ' => 'FETCH_OBJ_IS',
            default => null,
        };
        if ($expected === null || $read?->opcode !== $expected || $read->result != $jump->op1
            || $write->result != $result || $result->kind !== 'tmp'
            || !in_array($read->op1->kind, ['cv', 'this'], true) || $read->op1 != $write->op1
            || $read->op2->kind !== $write->op2->kind) {
            return null;
        }

        // Zend can allocate distinct literal slots for the read and write.
        if ($read->op2->kind === 'cv') {
            return $read->op2 == $write->op2 ? $write->index : null;
        }
        if ($read->op2->kind !== 'const' || $read->op2->index === null || $write->op2->index === null) {
            return null;
        }
        $key = $opArray->literal($read->op2->index);
        $other = $opArray->literal($write->op2->index);
        if ($key === null || $other === null || !in_array($key->type, ['string', 'int'], true)
            || $key->type !== $other->type || $key->value !== $other->value) {
            return null;
        }

        return $write->index;
    }
}
