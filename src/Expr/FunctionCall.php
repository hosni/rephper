<?php

declare(strict_types=1);

namespace Rephper\Expr;

/**
 * A function, method, static method, or constructor call.
 * The init opcode distinguishes the forms. A method's null receiver is $this.
 * Static calls and NEW carry a resolved class name or a class expression.
 *
 * `opline` records the executor. NEW supplies the object slot for constructors.
 * The init instruction is kept beside it so the original sequence remains visible.
 */
final class FunctionCall extends Expression
{
    /**
     * @param list<Argument> $arguments
     */
    public function __construct(
        int $opline,
        int $line,
        public readonly string|Expression $name,
        public readonly array $arguments,
        public readonly string $initOpcode,
        public readonly int $initOpline,
        public readonly int $initExtendedValue,
        public readonly string $executeOpcode,
        public readonly int $executeExtendedValue,
        public readonly bool $checksUndefinedArguments,
        public readonly string|Expression|null $receiver = null,
        public readonly bool $nullsafe = false,
    ) {
        parent::__construct($opline, $line);
    }
}
