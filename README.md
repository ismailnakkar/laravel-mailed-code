# laravel-mailed-code

One-time codes mailed to a person: the code, its keyed digest, how long it works, how many tries it takes and how many
a person gets a day. Value objects and pure logic only: no service provider, routes, config, storage or translations.
Your code stores the code and counts its tries and sends; this package decides what they mean.

Stable: from 1.0 a minor only adds; any removal or change is a major release. Its fixed values (below) and its digest
are promises: a change to either is a major release.

## Install

Needs PHP 8.4+ and Laravel 13.10+, with `app.key` set: every digest is keyed by it.

```bash
composer require ismailnakkar/laravel-mailed-code
```

## The fixed values

On `MailedCode\Code`, each pinned by a test:

| Constant               | Value    | Meaning                                                                                       |
|------------------------|----------|-----------------------------------------------------------------------------------------------|
| `DIGITS`               | `6`      | Digits in a code, from `random_int()`, zero-padded (`012345`).                                |
| `MINUTES`              | `15`     | How long a code works, from when it was sent. A new code starts them again.                   |
| `MAX_TRIES`            | `5`      | Tries one code takes. The 5th wrong try spends it; a right code on the 5th try still passes.  |
| `RESEND_AFTER_SECONDS` | `60`     | The wait after a code before another is sent.                                                 |
| `CODES_PER_DAY`        | `10`     | Codes sent to one subject (an account, an address) per window: then none until it rolls.      |
| `CODES_WINDOW_SECONDS` | `86_400` | The window `CODES_PER_DAY` counts over, from the first code in it.                            |

Together they bound the guesses: `MAX_TRIES` × `CODES_PER_DAY`, 50 per window for one subject, against a million
codes, as long as each code's tries are counted for its whole life (below). The window is fixed, not rolling: across
its edge, one 24 hours can take the guesses on two windows' codes, up to twice that (100).

## Use

A `MailedCode\Context` is what the code is bound to, such as the account's id and the address it went to. A code
given for another context is wrong. Its parts are strings or ints, hashed in the order given. They are joined by NUL
bytes, so build them from your own stored values, the same way when you issue and when you check: a part that holds a
NUL could read as two.

```php
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\RateLimiter;
use MailedCode\Code;
use MailedCode\Context;
use MailedCode\Verdict;

$context = new Context($user->id, $user->email);

// Send: count the subject's code first, then issue, mail $issued->plain and store the Code.
if (RateLimiter::increment('codes:' . $user->id, Code::CODES_WINDOW_SECONDS) > Code::CODES_PER_DAY) {
    return $this->tooManyCodes();
}

$issued = Code::issue($context);
$user->notify(new YourCodeMail($issued->plain));
$store->put(['digest' => $issued->code->digest, 'sent_at' => $issued->code->sentAt]);

// Check: count the try first, atomically, for as long as the code works, then ask.
$code = new Code($stored['digest'], $stored['sent_at']);
$tries = RateLimiter::hit('code-tries:' . $code->digest, Code::MINUTES * CarbonInterface::SECONDS_PER_MINUTE);
$verdict = $code->check($request->string('code')->toString(), $context, $tries);

return match ($verdict) {
    Verdict::right                   => $this->confirmed(), // done: drop the code
    Verdict::wrong                   => $this->wrongCode(), // tries are left
    Verdict::spent, Verdict::expired => $this->gone(),      // drop the code: a new one is needed
};
```

- `Code::issue(Context): Issued` makes a new code, sent now: `$issued->plain` to mail, `$issued->code` to store.
- `new Code(string $digest, int $sentAt)` reads one back. `$sentAt` is a Unix timestamp.
- `$code->check(string $input, Context, int $tries): Verdict` drops every whitespace character from the input first
  (`123 456`, a pasted line break, a no-break space). Anything left that is not exactly 6 ASCII digits is wrong,
  never hashed, and still spends its try. Input that is not valid UTF-8 is wrong, never an error.
  `$tries` counts this try: `1` on the first. Less than `1` throws `InvalidArgumentException`.
- `Verdict::of(bool $right, int $tries): Verdict` is the same table for a check with no `Code`, such as an
  authenticator's code: `right`, `wrong` or `spent`, never `expired`.
- `$code->expired()` from `$code->expiresAt()` on (`sentAt` + 15 minutes, to the second).
- `$code->resendIn()` is the whole seconds, rounded up, before another code may be sent; 0 once
  `Code::RESEND_AFTER_SECONDS` have passed.

Both read Laravel's `now()`, so `$this->travelTo()` in a test moves them.

| Try           | Right code | Wrong code |
|---------------|------------|------------|
| 1 to 4        | `right`    | `wrong`    |
| 5             | `right`    | `spent`    |
| 6 and after   | `spent`    | `spent`    |
| expired, any  | `expired`  | `expired`  |

### What you count

Count in a store every request sees at once (the cache's `RateLimiter`, or a row you lock), never in the session: a
session is read and written whole, so posts sent together, or a replayed cookie, would all read one count.

- Tries, per code: `RateLimiter::hit()` keyed by the code's digest, so each new code starts at none, as above; or a
  count on its locked row, reset with each new code. The count must last at least as long as the code: a decay of
  `Code::MINUTES` × 60 seconds or more. `hit()`'s default decay is 60 seconds, which would let a code take 4 wrong
  tries a minute, never spent, for its whole life.
- Codes, per subject: count before `Code::issue()` with
  `RateLimiter::increment($key, Code::CODES_WINDOW_SECONDS) > Code::CODES_PER_DAY` (refuse when true; the increment
  is atomic on the redis, memcached and database stores), or a count on a locked row.

### The digest

`Code::digest(Context, string $code)` is HMAC-SHA256 of the context's parts then the code, joined by a NUL byte, keyed
by the `app.key` string as configured (`base64:` prefix included, never decoded), as lowercase hex:

```php
hash_hmac('sha256', implode("\0", [...$context->parts, $code]), config('app.key'));
```

So the stored digest gives no code away without the key. An empty `app.key` throws
`Illuminate\Encryption\MissingAppKeyException`. Rotating `app.key` voids every code waiting: each reads as wrong.

## Testing your app

Nothing to set up beyond `app.key`, which Laravel's test environment usually has. To check a code without reading the
mail, compute what you stored: `Code::digest($context, '012345')`, or catch the plain code in your notification fake.

## Upgrading

### From 2.0

Nothing to change in code. 2.1 requires Laravel 13.10 or newer.

### From 1.0

2.0 takes the arguments out of `resendIn()` and `expired()`. The resend wait is always `Code::RESEND_AFTER_SECONDS`.
Move a test clock with `$this->travelTo()` instead of passing `$now`. An app that calls both with no arguments only
requires:

```json
"ismailnakkar/laravel-mailed-code": "^2.0"
```

## Licence

MIT.
