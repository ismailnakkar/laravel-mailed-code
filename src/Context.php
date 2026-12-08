<?php

declare(strict_types=1);

namespace MailedCode;

/**
 * What a code is bound to, such as the account and the address it was mailed to: a code given for another context is
 * wrong. The parts are hashed in order, so the same values in another order are another context.
 */
final readonly class Context
{
    /** @var list<string> */
    public array $parts;

    public function __construct(string|int ...$parts)
    {
        $this->parts = array_map(strval(...), array_values($parts));
    }
}
