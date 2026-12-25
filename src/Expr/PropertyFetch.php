<?php

declare(strict_types=1);

namespace Rephper\Expr;

/** A named property read on $this or a compiled variable. */
final class PropertyFetch extends Expression
{
    public function __construct(
        int $opline,
        int $line,
        public readonly string $property,
        public readonly ?VariableRead $receiver = null,
    ) {
        parent::__construct($opline, $line);
    }
}
