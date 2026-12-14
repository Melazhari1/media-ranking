<?php

namespace App\Metadata;

use App\Domain\MediaType;
use App\Domain\ProgressUnit;
use App\Http\HttpClient;
use App\Http\HttpException;
use App\Http\RateLimiter;

/**
 * Official MyAnimeList API v2. Free, needs a Client ID (https://myanimelist.net/apiconfig) in MAL_CLIENT_ID.
 * Reference: https://myanimelist.net/apiconfig/references/api/v2
 */
final class MalClient
{
    private const BASE = 'https://api.myanimelist.net/v2';
    private const COMMON = 'alternative_titles,start_date,synopsis,mean,genres,media_type,nsfw';
    private const FIELDS = [
        'anime' => self::COMMON . ',num_episodes,average_episode_duration,start_season,rating',
        'manga' => self::COMMON . ',num_volumes,num_chapters',
    ];
    private const RATINGS = ['g' => 'G', 'pg' => 'PG', 'pg_13' => 'PG-13', 'r' => 'R', 'r+' => 'R+', 'rx' => 'Rx'];

    public function __construct(private HttpClient $http, private RateLimiter $limiter, private ?string $clientId)
    {
    }

    public function isConfigured(): bool
    {
        return (string) $this->clientId !== '';
    }

    /** @return MetadataResult[] */
    public function search(string $kind, string $query, int $limit = 8): array
    {
        $query = mb_substr(trim($query), 0, 64); // MAL refuses queries under 3 or over 64 characters
        if (mb_strlen($query) < 3) {
            return [];
        }
        $kind = $kind === 'manga' ? 'manga' : 'anime';
        // Without nsfw=true, titles marked "may be unsafe" are missing too. Explicit ones are dropped below.
        $res = $this->get("/$kind", ['q' => $query, 'limit' => $limit, 'nsfw' => 'true', 'fields' => self::FIELDS[$kind]]);
        $nodes = array_filter(array_column($res['data'] ?? [], 'node'), fn ($n) => ($n['nsfw'] ?? '') !== 'black');
        return array_map(fn ($n) => $this->map($kind, $n), array_values($nodes));
    }

    public function details(string $kind, string $id): ?MetadataResult
    {
        $kind = $kind === 'manga' ? 'manga' : 'anime';
        $d = $this->get("/$kind/" . rawurlencode($id), ['fields' => self::FIELDS[$kind]]);
        return isset($d['id']) ? $this->map($kind, $d) : null;
    }

    public function map(string $kind, array $d): MetadataResult
    {
        $alt = $d['alternative_titles'] ?? [];
        $type = str_replace('_', ' ', (string) ($d['media_type'] ?? ''));
        $type = $type === 'unknown' ? '' : $type;

        if ($kind === 'manga') {
            $category = MediaType::fromMalManga($type);
            $isNovel  = MediaType::medium($category) === 'book';
            $chapters = ($d['num_chapters'] ?? 0) ?: null; // 0 = unknown
            $volumes  = ($d['num_volumes'] ?? 0) ?: null;
            $total    = $isNovel ? ($volumes ?? $chapters) : $chapters;
            $unit     = $isNovel && ($volumes || !$chapters) ? ProgressUnit::Volume : ProgressUnit::Chapter;
            $details  = ['chapter_count' => $chapters, 'volume_count' => $volumes];
        } else {
            $category = MediaType::fromMalAnime($type);
            $total    = ($d['num_episodes'] ?? 0) ?: null;
            $unit     = ProgressUnit::Episode;
            $seconds  = (int) ($d['average_episode_duration'] ?? 0);
            $details  = ['runtime_min' => $seconds ? max(1, (int) round($seconds / 60)) : null];
        }

        $year = $d['start_season']['year'] ?? (int) substr((string) ($d['start_date'] ?? ''), 0, 4);
        return new MetadataResult(
            externalSource: $kind === 'manga' ? 'mal_manga' : 'mal_anime',
            externalId: (string) $d['id'],
            title: (string) ($d['title'] ?? ''),
            altTitle: ($alt['en'] ?? '') ?: null,
            year: $year ?: null,
            type: $category,
            category: $category,
            synopsis: trim((string) preg_replace('/\s*\[Written by MAL Rewrite\]\s*$/', '', $d['synopsis'] ?? '')) ?: null,
            posterUrl: $d['main_picture']['large'] ?? $d['main_picture']['medium'] ?? null,
            backdropUrl: null,
            genres: array_values(array_unique(array_column($d['genres'] ?? [], 'name'))),
            total: $total,
            unit: $unit->value,
            publicScore: ($d['mean'] ?? 0) > 0 ? round((float) $d['mean'], 2) : null,
            scoreSource: 'mal',
            ageRating: self::RATINGS[$d['rating'] ?? ''] ?? null,
            titles: array_values(array_unique(array_filter([$d['title'] ?? null, $alt['en'] ?? null, $alt['ja'] ?? null, ...($alt['synonyms'] ?? [])]))),
            details: array_filter($details),
        );
    }

    private function get(string $path, array $query): array
    {
        $this->limiter->acquire();
        try {
            return $this->http->getJson(self::BASE . $path . '?' . http_build_query($query), ['X-MAL-CLIENT-ID' => (string) $this->clientId]);
        } catch (HttpException $e) {
            // MAL answers 400 to a wrong Client ID, the same status as for a search it does not accept.
            if ($e->status === 400 && stripos($e->getMessage(), 'client id') !== false) {
                throw new HttpException('MAL_CLIENT_ID in .env.local is not valid', 401);
            }
            throw $e;
        }
    }
}
