<?php

declare(strict_types=1);

namespace Rephper\Expr;

final class Ternary extends Expression
{
    public function __construct(
        int $opline,
        int $line,
        public readonly Expression $condition,
        public readonly ?Expression $ifTrue,
        public readonly Expression $ifFalse,
    ) {
        parent::__construct($opline, $line);
    }
}
