<?php

namespace App\Tests\Support;

use App\Http\HttpClient;
use App\Http\HttpException;

/** Routes URLs (regex => response) and records every request. */
final class FakeHttpClient implements HttpClient
{
    public array $requests = [];
    /** @var array<string,string> headers of the last getJson() */
    public array $headers = [];

    /** @param array<string, array|callable|string> $routes regex => JSON array | callable(url) | raw bytes for getBytes */
    public function __construct(public array $routes = [])
    {
    }

    public function getJson(string $url, array $headers = []): array
    {
        $this->headers = $headers;
        $this->requests[] = $url;
        foreach ($this->routes as $pattern => $response) {
            if (preg_match($pattern, $url)) {
                $r = is_callable($response) ? $response($url) : $response;
                if ($r instanceof HttpException) {
                    throw $r;
                }
                return $r;
            }
        }
        throw new HttpException("No fake route for $url", 404);
    }

    public function getBytes(string $url, int $maxBytes): array
    {
        $this->requests[] = $url;
        foreach ($this->routes as $pattern => $response) {
            if (preg_match($pattern, $url)) {
                return ['body' => is_callable($response) ? $response($url) : $response, 'content_type' => 'image/jpeg'];
            }
        }
        throw new HttpException("No fake route for $url", 404);
    }

    /** A valid JPEG of the given size (generated with GD). */
    public static function jpeg(int $w = 300, int $h = 450): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 80, 160));
        for ($i = 0; $i < 200; $i++) { // noise so the file isn't tiny
            imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), imagecolorallocate($img, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagejpeg($img, null, 95);
        imagedestroy($img);
        return (string) ob_get_clean();
    }

    /** One anime as the MyAnimeList API v2 returns it. */
    public static function malAnime(int $id, string $title, array $over = []): array
    {
        return $over + [
            'id' => $id, 'title' => $title, 'main_picture' => ['medium' => "https://cdn.myanimelist.net/images/anime/1/$id.jpg", 'large' => "https://cdn.myanimelist.net/images/anime/1/{$id}l.jpg"],
            'alternative_titles' => ['synonyms' => [], 'en' => '', 'ja' => ''], 'start_date' => '2020-04-01',
            'synopsis' => "Synopsis of $title.\n\n[Written by MAL Rewrite]", 'mean' => 8.5, 'nsfw' => 'white', 'media_type' => 'tv',
            'genres' => [['id' => 1, 'name' => 'Action'], ['id' => 8, 'name' => 'Drama'], ['id' => 38, 'name' => 'Military']],
            'num_episodes' => 24, 'average_episode_duration' => 1440, 'start_season' => ['year' => 2020, 'season' => 'spring'], 'rating' => 'pg_13',
        ];
    }

    /** A search response. */
    public static function malList(array ...$nodes): array
    {
        return ['data' => array_map(fn ($n) => ['node' => $n], $nodes), 'paging' => []];
    }
}
