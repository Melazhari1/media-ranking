<?php

namespace App\Tests\Unit;

use App\Cache\FileCache;
use App\Http\HttpException;
use App\Http\RateLimiter;
use App\Media\PosterStore;
use App\Metadata\MalClient;
use App\Metadata\MetadataResult;
use App\Metadata\MetadataService;
use App\Metadata\TitleMatcher;
use App\Metadata\TmdbClient;
use App\Tests\Support\FakeHttpClient;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MetadataTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mmr-meta-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    private function service(FakeHttpClient $http, ?string $tmdbKey = 'k'): MetadataService
    {
        return new MetadataService(
            new MalClient($http, new RateLimiter($this->dir, 'mal', [1 => 1000]), 'client'),
            new TmdbClient($http, $tmdbKey),
            new FileCache($this->dir, 'metadata'),
        );
    }

    private function mal(FakeHttpClient $http = new FakeHttpClient(), ?string $id = 'client'): MalClient
    {
        return new MalClient($http, new RateLimiter($this->dir, 'mal', [1 => 1000]), $id);
    }

    public function testMalAnimeMapping(): void
    {
        $r = $this->mal()->map('anime', FakeHttpClient::malAnime(5114, 'Fullmetal Alchemist: Brotherhood', [
            'rating' => 'r', 'num_episodes' => 64, 'average_episode_duration' => 1460,
            'alternative_titles' => ['synonyms' => ['FMA:B'], 'en' => 'FMA Brotherhood', 'ja' => '鋼の錬金術師'],
        ]));
        self::assertSame('mal_anime', $r->externalSource);
        self::assertSame('5114', $r->externalId);
        self::assertSame('Anime Series', $r->category);
        self::assertSame([64, 'episode'], [$r->total, $r->unit]);
        self::assertSame(['runtime_min' => 24], $r->details);
        self::assertSame('R', $r->ageRating);
        self::assertSame(8.5, $r->publicScore);
        self::assertSame(2020, $r->year);
        self::assertSame(['Action', 'Drama', 'Military'], $r->genres);
        self::assertSame(['Fullmetal Alchemist: Brotherhood', 'FMA Brotherhood', '鋼の錬金術師', 'FMA:B'], $r->titles);
        self::assertStringNotContainsString('MAL Rewrite', $r->synopsis);
        self::assertStringStartsWith('https://cdn.myanimelist.net/', $r->posterUrl);
    }

    public function testMalTypesAndUnknownValues(): void
    {
        $type = fn (string $t) => $this->mal()->map('anime', ['id' => 1, 'title' => 'X', 'media_type' => $t])->category;
        self::assertSame(['Anime Movie', 'TV Special', 'ONA', 'PV', null], array_map($type, ['movie', 'tv_special', 'ona', 'pv', 'unknown']));
        $r = $this->mal()->map('anime', ['id' => 1, 'title' => 'X', 'num_episodes' => 0, 'average_episode_duration' => 0]);
        self::assertSame([null, null, null, null, []], [$r->total, $r->year, $r->publicScore, $r->ageRating, $r->details], '0 means unknown');
    }

    public function testMalNovelUsesVolumes(): void
    {
        $r = $this->mal()->map('manga', ['id' => 1, 'title' => 'Overlord', 'media_type' => 'light_novel', 'num_chapters' => 0, 'num_volumes' => 16, 'start_date' => '2012-07', 'mean' => 8.4]);
        self::assertSame(['mal_manga', 'Light Novel', 16, 'volume', 2012, null], [$r->externalSource, $r->category, $r->total, $r->unit, $r->year, $r->ageRating]);
        self::assertSame('Manhwa', $this->mal()->map('manga', ['id' => 1, 'title' => 'X', 'media_type' => 'manhwa'])->category);
    }

    public function testMalSearchSendsTheClientIdInAHeaderAndDropsExplicitTitles(): void
    {
        $http = new FakeHttpClient(['#v2/anime\?#' => FakeHttpClient::malList(FakeHttpClient::malAnime(1, 'Fine'), FakeHttpClient::malAnime(2, 'Explicit', ['nsfw' => 'black']))]);
        $found = $this->mal($http, 'my-client')->search('anime', str_repeat('long title ', 20));
        self::assertSame(['Fine'], array_map(fn ($r) => $r->title, $found));
        self::assertSame('my-client', $http->headers['X-MAL-CLIENT-ID']);
        self::assertStringNotContainsString('my-client', $http->requests[0]);
        parse_str((string) parse_url($http->requests[0], PHP_URL_QUERY), $q);
        self::assertSame(64, strlen($q['q']));
        self::assertSame([], $this->mal($http)->search('anime', 'ab'));
        self::assertCount(1, $http->requests, 'too short: not sent');
    }

    public function testWrongMalClientIdIsAnOutageButARefusedSearchIsNot(): void
    {
        $reply = fn (string $message) => $this->service(new FakeHttpClient(['#myanimelist#' => fn () => new HttpException($message, 400)]))->search('Monster ' . $message, 'anime');
        $res = $reply('HTTP 400 from api.myanimelist.net: Invalid client id');
        self::assertTrue($res['failed']);
        self::assertStringContainsString('MAL_CLIENT_ID in .env.local is not valid', $res['warnings'][0]);
        self::assertFalse($reply('HTTP 400 from api.myanimelist.net: invalid q')['failed']);
    }

    public function testMalNotConfiguredGivesWarningNotError(): void
    {
        $http = new FakeHttpClient();
        $svc = new MetadataService($this->mal($http, null), new TmdbClient($http, null), new FileCache($this->dir, 'metadata'));
        $res = $svc->search('Monster', 'anime');
        self::assertStringContainsString('MAL_CLIENT_ID', $res['warnings'][0]);
        self::assertFalse($res['failed']);
        self::assertSame([], $http->requests);
    }

    public function testTmdbMappingAndCertification(): void
    {
        $tmdb = new TmdbClient(new FakeHttpClient(), 'k');
        $movie = $tmdb->map('movie', [
            'id' => 550, 'title' => 'Fight Club', 'original_title' => 'Fight Club', 'release_date' => '1999-10-15',
            'poster_path' => '/p.jpg', 'backdrop_path' => '/b.jpg', 'vote_average' => 8.433, 'overview' => 'Rules.',
            'genres' => [['name' => 'Drama']],
            'release_dates' => ['results' => [['iso_3166_1' => 'US', 'release_dates' => [['certification' => 'R']]]]],
        ]);
        self::assertSame('tmdb_movie', $movie->externalSource);
        self::assertSame('Movie', $movie->category);
        self::assertSame('R', $movie->ageRating);
        self::assertSame(8.43, $movie->publicScore);
        self::assertSame('https://image.tmdb.org/t/p/w500/p.jpg', $movie->posterUrl);
        self::assertSame('https://image.tmdb.org/t/p/w1280/b.jpg', $movie->backdropUrl);
        self::assertNull($movie->altTitle);

        $tv = $tmdb->map('tv', ['id' => 1, 'name' => 'Planet Earth', 'first_air_date' => '2006-03-05', 'number_of_episodes' => 11,
            'genres' => [['name' => 'Documentary']], 'content_ratings' => ['results' => [['iso_3166_1' => 'US', 'rating' => 'TV-PG']]]]);
        self::assertSame('TV Series', $tv->category, 'documentary is a genre, not a type');
        self::assertSame(['Documentary'], $tv->genres);
        self::assertSame(11, $tv->total);
        self::assertSame('PG', $tv->ageRating);
    }

    public function testSearchIsCachedServerSide(): void
    {
        $http = new FakeHttpClient(['#api\.myanimelist\.net/v2/anime\?#' => FakeHttpClient::malList(FakeHttpClient::malAnime(1, 'Monster'))]);
        $svc = $this->service($http);
        $a = $svc->search('Monster', 'anime');
        $b = $svc->search('monster', 'anime');
        self::assertSame('Monster', $a['results'][0]->title);
        self::assertSame('Monster', $b['results'][0]->title);
        self::assertCount(1, $http->requests, 'second search served from cache');
    }

    public function testTmdbNotConfiguredGivesWarningNotError(): void
    {
        $http = new FakeHttpClient(['#myanimelist#' => ['data' => []]]);
        $res = $this->service($http, null)->search('Alien', 'all');
        self::assertSame([], $res['results']);
        self::assertStringContainsString('TMDB_API_KEY', $res['warnings'][0]);
        self::assertFalse((bool) preg_grep('#themoviedb#', $http->requests), 'key never needed, TMDB never called');
    }

    public function testProviderFailureBecomesWarning(): void
    {
        $http = new FakeHttpClient(['#myanimelist#' => fn () => new HttpException('HTTP 429', 429)]);
        $res = $this->service($http)->search('Naruto', 'anime');
        self::assertSame([], $res['results']);
        self::assertStringContainsString('429', $res['warnings'][0]);
        self::assertTrue($res['failed']);
    }

    public function testTmdbKeyNeverInResults(): void
    {
        $http = new FakeHttpClient(['#themoviedb.*search/multi#' => ['results' => [['media_type' => 'movie', 'id' => 1, 'title' => 'Alien', 'release_date' => '1979-05-25']]]]);
        $res = $this->service($http, 'secret-key')->search('Alien', 'screen');
        self::assertStringNotContainsString('secret-key', json_encode(array_map(fn ($r) => $r->toArray(), $res['results'])));
        self::assertStringContainsString('api_key=secret-key', $http->requests[0], 'key sent server-side only');
    }

    public function testDetailsValidatesInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service(new FakeHttpClient())->details('mal_anime', '../etc/passwd');
    }

    public function testKindForCategory(): void
    {
        self::assertSame('anime', MetadataService::kindForCategory('OVA'));
        self::assertSame('manga', MetadataService::kindForCategory('Light Novel'));
        self::assertSame('screen', MetadataService::kindForCategory('TV Series'));
        self::assertSame('screen', MetadataService::kindForCategory('Movie'));
        self::assertSame('anime', MetadataService::kindForCategory('Anime Movie'));
        self::assertSame('all', MetadataService::kindForCategory(null));
    }

    public function testTitleMatcherConfidence(): void
    {
        $cand = new MetadataResult('mal_anime', '1', 'Sousou no Frieren', 'Frieren: Beyond Journey\'s End', 2023, 'TV', 'Anime Series', titles: ['Sousou no Frieren']);
        self::assertGreaterThanOrEqual(0.95, TitleMatcher::confidence(['title' => 'Sousou no Frieren', 'year' => 2023, 'category' => 'Anime Series'], $cand));
        self::assertGreaterThanOrEqual(0.9, TitleMatcher::confidence(['title' => 'Frieren: Beyond Journey’s End', 'year' => 2023, 'category' => 'Anime Series'], $cand));
        self::assertLessThan(0.9, TitleMatcher::confidence(['title' => 'Sousou no Frieren 2nd Season', 'year' => 2026, 'category' => 'Anime Series'], $cand));
        self::assertLessThan(0.5, TitleMatcher::confidence(['title' => 'Naruto', 'year' => 2002, 'category' => 'Anime Series'], $cand));
    }

    public function testRateLimiterWaitsWhenWindowIsFull(): void
    {
        $now = 1000.0;
        $slept = [];
        $limiter = new RateLimiter($this->dir, 'rl', [1 => 3, 60 => 60], function (float $s) use (&$now, &$slept) {
            $slept[] = $s;
            $now += $s;
        }, function () use (&$now) {
            return $now;
        });
        for ($i = 0; $i < 3; $i++) {
            $limiter->acquire();
        }
        self::assertSame([], $slept, 'first 3 requests in a second are free');
        $limiter->acquire();
        self::assertCount(1, $slept);
        self::assertEqualsWithDelta(1.0, $slept[0], 0.05, 'the 4th waits ~1 s');
    }

    public function testPosterStoreAllowListAndValidation(): void
    {
        $jpeg = FakeHttpClient::jpeg();
        $http = new FakeHttpClient(['#cdn\.myanimelist\.net/ok#' => $jpeg, '#cdn\.myanimelist\.net/html#' => '<html>nope</html>']);
        $store = new PosterStore($http, $this->dir . '/medias');

        $name = $store->download('https://cdn.myanimelist.net/ok.jpg');
        self::assertMatchesRegularExpression('/^[a-f0-9]{20}\.jpg$/', $name);
        self::assertNull($store->qualityProblem($name));

        try {
            $store->download('https://evil.example.com/x.jpg');
            self::fail('disallowed host accepted');
        } catch (InvalidArgumentException) {
        }
        try {
            $store->download('http://cdn.myanimelist.net/ok.jpg');
            self::fail('plain http accepted');
        } catch (InvalidArgumentException) {
        }
        $this->expectException(HttpException::class);
        $store->download('https://cdn.myanimelist.net/html');
    }

    public function testPosterQualityProblems(): void
    {
        $store = new PosterStore(new FakeHttpClient(), $this->dir . '/medias');
        mkdir($this->dir . '/medias', 0777, true);
        file_put_contents($this->dir . '/medias/small.jpg', FakeHttpClient::jpeg(90, 120));
        self::assertSame('no poster', $store->qualityProblem(''));
        self::assertSame('file missing', $store->qualityProblem('nope.jpg'));
        self::assertSame('watermarked (alamy)', $store->qualityProblem('alamy-stock-123.jpg'));
        self::assertNotNull($store->qualityProblem('small.jpg'));
    }
}
