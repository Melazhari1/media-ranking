<?php

namespace App\Security;

/**
 * Cross-site request forgery checks. Other websites can make the browser send form posts with our
 * cookie, but they can't add a custom header without a CORS preflight, which this API never grants.
 */
final class RequestGuard
{
    /**
     * Writes need the header "X-MMR-Request: 1" (sent by js/api.js) and the same origin.
     *
     * @param array<string,mixed> $server $_SERVER
     */
    public static function isSafeApiCall(array $server): bool
    {
        if (in_array(strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        return ($server['HTTP_X_MMR_REQUEST'] ?? '') === '1' && self::isSameOrigin($server);
    }

    /** False when the browser says the request comes from another site. */
    public static function isSameOrigin(array $server): bool
    {
        if (!in_array($server['HTTP_SEC_FETCH_SITE'] ?? 'none', ['same-origin', 'none'], true)) {
            return false;
        }
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            return true;
        }
        $parts = parse_url($origin);
        if (empty($parts['host'])) {
            return false; // includes "Origin: null"
        }
        $authority = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return self::normalize($authority) === self::normalize((string) ($server['HTTP_HOST'] ?? ''));
    }

    private static function normalize(string $host): string
    {
        return strtolower((string) preg_replace('/:(80|443)$/', '', $host));
    }
}
