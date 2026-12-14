<?php

namespace App\Tests\Unit;

use App\Console\Command\SetPasswordCommand;
use App\Security\Auth;
use App\Security\LoginThrottle;
use App\Security\RequestGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

final class SecurityTest extends TestCase
{
    public function testWithoutPasswordOnlyTheSameMachineIsAllowed(): void
    {
        $ok = fn (array $server) => (new Auth(null, $server, []))->isAllowed();
        self::assertTrue($ok(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost']));
        self::assertTrue($ok(['REMOTE_ADDR' => '::1', 'HTTP_HOST' => 'localhost:8080']));
        self::assertTrue($ok(['REMOTE_ADDR' => '::1', 'HTTP_HOST' => '[::1]:8080']));
        self::assertFalse($ok(['REMOTE_ADDR' => '203.0.113.5', 'HTTP_HOST' => 'localhost']));
        self::assertFalse($ok(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'mmr.example.com']));
        self::assertFalse($ok(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5']));
        self::assertFalse($ok([]));
    }

    public function testWithPasswordLocalhostMustSignInToo(): void
    {
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'];
        $hash = password_hash('a long password', PASSWORD_BCRYPT, ['cost' => 4]);
        $auth = new Auth($hash, $server, []);
        self::assertFalse($auth->isAllowed());
        self::assertTrue($auth->verifyPassword('a long password'));
        self::assertFalse($auth->verifyPassword(''));
        self::assertTrue((new Auth($hash, $server, [Auth::COOKIE => $auth->token()]))->isAllowed());
    }

    public function testTokensExpireAndCannotBeForged(): void
    {
        $auth = new Auth('hash-1', [], []);
        $token = $auth->token();
        self::assertTrue($auth->isValidToken($token));
        self::assertFalse($auth->isValidToken($auth->token(time() - 1)));
        self::assertFalse($auth->isValidToken('9' . $token));
        self::assertFalse($auth->isValidToken([$token]));
        self::assertFalse($auth->isValidToken(null));
        self::assertFalse((new Auth('hash-2', [], []))->isValidToken($token), 'a new password signs out old cookies');
        self::assertFalse((new Auth(null, [], []))->isValidToken($token));
    }

    public function testApiWritesNeedTheHeaderAndTheSameOrigin(): void
    {
        $post = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'mmr.example.com'];
        $marked = $post + ['HTTP_X_MMR_REQUEST' => '1'];
        self::assertTrue(RequestGuard::isSafeApiCall(['REQUEST_METHOD' => 'GET']));
        self::assertFalse(RequestGuard::isSafeApiCall($post));
        self::assertFalse(RequestGuard::isSafeApiCall(['REQUEST_METHOD' => 'DELETE']));
        self::assertTrue(RequestGuard::isSafeApiCall($marked));
        self::assertTrue(RequestGuard::isSafeApiCall($marked + ['HTTP_ORIGIN' => 'https://MMR.example.com', 'HTTP_SEC_FETCH_SITE' => 'same-origin']));
        self::assertFalse(RequestGuard::isSafeApiCall($marked + ['HTTP_ORIGIN' => 'https://evil.example']));
        self::assertFalse(RequestGuard::isSafeApiCall($marked + ['HTTP_ORIGIN' => 'null']));
        self::assertFalse(RequestGuard::isSafeApiCall($marked + ['HTTP_SEC_FETCH_SITE' => 'same-site']));
    }

    public function testThrottleBlocksOneAddressThenRecovers(): void
    {
        $dir = sys_get_temp_dir() . '/mmr-throttle-' . bin2hex(random_bytes(4));
        $t = new LoginThrottle($dir);
        for ($i = 0; $i < LoginThrottle::MAX_ATTEMPTS; $i++) {
            self::assertTrue($t->attempt('a', 1000));
        }
        self::assertFalse($t->attempt('a', 1001));
        self::assertTrue($t->attempt('b', 1001));
        self::assertTrue($t->attempt('a', 1000 + LoginThrottle::WINDOW));
        unlink("$dir/ratelimit/login.json");
        rmdir("$dir/ratelimit");
        rmdir($dir);
    }

    public function testSetPasswordReplacesOnlyTheHash(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "TMDB_API_KEY=abc\nAPP_PASSWORD_HASH='old'\nDB_PORT=3307");
        SetPasswordCommand::store($file, 'pa$word with $HOME');
        $env = (new Dotenv())->parse((string) file_get_contents($file));
        unlink($file);
        self::assertSame(['TMDB_API_KEY', 'DB_PORT', 'APP_PASSWORD_HASH'], array_keys($env));
        self::assertTrue((new Auth($env['APP_PASSWORD_HASH'], [], []))->verifyPassword('pa$word with $HOME'));
    }
}
