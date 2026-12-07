<?php

namespace App\Support\Pdf;

/** A stream object: its dictionary and its data exactly as stored (still encoded with its /Filter). */
final class PdfStream
{
    public function __construct(public readonly PdfDict $dict, public readonly string $data) {}
}
