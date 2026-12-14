<?php

namespace App\Tests\Unit;

use App\Domain\MediaStatus;
use App\Domain\MediaType;
use App\Domain\ProgressUnit;
use App\Import\Parsers;
use App\Metadata\JikanClient;
use App\Repository\DetailsRepository;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaTypeTest extends TestCase
{
    public function testNamesAreFoundInAnyCaseAndOldNamesStillWork(): void
    {
        self::assertSame('Light Novel', MediaType::canonical(' light novel '));
        self::assertSame('Anime Series', MediaType::canonical('TV'));
        self::assertSame('My own type', MediaType::canonical('My own type'));
        self::assertFalse(MediaType::isKnown('My own type'));
    }

    public function testMediumAndFormatPairsAreUnique(): void
    {
        $pairs = array_map(fn ($t) => "$t[0]/$t[1]", MediaType::TYPES);
        self::assertSame($pairs, array_unique($pairs));
    }

    public function testWordingAndUnitFollowTheType(): void
    {
        self::assertSame(MediaStatus::Read, MediaStatus::Watched->forCategory('Nonfiction'));
        self::assertSame(MediaStatus::Watching, MediaStatus::Reading->forCategory('Animated Movie'));
        self::assertSame(ProgressUnit::Chapter, ProgressUnit::defaultFor('Manhwa'));
        self::assertSame(ProgressUnit::Page, ProgressUnit::defaultFor('Book'));
        self::assertSame(ProgressUnit::Volume, ProgressUnit::defaultFor('Light Novel'));
        self::assertSame(ProgressUnit::Episode, ProgressUnit::defaultFor(null));
    }

    public function testFrontendUsesTheSameReadingTypes(): void
    {
        preg_match('/READING_CATEGORIES = \[(.*?)\]/s', (string) file_get_contents(dirname(__DIR__, 2) . '/js/status.js'), $m);
        $js = array_map(fn ($s) => trim($s, " '\n"), explode(',', $m[1]));
        $php = array_map('strtolower', array_values(array_filter(array_keys(MediaType::TYPES), MediaType::isPrint(...))));
        self::assertEqualsCanonicalizing($php, $js);
    }

    public function testProviderTypes(): void
    {
        self::assertSame('Anime Movie', MediaType::fromMalAnime('Movie'));
        self::assertSame('TV Special', MediaType::fromMalAnime('TV Special'));
        self::assertNull(MediaType::fromMalAnime(''));
        self::assertSame('Manhwa', MediaType::fromMalManga('Manhwa'));
        self::assertSame('Manga', MediaType::fromMalManga('One-shot'));
        self::assertSame('Anime Movie', MediaType::fromTmdb(false, true, 'ja'));
        self::assertSame('Animated Series', MediaType::fromTmdb(true, true, 'en'));
        self::assertSame('Movie', MediaType::fromTmdb(false, false, 'ja'), 'a Japanese film is not anime');
        self::assertSame('Miniseries', MediaType::fromTmdb(true, false, 'en', true));
        self::assertSame(115, JikanClient::minutes('1 hr 55 min'));
        self::assertSame(24, JikanClient::minutes('24 min per ep'));
        self::assertNull(JikanClient::minutes('Unknown'));
    }

    public function testOldExportsKeepTheirMeaning(): void
    {
        $json = fn (int $version) => Parsers::mmrJson(json_encode(['version' => $version, 'items' => [
            ['title' => 'A', 'category' => 'Movie'], ['title' => 'B', 'category' => 'Movie', 'external_source' => 'tmdb_movie', 'external_id' => '1'],
        ]]));
        self::assertSame(['Anime Movie', 'Movie'], array_column($json(2), 'category'));
        self::assertSame(['Movie', 'Movie'], array_column($json(3), 'category'));
        self::assertSame('Anime Movie', Parsers::mmrCsv("title,category\nA,Movie\n")[0]['category']);
        $new = Parsers::mmrCsv("title,category,page_count,external_ids\nA,Movie,12,imdb:tt0137523\n")[0];
        self::assertSame(['Movie', 12, ['imdb' => 'tt0137523']], [$new['category'], $new['page_count'], $new['external_ids']]);
    }

    public function testDetailValues(): void
    {
        self::assertSame('9780306406157', DetailsRepository::clean('isbn13', '0-306-40615-2'));
        self::assertSame('9780306406157', DetailsRepository::clean('isbn13', '978-0-306-40615-7'));
        self::assertSame('JP', DetailsRepository::clean('country', 'jp'));
        self::assertNull(DetailsRepository::clean('page_count', '0'));
        self::assertNull(DetailsRepository::clean('isbn13', ''));
    }

    public static function badValues(): array
    {
        return [['isbn13', '9780306406158'], ['isbn13', '123'], ['country', 'Japan'], ['page_count', '-1'], ['runtime_min', '1.5'], ['runtime_min', '99999']];
    }

    #[DataProvider('badValues')]
    public function testBadDetailValuesAreRefused(string $field, string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        DetailsRepository::clean($field, $value);
    }
}
