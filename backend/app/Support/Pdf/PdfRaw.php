<?php

namespace App\Support\Pdf;

/** A number, string, boolean or null, kept as its source text: copied as is, never re-encoded. */
final class PdfRaw
{
    public function __construct(public readonly string $raw) {}

    public function number(): float
    {
        return is_numeric($this->raw) ? (float) $this->raw : 0.0;
    }
}
