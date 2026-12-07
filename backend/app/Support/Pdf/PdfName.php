<?php

namespace App\Support\Pdf;

/** /Name — kept exactly as written (including #xx escapes), without the slash. */
final class PdfName
{
    public function __construct(public readonly string $name) {}
}
