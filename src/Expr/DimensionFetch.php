<?php

declare(strict_types=1);

namespace Rephper\Expr;

final class DimensionFetch extends Expression
{
    public function __construct(
        int $opline,
        int $line,
        public readonly Expression $container,
        public readonly Expression $key,
    ) {
        parent::__construct($opline, $line);
    }
}
