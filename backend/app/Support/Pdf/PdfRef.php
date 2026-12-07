<?php

namespace App\Support\Pdf;

/** Indirect reference "num gen R". */
final class PdfRef
{
    public function __construct(public readonly int $num, public readonly int $gen = 0) {}
}
