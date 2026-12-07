<?php

namespace App\Support\Pdf;

/** << /Key value … >> — keys without the slash, in source order. */
final class PdfDict
{
    /** @param array<string, mixed> $items */
    public function __construct(public array $items = []) {}

    public function get(string $key): mixed
    {
        return $this->items[$key] ?? null;
    }

    /** The value's name when it is a direct /Name (e.g. /Type), else null. */
    public function name(string $key): ?string
    {
        $v = $this->items[$key] ?? null;

        return $v instanceof PdfName ? $v->name : null;
    }
}
