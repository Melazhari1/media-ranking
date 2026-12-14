<?php

namespace App\Repository;

use InvalidArgumentException;
use PDO;

/** Type-specific facts (media_details) and ids on other sites (media_external_ids). */
final class DetailsRepository
{
    /** field => highest accepted number, or null for text fields. */
    private const FIELDS = [
        'original_language' => null,
        'country'           => null,
        'runtime_min'       => 2000,
        'page_count'        => 100000,
        'chapter_count'     => 100000,
        'volume_count'      => 10000,
        'isbn13'            => null,
    ];

    /** source => format of its ids. */
    private const SOURCES = [
        'mal_anime'  => '/^\d{1,12}$/D',
        'mal_manga'  => '/^\d{1,12}$/D',
        'tmdb_movie' => '/^\d{1,12}$/D',
        'tmdb_tv'    => '/^\d{1,12}$/D',
        'imdb'       => '/^tt\d{5,12}$/D',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return string[] */
    public static function fields(): array
    {
        return array_keys(self::FIELDS);
    }

    /** @return array<string, int|string|null> every field, null when unknown */
    public function get(int $mediaId): array
    {
        return $this->forMedia([$mediaId])[$mediaId] ?? array_fill_keys(self::fields(), null);
    }

    /** @return array<int, array<string, int|string|null>> only ids that have a row */
    public function forMedia(array $ids): array
    {
        $out = [];
        foreach ($this->select('media_details', $ids) as $row) {
            $id = (int) $row['media_id'];
            foreach (self::FIELDS as $field => $max) {
                $out[$id][$field] = $row[$field] === null || $max === null ? $row[$field] : (int) $row[$field];
            }
        }
        return $out;
    }

    /**
     * Saves the given fields only; '' or null clears one.
     *
     * @param bool $onlyMissing keep values that are already set
     * @return string[] changed fields
     * @throws InvalidArgumentException on invalid input
     */
    public function save(int $mediaId, array $fields, bool $onlyMissing = false): array
    {
        $old = $this->get($mediaId);
        $set = [];
        foreach (array_intersect_key($fields, self::FIELDS) as $field => $value) {
            $value = self::clean($field, $value);
            if ($value !== $old[$field] && !($onlyMissing && ($old[$field] !== null || $value === null))) {
                $set[$field] = $value;
            }
        }
        if (!$set) {
            return [];
        }
        if (array_filter($set + $old, fn ($v) => $v !== null) === []) {
            $this->pdo->prepare('DELETE FROM media_details WHERE media_id = ?')->execute([$mediaId]);
            return array_keys($set);
        }
        $cols = array_keys($set);
        $this->pdo->prepare(
            'INSERT INTO media_details (media_id, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')
             ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn ($c) => "$c = VALUES($c)", $cols))
        )->execute([$mediaId, ...array_values($set)]);
        return $cols;
    }

    /** @return array<int, array<string, string>> media id => [source => external id] */
    public function externalIds(array $ids): array
    {
        $out = [];
        foreach ($this->select('media_external_ids', $ids) as $row) {
            $out[(int) $row['media_id']][$row['source']] = $row['external_id'];
        }
        return $out;
    }

    /** @return array<array{media_id:int, source:string, external_id:string}> every extra id (duplicate detection) */
    public function allExternalIds(): array
    {
        return $this->pdo->query('SELECT media_id, source, external_id FROM media_external_ids')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Adds or replaces ids; an empty id removes that source. @param array<string, ?string> $ids source => id */
    public function saveExternalIds(int $mediaId, array $ids): void
    {
        foreach ($ids as $source => $id) {
            $id = trim((string) $id);
            if (!isset(self::SOURCES[$source])) {
                throw new InvalidArgumentException("Unknown external source '$source'");
            }
            if ($id === '') {
                $this->pdo->prepare('DELETE FROM media_external_ids WHERE media_id = ? AND source = ?')->execute([$mediaId, $source]);
                continue;
            }
            if (!preg_match(self::SOURCES[$source], $id)) {
                throw new InvalidArgumentException("Invalid $source id");
            }
            $this->pdo->prepare('INSERT INTO media_external_ids (media_id, source, external_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE external_id = VALUES(external_id)')
                ->execute([$mediaId, $source, $id]);
        }
    }

    /** @throws InvalidArgumentException */
    public static function clean(string $field, mixed $value): int|string|null
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ($value === '' || $value === 'null') {
            return null;
        }
        if ($field === 'isbn13') {
            return self::isbn13($value);
        }
        if (self::FIELDS[$field] === null) {
            if (!preg_match('/^[a-z]{2}$/iD', $value)) {
                throw new InvalidArgumentException("$field must be a two-letter code");
            }
            return $field === 'country' ? strtoupper($value) : strtolower($value);
        }
        $max = self::FIELDS[$field];
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0 || (int) $value > $max) {
            throw new InvalidArgumentException("$field must be a whole number between 0 and $max");
        }
        return (int) $value ?: null; // 0 means unknown
    }

    /** Accepts ISBN-10 or ISBN-13, with or without dashes. */
    private static function isbn13(string $value): string
    {
        $digits = strtoupper((string) preg_replace('/[\s-]+/', '', $value));
        if (preg_match('/^\d{9}[\dX]$/D', $digits)) {
            $sum = 0;
            for ($i = 0; $i < 10; $i++) {
                $sum += (10 - $i) * ($digits[$i] === 'X' ? 10 : (int) $digits[$i]);
            }
            if ($sum % 11 === 0) {
                $base = '978' . substr($digits, 0, 9);
                return $base . self::checkDigit($base);
            }
        } elseif (preg_match('/^97[89]\d{10}$/D', $digits) && $digits[12] === self::checkDigit($digits)) {
            return $digits;
        }
        throw new InvalidArgumentException('This ISBN is not valid. Check the digits.');
    }

    private static function checkDigit(string $digits): string
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $digits[$i] * ($i % 2 ? 3 : 1);
        }
        return (string) ((10 - $sum % 10) % 10);
    }

    private function select(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $stmt = $this->pdo->prepare("SELECT * FROM $table WHERE media_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
