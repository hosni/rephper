<?php

declare(strict_types=1);

namespace Rephper\Expr;

/** A named property read. A null receiver denotes $this. */
final class PropertyFetch extends Expression
{
    public function __construct(
        int $opline,
        int $line,
        public readonly string $property,
        public readonly ?Expression $receiver = null,
        public readonly bool $nullsafe = false,
    ) {
        parent::__construct($opline, $line);
    }
}
