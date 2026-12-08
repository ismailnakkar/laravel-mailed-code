<?php

declare(strict_types=1);

namespace MailedCode\Tests;

use Illuminate\Encryption\MissingAppKeyException;
use MailedCode\Code;
use MailedCode\Context;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The vectors were computed by laravel-accounts 8's EmailCode and laravel-withdrawals 10's Destinations, run as they
 * were before they moved here: a code mailed before an app upgrades still verifies after.
 */
final class DigestTest extends TestCase
{
    public function test_an_account_email_code_digests_as_laravel_accounts_did(): void
    {
        $this->assertSame(
            'e70e2e240cfd6ea2f79fc92857d4139112ebfea176f7ed36eae685dbc3bed6cd',
            Code::digest(new Context(42, 'sam@example.test'), '012345'),
        );
    }

    public function test_an_account_proof_digests_as_laravel_accounts_did(): void
    {
        $this->assertSame(
            'ca476a05bacbe731f5710b663107a90ec0f68d9ae5ee3a49ca398e0ff43ee88c',
            Code::digest(
                new Context(42, 'sam@example.test', 'confirmed', 'e70e2e240cfd6ea2f79fc92857d4139112ebfea176f7ed36eae685dbc3bed6cd'),
                '1765000000',
            ),
        );
    }

    public function test_a_destination_code_digests_as_laravel_withdrawals_did(): void
    {
        $this->assertSame(
            '945ca1a79fb264bc9f0b2e0f081ac230daf36f8a5cf4c2cf64f2a341c903e224',
            Code::digest(new Context(42, 'paypal', 'sam@example.test', 'Sam Example'), '987654'),
        );
    }

    public function test_a_destination_code_with_no_name_digests_as_laravel_withdrawals_did(): void
    {
        $this->assertSame(
            'd8fddb810cecbfcf123a99ed4c2459df7355e6e44b0d0bccf77210c87b7ad6a0',
            Code::digest(new Context(42, 'paypal', 'sam@example.test', ''), '987654'),
        );
    }

    public function test_an_int_part_digests_as_its_decimal_string(): void
    {
        $this->assertSame(['42', 'sam@example.test'], new Context(42, 'sam@example.test')->parts);
        $this->assertSame(Code::digest(new Context('42'), '012345'), Code::digest(new Context(42), '012345'));
    }

    public function test_the_parts_are_kept_in_order_without_their_names(): void
    {
        $this->assertSame(['b', 'a'], new Context(second: 'b', first: 'a')->parts);
        $this->assertNotSame(Code::digest(new Context('a', 'b'), '012345'), Code::digest(new Context('b', 'a'), '012345'));
    }

    #[TestWith([''])]
    #[TestWith([null])]
    public function test_an_empty_app_key_throws(?string $key): void
    {
        config(['app.key' => $key]);

        $this->expectException(MissingAppKeyException::class);

        Code::digest(new Context(42), '012345');
    }
}
