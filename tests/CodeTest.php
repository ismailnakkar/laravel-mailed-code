<?php

declare(strict_types=1);

namespace MailedCode\Tests;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use MailedCode\Code;
use MailedCode\Context;
use MailedCode\Verdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class CodeTest extends TestCase
{
    private const int SENT_AT = 1_765_000_000;

    private const string PLAIN = '012345';

    public function test_an_issued_code_is_six_digits_zero_padded_sent_now_and_digested_for_its_context(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));
        $context = new Context(42, 'sam@example.test');

        // Enough draws that some start with 0: each must still be six digits.
        for ($draw = 0; $draw < 500; $draw++) {
            $issued = Code::issue($context);

            $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $issued->plain);
            $this->assertSame(Code::digest($context, $issued->plain), $issued->code->digest);
            $this->assertSame(self::SENT_AT, $issued->code->sentAt);
        }
    }

    /** @return iterable<string, array{bool, int, Verdict}> */
    public static function verdicts(): iterable
    {
        foreach ([1, 2, 3, 4] as $tries) {
            yield "right on try {$tries}" => [true, $tries, Verdict::right];
            yield "wrong on try {$tries}" => [false, $tries, Verdict::wrong];
        }

        yield 'right on try 5' => [true, 5, Verdict::right];
        yield 'wrong on try 5' => [false, 5, Verdict::spent];
        yield 'right on try 6' => [true, 6, Verdict::spent];
        yield 'wrong on try 6' => [false, 6, Verdict::spent];
    }

    #[DataProvider('verdicts')]
    public function test_the_verdict_by_try(bool $right, int $tries, Verdict $verdict): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));

        $this->assertSame($verdict, Verdict::of($right, $tries));
        $this->assertSame($verdict, $this->code()->check($right ? self::PLAIN : '543210', $this->context(), $tries));
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function test_a_try_not_counted_first_throws(int $tries): void
    {
        $this->expectException(InvalidArgumentException::class);

        Verdict::of(true, $tries);
    }

    public function test_a_check_with_a_try_not_counted_throws_even_once_expired(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 3_600));

        $this->expectException(InvalidArgumentException::class);

        $this->code()->check(self::PLAIN, $this->context(), 0);
    }

    public function test_a_code_given_for_another_context_is_wrong(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));

        $this->assertSame(Verdict::wrong, $this->code()->check(self::PLAIN, new Context(43, 'sam@example.test'), 1));
    }

    public function test_it_expires_fifteen_minutes_after_it_was_sent_to_the_second(): void
    {
        $code = $this->code();

        $this->assertSame(self::SENT_AT + 900, $code->expiresAt());
        $this->assertFalse($code->expired(self::SENT_AT + 899));
        $this->assertTrue($code->expired(self::SENT_AT + 900));

        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 899.999));
        $this->assertFalse($code->expired());
        $this->assertSame(Verdict::right, $code->check(self::PLAIN, $this->context(), 1));

        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 900));
        $this->assertTrue($code->expired());
        $this->assertSame(Verdict::expired, $code->check(self::PLAIN, $this->context(), 1));
        $this->assertSame(Verdict::expired, $code->check('543210', $this->context(), 5));
    }

    public function test_resend_in_counts_whole_seconds_rounded_up(): void
    {
        $code = $this->code();

        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));
        $this->assertSame(60, $code->resendIn());

        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 0.4));
        $this->assertSame(60, $code->resendIn());

        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 59.999));
        $this->assertSame(1, $code->resendIn());

        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 60));
        $this->assertSame(0, $code->resendIn());

        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 3_600));
        $this->assertSame(0, $code->resendIn());
    }

    public function test_resend_in_takes_the_callers_own_wait_and_time(): void
    {
        $code = $this->code();

        $this->assertSame(120, $code->resendIn(120, self::SENT_AT));
        $this->assertSame(30, $code->resendIn(120, self::SENT_AT + 90));
        $this->assertSame(0, $code->resendIn(120, self::SENT_AT + 120));
        $this->assertSame(15, $code->resendIn(now: self::SENT_AT + 45));
    }

    #[TestWith([' 012345'])]
    #[TestWith(["012345\n"])]
    #[TestWith(['012 345'])]
    #[TestWith(["0 1\t2 3\r\n4 5"])]
    #[TestWith(["012\u{00A0}345"])]
    public function test_whitespace_in_the_input_is_dropped(string $input): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));

        $this->assertSame(Verdict::right, $this->code()->check($input, $this->context(), 1));
    }

    public function test_input_that_is_not_utf8_is_wrong_and_does_not_throw(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));

        $this->assertSame(Verdict::wrong, $this->code()->check("012 345\xFF", $this->context(), 1));
    }

    private function context(): Context
    {
        return new Context(42, 'sam@example.test');
    }

    private function code(): Code
    {
        return new Code(Code::digest($this->context(), self::PLAIN), self::SENT_AT);
    }
}
