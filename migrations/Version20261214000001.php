<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Media types: each category becomes a medium (anime, live_action…) + a format (series, movie…).
 *
 * Every existing row came from the MyAnimeList import, so "TV" becomes "Anime Series" and "Movie"
 * becomes "Anime Movie" (same ids, media rows are not touched). A new "Movie" type is for live action;
 * move hand-added titles to it with app:set-categories.
 *
 * "Documentary" is a genre, not a type: the row is removed when nothing uses it.
 */
final class Version20261214000001 extends AbstractMigration
{
    private const RENAMES = ['TV' => 'Anime Series', 'Movie' => 'Anime Movie'];

    /** name => [medium, format, is_extra]. Frozen copy of App\Domain\MediaType::TYPES. */
    public const TYPES = [
        'Anime Series'    => ['anime', 'series', 0],
        'Anime Movie'     => ['anime', 'movie', 0],
        'OVA'             => ['anime', 'ova', 0],
        'ONA'             => ['anime', 'ona', 0],
        'Special'         => ['anime', 'special', 0],
        'TV Special'      => ['anime', 'tv_special', 0],
        'Music'           => ['anime', 'music', 1],
        'PV'              => ['anime', 'pv', 1],
        'CM'              => ['anime', 'cm', 1],
        'Animated Series' => ['animation', 'series', 0],
        'Animated Movie'  => ['animation', 'movie', 0],
        'Animated Short'  => ['animation', 'short', 0],
        'TV Series'       => ['live_action', 'series', 0],
        'Movie'           => ['live_action', 'movie', 0],
        'Miniseries'      => ['live_action', 'miniseries', 0],
        'Web Series'      => ['live_action', 'web_series', 0],
        'Manga'           => ['comic', 'manga', 0],
        'Manhwa'          => ['comic', 'manhwa', 0],
        'Manhua'          => ['comic', 'manhua', 0],
        'Comic'           => ['comic', 'comic', 0],
        'Book'            => ['book', 'book', 0],
        'Novel'           => ['book', 'novel', 0],
        'Light Novel'     => ['book', 'light_novel', 0],
        'Web Novel'       => ['book', 'web_novel', 0],
        'Nonfiction'      => ['book', 'nonfiction', 0],
        'Unknown'         => [null, null, 0],
    ];

    /** Rollback: types that did not exist before => where their media goes (old names). */
    private const MERGE_BACK = [
        'Movie' => 'Anime Movie', 'Animated Movie' => 'Anime Movie', 'Animated Short' => 'Anime Movie',
        'Animated Series' => 'TV Series', 'Miniseries' => 'TV Series',
        'Manhwa' => 'Manga', 'Manhua' => 'Manga', 'Comic' => 'Manga',
        'Web Novel' => 'Novel', 'Nonfiction' => 'Book',
    ];

    public function getDescription(): string
    {
        return 'Add medium/format/is_extra to categories; split anime from live action and animation';
    }

    public function preUp(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT 1 FROM categories GROUP BY name HAVING COUNT(*) > 1 LIMIT 1'),
            'Two categories have the same name. Merge them first; nothing was changed.'
        );
        $this->abortIf(
            (bool) $this->connection->fetchOne("SELECT 1 FROM categories WHERE name IN ('Anime Series', 'Anime Movie') LIMIT 1")
                && (bool) $this->connection->fetchOne("SELECT 1 FROM categories WHERE name IN ('TV', 'Movie') LIMIT 1"),
            'Old (TV, Movie) and new (Anime Series, Anime Movie) names both exist. Merge them first; nothing was changed.'
        );
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories
            ADD COLUMN medium   VARCHAR(12) NULL,
            ADD COLUMN format   VARCHAR(16) NULL,
            ADD COLUMN is_extra TINYINT(1)  NOT NULL DEFAULT 0');

        foreach (self::RENAMES as $old => $new) {
            $this->addSql('UPDATE categories SET name = ? WHERE name = ?', [$new, $old]);
        }
        foreach (self::TYPES as $name => [$medium, $format, $extra]) {
            $this->addSql('INSERT INTO categories (name) SELECT ? FROM (SELECT 1 AS one) x WHERE NOT EXISTS (SELECT 1 FROM categories WHERE name = ?)', [$name, $name]);
            $this->addSql('UPDATE categories SET name = ?, medium = ?, format = ?, is_extra = ? WHERE name = ?', [$name, $medium, $format, $extra, $name]);
        }

        $this->addSql("DELETE FROM categories WHERE name = 'Documentary' AND id NOT IN (SELECT category_id FROM media WHERE category_id IS NOT NULL)");
        $this->addSql("UPDATE categories SET medium = 'live_action', format = 'documentary' WHERE name = 'Documentary'");

        $this->addSql('ALTER TABLE categories
            ADD UNIQUE KEY uniq_categories_name (name),
            ADD UNIQUE KEY uniq_categories_type (medium, format)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE categories
            DROP INDEX uniq_categories_name,
            DROP INDEX uniq_categories_type');

        foreach (self::MERGE_BACK as $from => $to) {
            $this->addSql('UPDATE media m JOIN categories f ON f.id = m.category_id AND f.name = ? JOIN categories t ON t.name = ? SET m.category_id = t.id', [$from, $to]);
            $this->addSql('DELETE FROM categories WHERE name = ?', [$from]);
        }
        foreach (self::RENAMES as $old => $new) {
            $this->addSql('UPDATE categories SET name = ? WHERE name = ?', [$old, $new]);
        }
        $this->addSql("INSERT INTO categories (name) SELECT 'Documentary' FROM (SELECT 1 AS one) x WHERE NOT EXISTS (SELECT 1 FROM categories WHERE name = 'Documentary')");

        $this->addSql('ALTER TABLE categories
            DROP COLUMN medium,
            DROP COLUMN format,
            DROP COLUMN is_extra');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
