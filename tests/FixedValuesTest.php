<?php

declare(strict_types=1);

namespace MailedCode\Tests;

use MailedCode\Code;
use PHPUnit\Framework\TestCase;

/** Each is a promise to every app and package that stores or counts a code: changing one is a major release. */
final class FixedValuesTest extends TestCase
{
    public function test_the_fixed_values(): void
    {
        $this->assertSame(6, Code::DIGITS);
        $this->assertSame(15, Code::MINUTES);
        $this->assertSame(5, Code::MAX_TRIES);
        $this->assertSame(60, Code::RESEND_AFTER_SECONDS);
        $this->assertSame(10, Code::CODES_PER_DAY);
        $this->assertSame(86_400, Code::CODES_WINDOW_SECONDS);
    }
}
