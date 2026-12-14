<?php

namespace App\Tests\Integration;

/** Sign-in and cross-site checks on the real entry points (index.php, api.php, login.php). */
final class SecurityApiTest extends WebTestCase
{
    private const FORM = 'Content-Type: application/x-www-form-urlencoded';

    /** Raw request: no sign-in or header unless given. @return array{0:int,1:string,2:string} status, headers, body */
    private function raw(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body,
            'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $res = file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $ctx);
        preg_match('#HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), implode("\n", $http_response_header), (string) $res];
    }

    public function testEverythingNeedsSignIn(): void
    {
        $id = $this->insertRaw(['title' => 'Secret title']);
        foreach ([['GET', ''], ['GET', '?action=export'], ['GET', '?action=settings'], ['DELETE', "?id=$id"]] as [$method, $query]) {
            [$code, , $body] = $this->raw($method, '/api.php' . $query, ['X-MMR-Request: 1']);
            self::assertSame(401, $code, "$method $query");
            self::assertStringNotContainsString('Secret title', $body);
        }
        [$code, $headers, $body] = $this->raw('GET', '/index.php');
        self::assertSame(302, $code);
        self::assertStringContainsString('Location: /login.php?next=', $headers);
        self::assertSame('', $body);
        self::assertNull($this->fetchRow($id)['deleted_at']);
    }

    public function testCrossSiteWritesAreRefused(): void
    {
        $id = $this->insertRaw(['title' => 'Keep me']);
        [$cookie, $marker] = self::headers();
        $form = "ids[]=$id&op=delete";
        $send = fn (string ...$h) => $this->raw('POST', '/api.php?action=batch', [$cookie, self::FORM, ...$h], $form)[0];

        self::assertSame(403, $send(), 'a form on another site: valid cookie, no custom header');
        self::assertSame(403, $send($marker, 'Origin: https://evil.example'));
        self::assertNull($this->fetchRow($id)['deleted_at']);
        self::assertSame(200, $send($marker, 'Origin: http://127.0.0.1:' . self::$port));
        self::assertNotNull($this->fetchRow($id)['deleted_at']);
    }

    public function testLoginPage(): void
    {
        $login = fn (string $password, string $next = '/stats') => $this->raw('POST', '/login.php', [self::FORM], http_build_query(['password' => $password, 'next' => $next]));

        [$code, $headers] = $login('wrong');
        self::assertSame(401, $code);
        self::assertStringNotContainsString('Set-Cookie', $headers);

        [$code, $headers] = $login(self::PASSWORD);
        self::assertSame(303, $code);
        self::assertStringContainsString('Location: /stats', $headers);
        self::assertMatchesRegularExpression('/Set-Cookie: mmr_auth=\d+\.[0-9a-f]{64};.*HttpOnly; SameSite=Lax/', $headers);
        preg_match('/Set-Cookie: ([^;]+)/', $headers, $m);
        self::assertSame(200, $this->raw('GET', '/api.php', ['Cookie: ' . $m[1]])[0]);
        self::assertSame(200, $this->raw('GET', '/index.php', ['Cookie: ' . $m[1]])[0]);

        foreach (['//evil.example/', 'https://evil.example/', '/\\evil.example'] as $bad) {
            self::assertMatchesRegularExpression('#^Location: /$#m', $login(self::PASSWORD, $bad)[1], $bad);
        }

        for ($i = 0; $i < 5; $i++) {
            self::assertSame(401, $login('wrong')[0]);
        }
        self::assertSame(429, $login(self::PASSWORD)[0]);
    }
}
