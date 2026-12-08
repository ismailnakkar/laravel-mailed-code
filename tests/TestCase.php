<?php

declare(strict_types=1);

namespace MailedCode\Tests;

use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    /** A key as Laravel writes it, prefix included: the digest is keyed by this string, never by its decoded bytes. */
    protected const string APP_KEY = 'base64:q2b8V0m6w1kz3XyH4tJ9nR5cLpA7eF0gU2iO8sD6vBQ=';

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', self::APP_KEY);
    }
}
