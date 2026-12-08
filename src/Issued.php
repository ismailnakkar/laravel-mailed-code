<?php

declare(strict_types=1);

namespace MailedCode;

use SensitiveParameter;

/** A new code: $plain to mail, once, and $code to store. */
final readonly class Issued
{
    public function __construct(#[SensitiveParameter] public string $plain, public Code $code) {}
}
