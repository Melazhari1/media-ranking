<?php

namespace App\Tests\Integration;

use App\Console\Application;
use App\Domain\MediaType;
use PDO;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Every migration must be reversible: migrate down to 0 and back up without losing rows. */
final class MigrationsTest extends DatabaseTestCase
{
    private function migrate(string $version): void
    {
        $app = new Application();
        $app->setAutoExit(false);
        $out = new BufferedOutput();
        $code = $app->run(new ArrayInput(['command' => 'migrations:migrate', 'version' => $version, '--no-interaction' => true]), $out);
        self::assertSame(0, $code, $out->fetch());
    }

    private function columns(): array
    {
        return self::$pdo->query('SHOW COLUMNS FROM media')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testDownAndUpRoundTripKeepsData(): void
    {
        $this->insertRaw(['title' => 'Survivor', 'score_mal' => 6.5, 'status' => 'Watched']);
        $before = $this->columns();

        $this->migrate('first');
        self::assertNotContains('sort_title', $this->columns());
        self::assertSame('Survivor', self::$pdo->query('SELECT title FROM media')->fetchColumn());

        $this->migrate('latest');
        self::assertSame($before, $this->columns());
        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM media')->fetchColumn());
    }

    public function testTypesKeepTheirMediaBothWays(): void
    {
        $typeOf = fn (string $title) => self::$pdo->query("SELECT c.name FROM media m LEFT JOIN categories c ON c.id = m.category_id WHERE m.title = '$title'")->fetchColumn();
        $this->migrate('App\\Migrations\\Version20261121000007');
        self::$pdo->exec('DELETE FROM categories');
        self::$pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'TV'), (2, 'Movie'), (3, 'Unknown'), (12, 'CM'), (40, 'Documentary'), (41, 'My own')");
        foreach (['Show' => 1, 'Akira' => 2, 'Ad' => 12, 'Mine' => 41, 'None' => null, 'Dangling' => 999] as $title => $category) {
            $this->insertRaw(['title' => $title, 'category_id' => $category]);
        }

        $this->migrate('latest');
        self::assertSame(['Anime Series', 'Anime Movie', 'CM', 'My own'], array_map($typeOf, ['Show', 'Akira', 'Ad', 'Mine']));
        self::assertSame(1, (int) self::$pdo->query("SELECT is_extra FROM categories WHERE id = 12 AND medium = 'anime'")->fetchColumn());
        self::assertFalse(self::$pdo->query("SELECT 1 FROM categories WHERE name = 'Documentary'")->fetchColumn(), 'unused: it is a genre');
        $known = self::$pdo->query('SELECT name, medium, format, is_extra FROM categories WHERE medium IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(count(MediaType::TYPES) - 1, $known);
        foreach ($known as $c) {
            self::assertSame([MediaType::medium($c['name']), MediaType::format($c['name']), MediaType::isExtra($c['name'])], [$c['medium'], $c['format'], (bool) $c['is_extra']]);
        }

        $movie = (int) self::$pdo->query("SELECT id FROM categories WHERE name = 'Movie'")->fetchColumn();
        $manhwa = (int) self::$pdo->query("SELECT id FROM categories WHERE name = 'Manhwa'")->fetchColumn();
        $this->insertRaw(['title' => 'Alien', 'category_id' => $movie]);
        $this->insertRaw(['title' => 'Solo Leveling', 'category_id' => $manhwa]);
        $this->migrate('App\\Migrations\\Version20261121000007');
        self::assertSame(['TV', 'Movie', 'Movie', 'Manga', 'My own'], array_map($typeOf, ['Show', 'Akira', 'Alien', 'Solo Leveling', 'Mine']));
        self::assertSame(8, (int) self::$pdo->query('SELECT COUNT(*) FROM media')->fetchColumn());
        self::assertSame(999, (int) self::$pdo->query("SELECT category_id FROM media WHERE title = 'Dangling'")->fetchColumn());

        $this->migrate('latest');
    }
}
