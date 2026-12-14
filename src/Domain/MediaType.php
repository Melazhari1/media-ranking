<?php

namespace App\Domain;

/**
 * The catalogue of media types. A type is a medium (anime, animation, live_action, comic, book) plus a
 * format (series, movie, ova…), stored as one row of `categories`. Everything that depends on the kind
 * of media (Watch/Read wording, progress unit, metadata provider) is derived here from the name.
 *
 * Names are unique, so they are safe to use in exports: "Movie" is live action, "Anime Movie" is anime.
 */
final class MediaType
{
    public const PRINT_MEDIUMS = ['comic', 'book'];

    /** name => [medium, format, default progress unit, is_extra]. Same rows as Version20261214000001. */
    public const TYPES = [
        'Anime Series'    => ['anime', 'series', 'episode', false],
        'Anime Movie'     => ['anime', 'movie', 'episode', false],
        'OVA'             => ['anime', 'ova', 'episode', false],
        'ONA'             => ['anime', 'ona', 'episode', false],
        'Special'         => ['anime', 'special', 'episode', false],
        'TV Special'      => ['anime', 'tv_special', 'episode', false],
        'Music'           => ['anime', 'music', 'episode', true],
        'PV'              => ['anime', 'pv', 'episode', true],
        'CM'              => ['anime', 'cm', 'episode', true],
        'Animated Series' => ['animation', 'series', 'episode', false],
        'Animated Movie'  => ['animation', 'movie', 'episode', false],
        'Animated Short'  => ['animation', 'short', 'episode', false],
        'TV Series'       => ['live_action', 'series', 'episode', false],
        'Movie'           => ['live_action', 'movie', 'episode', false],
        'Miniseries'      => ['live_action', 'miniseries', 'episode', false],
        'Web Series'      => ['live_action', 'web_series', 'episode', false],
        'Manga'           => ['comic', 'manga', 'chapter', false],
        'Manhwa'          => ['comic', 'manhwa', 'chapter', false],
        'Manhua'          => ['comic', 'manhua', 'chapter', false],
        'Comic'           => ['comic', 'comic', 'chapter', false],
        'Book'            => ['book', 'book', 'page', false],
        'Novel'           => ['book', 'novel', 'page', false],
        'Light Novel'     => ['book', 'light_novel', 'volume', false],
        'Web Novel'       => ['book', 'web_novel', 'chapter', false],
        'Nonfiction'      => ['book', 'nonfiction', 'page', false],
        'Unknown'         => [null, null, 'episode', false],
    ];

    /** Names used before the types existed (old exports, bookmarks). */
    private const ALIASES = ['tv' => 'Anime Series'];

    /** Official spelling of a known type; any other name is returned trimmed. */
    public static function canonical(?string $name): string
    {
        static $byKey = null;
        $byKey ??= self::ALIASES + array_combine(array_map('strtolower', array_keys(self::TYPES)), array_keys(self::TYPES));
        $name = trim((string) $name);
        return $byKey[strtolower($name)] ?? $name;
    }

    public static function isKnown(?string $name): bool
    {
        return isset(self::TYPES[self::canonical($name)]);
    }

    public static function medium(?string $name): ?string
    {
        return self::TYPES[self::canonical($name)][0] ?? null;
    }

    public static function format(?string $name): ?string
    {
        return self::TYPES[self::canonical($name)][1] ?? null;
    }

    public static function isExtra(?string $name): bool
    {
        return self::TYPES[self::canonical($name)][3] ?? false;
    }

    /** Read (books, comics) rather than watched. */
    public static function isPrint(?string $name): bool
    {
        return in_array(self::medium($name), self::PRINT_MEDIUMS, true);
    }

    public static function progressUnit(?string $name): ProgressUnit
    {
        return ProgressUnit::from(self::TYPES[self::canonical($name)][2] ?? 'episode');
    }

    /** Type name for a MyAnimeList anime type ("TV", "Movie", "OVA"…). */
    public static function fromMalAnime(?string $type): ?string
    {
        $type = trim((string) $type);
        return match (strtolower($type)) {
            ''      => null,
            'movie' => 'Anime Movie',
            default => self::canonical($type),
        };
    }

    /** Type name for a MyAnimeList manga type ("Manga", "Manhwa", "Light Novel"…). */
    public static function fromMalManga(?string $type): string
    {
        $type = trim((string) $type);
        return match (strtolower($type)) {
            'oel'                             => 'Comic',
            '', 'one-shot', 'doujinshi'       => 'Manga',
            default                           => self::isPrint($type) ? self::canonical($type) : 'Manga',
        };
    }

    /**
     * Type name for a TMDB title. Animation made in Japan, China or Korea counts as anime, the same
     * scope as MyAnimeList.
     */
    public static function fromTmdb(bool $isSeries, bool $isAnimation, ?string $language, bool $isMiniseries = false): string
    {
        if ($isAnimation) {
            $family = in_array($language, ['ja', 'zh', 'cn', 'ko'], true) ? 'Anime' : 'Animated';
            return $family . ($isSeries ? ' Series' : ' Movie');
        }
        return $isSeries ? ($isMiniseries ? 'Miniseries' : 'TV Series') : 'Movie';
    }
}
