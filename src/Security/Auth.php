<?php

namespace App\Security;

use App\Services;

/**
 * Single-user sign-in. The password hash lives in APP_PASSWORD_HASH (.env.local, written by
 * `php bin/console app:set-password`).
 *
 * Without a password the app only answers requests made from the same machine (localhost), so a
 * server that was never configured stays closed instead of being open to everyone.
 *
 * The cookie is "<expiry>.<hmac>", signed with the password hash: no session files to keep, and
 * changing the password signs out every device.
 */
final class Auth
{
    public const COOKIE = 'mmr_auth';
    public const LIFETIME = 30 * 86400;

    /**
     * @param array<string,mixed> $server  $_SERVER
     * @param array<string,mixed> $cookies $_COOKIE
     */
    public function __construct(private ?string $hash, private array $server, private array $cookies)
    {
    }

    public static function fromGlobals(): self
    {
        return new self(Services::env('APP_PASSWORD_HASH'), $_SERVER, $_COOKIE);
    }

    public function hasPassword(): bool
    {
        return $this->hash !== null && $this->hash !== '';
    }

    public function isAllowed(): bool
    {
        return $this->hasPassword()
            ? $this->isValidToken($this->cookies[self::COOKIE] ?? null)
            : $this->isLocalRequest();
    }

    public function verifyPassword(string $password): bool
    {
        return $this->hasPassword() && password_verify($password, (string) $this->hash);
    }

    public function token(?int $expires = null): string
    {
        $expires ??= time() + self::LIFETIME;
        return $expires . '.' . $this->sign((string) $expires);
    }

    public function isValidToken(mixed $token): bool
    {
        if (!$this->hasPassword() || !is_string($token) || !preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/D', $token, $m)) {
            return false;
        }
        return hash_equals($this->sign($m[1]), $m[2]) && (int) $m[1] > time();
    }

    /** Options for setcookie(). $path is the install directory, with a trailing slash. */
    public function cookieOptions(string $path, int $expires): array
    {
        return [
            'expires'  => $expires,
            'path'     => $path,
            'secure'   => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /**
     * Same machine: loopback address AND a localhost Host name (blocks DNS rebinding), and not
     * relayed by a reverse proxy running on the server itself.
     */
    private function isLocalRequest(): bool
    {
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_HOST'] as $proxyHeader) {
            if (!empty($this->server[$proxyHeader])) {
                return false;
            }
        }
        $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($this->server['HTTP_HOST'] ?? '')));
        return in_array($this->server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private function isHttps(): bool
    {
        return (!empty($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off')
            || ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    private function sign(string $expires): string
    {
        return hash_hmac('sha256', 'mmr-auth|' . $expires, (string) $this->hash);
    }
}
