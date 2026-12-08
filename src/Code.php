<?php

declare(strict_types=1);

namespace MailedCode;

use Carbon\CarbonInterface;
use Illuminate\Encryption\MissingAppKeyException;
use SensitiveParameter;

/**
 * A code mailed to a person, as stored: its digest and when it was sent. The constants are fixed: a change to one is a
 * major release.
 */
final readonly class Code
{
    /** Digits in a code, zero-padded. */
    public const int DIGITS = 6;

    /** Minutes a code works, from when it was sent: a new code starts them again. */
    public const int MINUTES = 15;

    /** Tries one code takes: the MAX_TRIES-th wrong one spends it, a right one on it still passes. */
    public const int MAX_TRIES = 5;

    /** Seconds after a code before another is sent. */
    public const int RESEND_AFTER_SECONDS = 60;

    /** Codes sent per subject in CODES_WINDOW_SECONDS: with MAX_TRIES, every guess a subject gets in that window. */
    public const int CODES_PER_DAY = 10;

    /** The window CODES_PER_DAY counts over, from the first code in it. */
    public const int CODES_WINDOW_SECONDS = 86_400;

    private const string ALGORITHM = 'sha256';

    private const string SEPARATOR = "\0";

    private const string WHITESPACE = '/\s+/u';

    /** A code once its whitespace is dropped: exactly DIGITS ASCII digits, nothing after them. */
    private const string SHAPE = '/^[0-9]{' . self::DIGITS . '}$/D';

    /**
     * @param  string  $digest  digest() of the context and the code
     * @param  int  $sentAt  Unix timestamp the code was sent at
     */
    public function __construct(public string $digest, public int $sentAt) {}

    /** A new code for $context, sent now. */
    public static function issue(Context $context): Issued
    {
        $plain = str_pad((string)random_int(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', STR_PAD_LEFT);

        return new Issued($plain, new self(self::digest($context, $plain), self::currentTime()));
    }

    /**
     * HMAC-SHA256 of the context's parts and the code joined by NUL bytes, keyed by `app.key` as configured (the string,
     * `base64:` prefix included, never decoded): a stored digest gives no code away without the key.
     *
     * @throws MissingAppKeyException when `app.key` is empty
     */
    public static function digest(Context $context, #[SensitiveParameter] string $code): string
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new MissingAppKeyException;
        }

        return hash_hmac(self::ALGORITHM, implode(self::SEPARATOR, [...$context->parts, $code]), $key);
    }

    /**
     * The verdict on $input, as typed or pasted: every whitespace character is dropped first ("123 456"). Anything left
     * that is not DIGITS ASCII digits is wrong unhashed, so input carrying NUL-joined parts never completes a shorter
     * context into a longer one's.
     *
     * @param  int  $tries  this try included: counted by the caller, atomically, before the check
     */
    public function check(#[SensitiveParameter] string $input, Context $context, int $tries): Verdict
    {
        $given = self::withoutWhitespace($input);
        $verdict = Verdict::of(self::isShapedAsCode($given) && hash_equals($this->digest, self::digest($context, $given)), $tries);

        return $this->expired() ? Verdict::expired : $verdict;
    }

    /** From expiresAt() on. */
    public function expired(?int $now = null): bool
    {
        return $this->expiresAt() <= ($now ?? self::currentTime());
    }

    /** Unix timestamp the code stops working at. */
    public function expiresAt(): int
    {
        return $this->sentAt + self::MINUTES * CarbonInterface::SECONDS_PER_MINUTE;
    }

    /**
     * Whole seconds, rounded up, before another code may be sent: 0 once $after seconds have passed since this one.
     *
     * @param  int  $after  the wait, RESEND_AFTER_SECONDS unless the caller sets its own
     */
    public function resendIn(int $after = self::RESEND_AFTER_SECONDS, ?int $now = null): int
    {
        return max(0, $this->sentAt + $after - ($now ?? self::currentTime()));
    }

    /** The current second, floored: with a whole-second sentAt, a wait left reads rounded up. Follows Laravel's test time. */
    private static function currentTime(): int
    {
        return now()->getTimestamp();
    }

    private static function isShapedAsCode(#[SensitiveParameter] string $given): bool
    {
        return preg_match(self::SHAPE, $given) === 1;
    }

    /** Unchanged when not valid UTF-8, which /u can't read: such input is simply wrong. */
    private static function withoutWhitespace(#[SensitiveParameter] string $input): string
    {
        return preg_replace(self::WHITESPACE, '', $input) ?? $input;
    }
}
