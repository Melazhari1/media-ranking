<?php

namespace App\Security;

use RuntimeException;

/** Limits password attempts per IP address (file based, shared by all PHP processes). */
final class LoginThrottle
{
    public const MAX_ATTEMPTS = 5;
    public const WINDOW = 900;

    private string $file;

    public function __construct(string $varDir)
    {
        $dir = $varDir . '/ratelimit';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create $dir");
        }
        $this->file = $dir . '/login.json';
    }

    /** Counts this attempt first, so parallel guesses can't slip through. False = too many. */
    public function attempt(string $ip, ?int $now = null): bool
    {
        $now ??= time();
        return $this->update(function (array &$log) use ($ip, $now): bool {
            foreach ($log as $key => $times) {
                $log[$key] = array_values(array_filter((array) $times, fn ($t) => $t > $now - self::WINDOW));
            }
            $log = array_filter($log);
            if (count($log[$ip] ?? []) >= self::MAX_ATTEMPTS) {
                return false;
            }
            $log[$ip][] = $now;
            return true;
        });
    }

    public function clear(string $ip): void
    {
        $this->update(function (array &$log) use ($ip): bool {
            unset($log[$ip]);
            return true;
        });
    }

    private function update(callable $fn): bool
    {
        $h = @fopen($this->file, 'c+');
        if (!$h || !flock($h, LOCK_EX)) {
            throw new RuntimeException("Cannot lock {$this->file}");
        }
        try {
            $log = json_decode((string) stream_get_contents($h), true);
            $log = is_array($log) ? $log : [];
            $result = $fn($log);
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) json_encode($log));
            fflush($h);
            return $result;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
