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

    private const string WRONG = '543210';

    /** Draws enough that a constant code, a narrowed range or a missing leading 0 each fail by chance below 1e-22. */
    private const int DRAWS = 500;

    /** Distinct codes the draws must give at least: 500 from a million repeat 0.12 times on average. */
    private const int DISTINCT_DRAWS_AT_LEAST = 450;

    public function test_an_issued_code_is_six_digits_zero_padded_sent_now_and_digested_for_its_context(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));
        $context = new Context(42, 'sam@example.test');

        $issued = Code::issue($context);
        $this->assertSame(Code::digest($context, $issued->plain), $issued->code->digest);
        $this->assertSame(self::SENT_AT, $issued->code->sentAt);

        $draws = [];

        for ($draw = 0; $draw < self::DRAWS; $draw++) {
            $draws[] = $plain = Code::issue($context)->plain;

            $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $plain);
        }

        $this->assertGreaterThanOrEqual(self::DISTINCT_DRAWS_AT_LEAST, count(array_unique($draws)));
        $this->assertNotEmpty(preg_grep('/^0/', $draws), 'Some codes start with 0, padded.');
        $this->assertNotEmpty(preg_grep('/^[1-9]/', $draws), 'Some codes start with 1 to 9: the whole million is drawn.');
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
        $this->assertSame($verdict, $this->code()->check($right ? self::PLAIN : self::WRONG, $this->context(), $tries));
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
        $this->assertSame(Verdict::expired, $code->check(self::WRONG, $this->context(), 5));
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

    /** @return iterable<string, array{int, Verdict}> */
    public static function forgedTries(): iterable
    {
        yield 'on try 1' => [1, Verdict::wrong];
        yield 'on try 5' => [5, Verdict::spent];
    }

    /**
     * digest() joins the parts and the code with NUL bytes, so input carrying a longer context's last parts, NUL-joined,
     * would hash as that context's code: only six digits are ever a code.
     */
    #[DataProvider('forgedTries')]
    public function test_input_carrying_another_contexts_parts_is_wrong_and_spends_its_try(int $tries, Verdict $verdict): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));
        $longer = new Context(42, 'sam@example.test', 'confirmed');
        $code = new Code(Code::digest($longer, self::PLAIN), self::SENT_AT);

        $this->assertSame($verdict, $code->check("confirmed\0" . self::PLAIN, $this->context(), $tries));
        $this->assertSame(Verdict::right, $code->check(self::PLAIN, $longer, $tries));
    }

    public function test_input_carrying_another_contexts_parts_is_expired_once_the_code_is(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT + 900));
        $code = new Code(Code::digest(new Context(42, 'sam@example.test', 'confirmed'), self::PLAIN), self::SENT_AT);

        $this->assertSame(Verdict::expired, $code->check("confirmed\0" . self::PLAIN, $this->context(), 1));
    }

    #[TestWith(['01234'])]
    #[TestWith(['0123456'])]
    #[TestWith(["\u{FF10}12345"])]
    public function test_input_that_is_not_six_ascii_digits_is_wrong(string $input): void
    {
        $this->travelTo(Carbon::createFromTimestamp(self::SENT_AT));
        $code = new Code(Code::digest($this->context(), $input), self::SENT_AT);

        $this->assertSame(Verdict::wrong, $code->check($input, $this->context(), 1));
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
