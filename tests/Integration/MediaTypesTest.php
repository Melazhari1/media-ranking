<?php

namespace App\Tests\Integration;

use App\Console\Command\SetCategoriesCommand;
use App\Import\ExportService;
use App\Import\ImportService;
use App\Import\Parsers;
use App\Metadata\MetadataResult;
use App\Services;
use App\Tests\Support\FakeHttpClient;
use MediaManager;
use Symfony\Component\Console\Tester\CommandTester;

final class MediaTypesTest extends DatabaseTestCase
{
    private MediaManager $m;
    private Services $s;

    protected function setUp(): void
    {
        parent::setUp();
        self::$pdo->exec("INSERT INTO categories (id, name, medium, format, is_extra) VALUES (4, 'Anime Movie', 'anime', 'movie', 0), (5, 'Music', 'anime', 'music', 1)");
        putenv('MMR_VAR_DIR=' . $this->varDir);
        $this->s = new Services(self::$pdo, dirname(__DIR__, 2), new FakeHttpClient(), fn () => null);
        $this->m = $this->s->media();
    }

    protected function tearDown(): void
    {
        putenv('MMR_VAR_DIR');
        parent::tearDown();
    }

    public function testExtrasAreHiddenUnlessInTheListOrChosen(): void
    {
        $this->insertRaw(['title' => 'Opening', 'category_id' => 5]);
        $this->insertRaw(['title' => 'Loved opening', 'category_id' => 5, 'status' => 'Watched']);
        $this->insertRaw(['title' => 'Show', 'category_id' => 1]);
        $this->insertRaw(['title' => 'No category', 'category_id' => null]);
        $titles = fn (array $f) => array_column($this->m->search($f, 20, 0, 'm.title ASC'), 'title');

        self::assertSame(['Loved opening', 'No category', 'Show'], $titles(['hide_extras' => true]));
        self::assertSame(3, $this->m->count(['hide_extras' => true]));
        self::assertSame(['Loved opening', 'Opening'], $titles(['hide_extras' => true, 'category_ids' => [5]]));
        self::assertCount(4, $titles([]));
    }

    public function testNewTypesGetTheirMediumAndFormat(): void
    {
        $id = $this->s->lookups()->categoryId('light novel');
        self::assertSame(['Light Novel', 'book', 'light_novel'], self::$pdo->query("SELECT name, medium, format FROM categories WHERE id = $id")->fetch(\PDO::FETCH_NUM));
        self::assertSame(1, $this->s->lookups()->categoryId('TV'), 'old name finds Anime Series');
    }

    public function testMetadataFillsDetailsAndKeepsBothSites(): void
    {
        $id = $this->insertRaw(['title' => 'Akira', 'category_id' => 4]);
        self::$pdo->exec("UPDATE media SET external_source = 'mal_anime', external_id = '47' WHERE id = $id");
        $this->s->details()->save($id, ['country' => 'JP']);
        $this->s->applier()->apply($id, new MetadataResult('tmdb_movie', '149', 'Akira', null, 1988, 'movie', 'Anime Movie',
            titles: ['Akira'], details: ['runtime_min' => 124, 'country' => 'US'], externalIds: ['imdb' => 'tt0094625']));

        $d = $this->s->details()->get($id);
        self::assertSame([124, 'JP'], [$d['runtime_min'], $d['country']], 'a value that is already there stays');
        self::assertEquals(['imdb' => 'tt0094625', 'tmdb_movie' => '149'], $this->s->details()->externalIds([$id])[$id]);
        self::assertSame('47', $this->fetchRow($id)['external_id']);
    }

    public function testClearingEveryDetailRemovesTheRow(): void
    {
        $id = $this->insertRaw(['title' => 'A']);
        $this->s->details()->save($id, ['page_count' => 10, 'isbn13' => '9780306406157']);
        $this->s->details()->save($id, ['page_count' => '', 'isbn13' => null]);
        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM media_details')->fetchColumn());
    }

    public function testExportThenImportKeepsDetails(): void
    {
        $id = $this->insertRaw(['title' => 'A book', 'year' => '1999']);
        $this->s->details()->save($id, ['page_count' => 321, 'original_language' => 'fr']);
        $this->s->details()->saveExternalIds($id, ['imdb' => 'tt0094625']);
        $out = fopen('php://memory', 'r+');
        (new ExportService($this->m, $this->s->genres(), $this->s->tags(), $this->s->details()))->writeCsv($out, []);
        rewind($out);
        $csv = stream_get_contents($out);
        self::$pdo->exec('DELETE FROM media');

        $import = new ImportService(self::$pdo, $this->m, $this->s->lookups(), $this->s->tags(), $this->s->genres(), $this->s->details(), $this->varDir);
        $import->commit(Parsers::mmrCsv($csv));
        $new = (int) self::$pdo->query('SELECT id FROM media')->fetchColumn();
        self::assertSame(321, $this->s->details()->get($new)['page_count']);
        self::assertSame('fr', $this->s->details()->get($new)['original_language']);
        self::assertSame(['imdb' => 'tt0094625'], $this->s->details()->externalIds([$new])[$new]);
    }

    public function testSetCategoriesCommandAndUndo(): void
    {
        $film  = $this->insertRaw(['title' => 'Apocalypto', 'category_id' => 4, 'status' => 'Plan to Watch']);
        $manga = $this->insertRaw(['title' => 'Otoyomegatari', 'category_id' => 4, 'status' => 'Plan to Watch']);
        $other = $this->insertRaw(['title' => 'Other', 'category_id' => 4]);
        $this->s->lookups()->categoryId('Manga');
        $file = $this->varDir . '/in.csv';
        file_put_contents($file, "id,title,category\n$film,Apocalypto,Movie\n$manga,Otoyomegatari,Manga\n$other,Wrong title,Movie\n$other,Other,Nonsense\n999,X,Movie\n");
        $t = new CommandTester(new SetCategoriesCommand($this->s));

        $t->execute(['file' => $file, '--dry-run' => true]);
        self::assertSame(4, (int) $this->fetchRow($film)['category_id'], 'dry run writes nothing');

        $t->execute(['file' => $file]);
        $t->assertCommandIsSuccessful();
        self::assertStringContainsString('3 rows skipped', $t->getDisplay());
        self::assertSame(2, (int) $this->fetchRow($film)['category_id']);
        self::assertSame('Plan to Read', $this->fetchRow($manga)['status']);
        self::assertSame(4, (int) $this->fetchRow($other)['category_id']);

        $t->execute(['file' => glob($this->varDir . '/reports/categories-before-*.csv')[0]]);
        self::assertSame([4, 'Plan to Watch'], [(int) $this->fetchRow($manga)['category_id'], $this->fetchRow($manga)['status']]);
        self::assertSame(4, (int) $this->fetchRow($film)['category_id']);
    }
}
