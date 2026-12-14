<?php

namespace App\Tests\Integration;

use App\Security\Auth;

/** Serves the app through PHP's built-in web server, against the _test database, with a test password. */
abstract class WebTestCase extends DatabaseTestCase
{
    protected const PASSWORD = 'correct horse battery';

    private static $server;
    protected static int $port;
    private static string $cookie;

    public static function setUpBeforeClass(): void
    {
        self::$port = random_int(18000, 18999);
        $root = dirname(__DIR__, 2);
        $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        self::$cookie = Auth::COOKIE . '=' . (new Auth($hash, [], []))->token();
        $env  = [
            'APP_PASSWORD_HASH' => $hash,
            'MMR_VAR_DIR'       => self::serverVarDir(),
            'MMR_MEDIA_DIR'     => sys_get_temp_dir() . '/mmr-api-media-' . getmypid(),
        ] + getenv();
        self::$server = proc_open(
            // E in variables_order: the test password must win over the one in a developer's .env.local.
            [PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:' . self::$port, '-t', $root],
            [1 => ['file', sys_get_temp_dir() . '/mmr-test-server.log', 'a'], 2 => ['file', sys_get_temp_dir() . '/mmr-test-server.log', 'a']],
            $pipes,
            $root,
            $env
        );
        // Wait for the server to accept connections.
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', self::$port)) {
                return;
            }
            usleep(100_000);
        }
        self::fail('Built-in server did not start');
    }

    protected function setUp(): void
    {
        parent::setUp();
        // The DB is reset directly between tests, so drop the server's cached aggregates and login attempts too.
        foreach (array_merge(glob(self::serverVarDir() . '/cache/*/*.json') ?: [], glob(self::serverVarDir() . '/ratelimit/login.json') ?: []) as $f) {
            unlink($f);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    private static function serverVarDir(): string
    {
        return sys_get_temp_dir() . '/mmr-api-var-' . getmypid();
    }

    /** What js/api.js sends from a signed-in browser. @return array{0:string,1:string} */
    protected static function headers(): array
    {
        return ['Cookie: ' . self::$cookie, 'X-MMR-Request: 1'];
    }
}
