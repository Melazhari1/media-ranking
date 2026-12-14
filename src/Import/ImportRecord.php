<?php

namespace App\Import;

use App\Repository\DetailsRepository;

/**
 * One normalized item read from an import file. All fields optional except title.
 * status uses MediaStatus values; score is "my rating" 0–10.
 */
final class ImportRecord
{
    public const FIELDS = [
        'title', 'year', 'category', 'status', 'score', 'public_score', 'score_source',
        'progress_current', 'progress_total', 'progress_unit', 'started_at', 'finished_at', 'rewatch_count',
        'external_source', 'external_id', 'notes', 'tags', 'genres', 'rating', 'synopsis',
        'original_language', 'country', 'runtime_min', 'page_count', 'chapter_count', 'volume_count', 'isbn13', 'external_ids',
    ];

    public static function make(array $data, int $line): array
    {
        $r = array_fill_keys(self::FIELDS, null);
        foreach ($data as $k => $v) {
            if (array_key_exists($k, $r)) {
                $r[$k] = is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
            }
        }
        $r['tags'] = array_values(array_filter((array) ($r['tags'] ?? []), fn ($t) => is_string($t) && trim($t) !== ''));
        $r['genres'] = array_values(array_filter((array) ($r['genres'] ?? []), fn ($t) => is_string($t) && trim($t) !== ''));
        $r['year'] = $r['year'] !== null && preg_match('/^\d{4}/', (string) $r['year']) ? (int) substr((string) $r['year'], 0, 4) : null;
        foreach (['score', 'public_score'] as $f) {
            $r[$f] = is_numeric($r[$f]) && (float) $r[$f] > 0 ? round(min(10, (float) $r[$f]), 2) : null;
        }
        foreach (['progress_current', 'progress_total', 'rewatch_count'] as $f) {
            $r[$f] = is_numeric($r[$f]) && (int) $r[$f] >= 0 ? (int) $r[$f] : null;
        }
        if ($r['progress_total'] === 0) {
            $r['progress_total'] = null; // MAL uses 0 for "unknown"
        }
        foreach (['started_at', 'finished_at'] as $f) {
            $r[$f] = self::date($r[$f]);
        }
        foreach (DetailsRepository::fields() as $f) {
            try {
                $r[$f] = DetailsRepository::clean($f, $r[$f]);
            } catch (\InvalidArgumentException) {
                $r[$f] = null; // one bad value must not block the whole file
            }
        }
        $r['external_ids'] = is_array($r['external_ids']) ? $r['external_ids'] : [];
        $r['line'] = $line;
        return $r;
    }

    public static function date($v): ?string
    {
        if (!is_string($v) || $v === '' || str_starts_with($v, '0000')) {
            return null;
        }
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : null;
    }
}
