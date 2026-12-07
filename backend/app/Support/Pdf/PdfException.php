<?php

namespace App\Support\Pdf;

use RuntimeException;

/** A PDF this toolkit cannot read (damaged, password-protected or using a feature it does not handle). */
class PdfException extends RuntimeException {}
