<?php

declare(strict_types=1);

namespace MailedCode;

use InvalidArgumentException;

/** What a try made of a code. */
enum Verdict
{
    /** Given right within Code::MAX_TRIES. */
    case right;

    /** Wrong, with tries left. */
    case wrong;

    /** Out of tries: the Code::MAX_TRIES-th wrong try, or any try after it. Drop the code. */
    case spent;

    /** Past its Code::MINUTES. Drop the code. */
    case expired;

    /**
     * The verdict on a try at a code that has not expired, such as an authenticator's code, which has no Code.
     *
     * @param  int  $tries  this try included: counted, atomically, before the compare
     */
    public static function of(bool $right, int $tries): self
    {
        if ($tries < 1) {
            throw new InvalidArgumentException('Count the try before asking for its verdict: $tries starts at 1.');
        }

        return match (true) {
            $tries > Code::MAX_TRIES   => self::spent,
            $right                     => self::right,
            $tries === Code::MAX_TRIES => self::spent,
            default                    => self::wrong,
        };
    }
}
