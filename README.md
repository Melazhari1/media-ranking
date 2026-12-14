# MMR — My Media Ranking

Personal media watchlist: Vue 3 (CDN, no build step) frontend, plain-PHP JSON API (`api.php`), MySQL.

## Requirements

- PHP ≥ 8.1 with `intl`, `mbstring`, `pdo_mysql`
- MySQL 8+ **or MariaDB 10.6+** (production runs MariaDB). Migrations avoid engine-specific SQL: no `REGEXP`
  in generated columns (MariaDB error #1901) and new tables copy the `media` table's charset/collation
  (`App\Database\TableOptions`). The full test suite passes on MySQL 9.1 and MariaDB 11.5:
  `DB_HOST=127.0.0.1 DB_PORT=3307 composer test` runs it against WAMP's MariaDB.
- Composer (runtime + tests). Node ≥ 20 only for lint/tests — the site needs no build.

## Setup

```bash
composer install            # on the server: composer install --no-dev --optimize-autoloader
cp .env.example .env        # optional; config.php still works for DB credentials
php bin/console migrations:migrate
```

Bump the `?v=` query string in `index.html` / `app.js` imports on each deploy so browsers fetch new files.

## Sign-in and security

```bash
php bin/console app:set-password     # asks twice, stores only a hash in .env.local
```

- **Run it once on every server.** Until a password is set, the app only answers requests from the same
  machine (`localhost`); everyone else gets "No password set". Changing the password signs out all devices.
- You stay signed in for 30 days. Sign out from Settings. 5 wrong passwords block an IP address for 15 minutes.
- `index.php` and `api.php` need the sign-in; `/u/{username}` (opt-in public profile) does not.
- Poster files in `medias/` are served directly by the web server, without the sign-in. Add Basic auth (see
  "Public profile") if they must be private too.
- Every API write needs the header `X-MMR-Request: 1` (sent by `js/api.js`) and must come from the same origin,
  otherwise it is refused with 403. This stops other websites from acting through your browser.
- `.htaccess` refuses every dot-file and dot-folder (`.git`, `.env`…). Check after each deploy that
  `/.git/config` answers 403.

## Database migrations (Doctrine Migrations)

Every schema change is a reversible migration in `migrations/`.

| Command | What it does |
|---|---|
| `php bin/console migrations:status` | Show current / pending versions |
| `php bin/console migrations:migrate` | Apply all pending migrations |
| `php bin/console migrations:migrate prev` | Roll back the last migration |
| `php bin/console migrations:execute --down 'App\Migrations\VersionXXXX'` | Roll back one specific migration |
| `php bin/console migrations:generate` | Create an empty migration class |

**Always back up first:** `mysqldump --single-transaction DBNAME > backup.sql`

| Version | Change | Rollback notes |
|---|---|---|
| `Version20261121000001` | `media.sort_title`, `public_score`, `score_source`, `deleted_at` (+ indexes) | Lossless for titles/scores (`score_mal` is kept in sync). Soft-deleted items reappear. |
| `Version20261121000002` | Progress (`progress_current/total/unit`), `started_at`, `finished_at`, `rewatch_count`; `rewatch_log` table | Drops tracking data entered since |
| `Version20261121000003` | `release_year` (generated from `year`), `external_source/id`, `synopsis`, `backdrop_url`, `last_synced_at`; `genres`, `media_genre` | Drops fetched metadata/genres |
| `Version20261121000004` | `tags`, `media_tag` | Drops tags |
| `Version20261121000005` | `user_lists`, `user_list_media` (ordered) | Drops lists |
| `Version20261121000006` | Indexes on `status`, `category_id`, `rating_id`, `created_at` | Indexes only |
| `Version20261121000007` | `settings` (public profile options) | Drops settings (profile turns off) |
| `Version20261214000001` | Media types: `categories.medium`, `format`, `is_extra`; `TV` → `Anime Series`, `Movie` → `Anime Movie`, new `Movie` for live action | Old names return; titles in new types move to the closest old one (Manhwa → Manga…) |
| `Version20261214000002` | `media_details` (runtime, pages, ISBN…), `media_external_ids` | Drops those facts and extra ids |

Join tables cascade on a **hard** delete of a media row (`app:purge-deleted`); a soft delete keeps
them, so Undo restores tags/lists/genres too.

### Media types

A category is a **medium** (`anime`, `animation`, `live_action`, `comic`, `book`) plus a **format** (`series`,
`movie`, `ova`…). `App\Domain\MediaType` is the catalogue; the Watch/Read wording, the progress unit and the
metadata provider all come from it. `Movie` means live action, `Anime Movie` and `Animated Movie` are separate.
Documentary is a genre. Types with `is_extra` (Music, CM, PV) are hidden on the home page by default, unless the
title is in the list or the type is chosen in the filter.

### Statuses

`media.status` stays a `VARCHAR(20)` holding display values; the allowed set lives in
`App\Domain\MediaStatus`: `Plan to Watch`, `Plan to Read`, `Watching`, `Reading`, `Watched`, `Read`,
`On Hold`, `Dropped`, `Rewatching` (NULL or `''` = not in list). Unknown values are rejected with HTTP 400.
Before deploying, check production has no other values:

```sql
SELECT status, COUNT(*) FROM media GROUP BY status;
```

## Console commands

All batch commands are resumable (checkpoint in `var/checkpoints/`), support `--dry-run`, and write
CSV reports to `var/reports/`. **Run with `--dry-run` first.**

### `app:normalize-titles`

Cleans titles and fills `sort_title` (used for A–Z sorting and search).

- Default ("safe") mode: Unicode NFC, plus NFKC **only** for fake-styled characters
  (Mathematical bold/italic letters such as `𝐓𝐡𝐞 𝐁𝐥𝐚𝐜𝐤 𝐏𝐡𝐨𝐧𝐞`, full-width forms such as `Ｒｅ：ＺＥＲＯ`),
  removes zero-width characters and trims whitespace. Real characters like `C³`, `DNA²`, `Ranma ½`, `…` are kept.
- `--full-nfkc`: plain NFKC on whole titles (turns `C³` into `C3` — not recommended).
- Never changes letter case. All-lowercase titles are listed in `lowercase-titles-*.csv` for manual review.
- `sort_title` = full NFKC, lowercased, leading `The/A/An` removed.

```bash
php bin/console app:normalize-titles --dry-run
php bin/console app:normalize-titles                    # resumes automatically if interrupted
php bin/console app:normalize-titles --restart          # ignore checkpoint
php bin/console app:normalize-titles --revert=var/reports/title-changes-YYYYMMDD-HHMMSS.csv
```

`--revert` only restores rows whose title is still the normalized value (later edits are kept).

### `app:backfill-public-scores`

Copies `score_mal` → `public_score` with `score_source = mal`. Scores of 0 stay `NULL` (shown as "—").
Only touches rows where `public_score IS NULL`; never overwrites a score set by hand.

```bash
php bin/console app:backfill-public-scores --dry-run
php bin/console app:backfill-public-scores
```

Until it runs, the API falls back to `score_mal`, so the order of deploy steps doesn't matter.

### `app:report-uncategorized`

Read-only. Lists media with no category or a missing category id (`uncategorized-*.csv`).
These are shown under **Unknown** in the Categories filter.

### `app:purge-deleted` (destructive)

Deleting from the UI is a soft delete (Undo toast; `POST api.php?action=restore&id=N`).
This permanently removes rows deleted more than N days ago.

```bash
php bin/console app:purge-deleted --older-than=30 --dry-run
php bin/console app:purge-deleted --older-than=30       # asks for confirmation (or --force)
```

### `app:reset-imported-ratings` (reversible)

The legacy MAL importer copied the MAL score into "My Rating". This resets those copies to 0 on items
**not in your list** (status empty), after writing every old value to `rating-reset-backup-*.csv`.
In-list items with a rating equal to the MAL score are only listed in `ratings-equal-mal-in-list-*.csv`.

```bash
php bin/console app:reset-imported-ratings --dry-run
php bin/console app:reset-imported-ratings
php bin/console app:reset-imported-ratings --revert=var/reports/rating-reset-backup-YYYYMMDD-HHMMSS.csv
```

### `app:set-categories` (reversible)

Sets the type of many titles from a CSV (`id,title,category`). Rows whose title does not match the id are
skipped. Old values go to `categories-before-*.csv`; run the command with that file to undo.

```bash
php bin/console app:set-categories types.csv --dry-run
php bin/console app:set-categories types.csv
```

### `app:backfill-metadata`

Re-matches items without an external id whose public score is missing, or whose poster is missing, tiny
(< 4 KB), low-resolution (< 150 px wide) or from a watermarked stock site (`alamy`). Anime/manga categories
search MyAnimeList, animation and live action search TMDB, unknown types search both.

- Confidence ≥ `--min-confidence` (default 0.9) → applied, **filling empty fields only** (poster only when
  it has a quality problem). Status, my rating, notes and progress are never touched.
- 0.5 – 0.9 → `metadata-review-*.csv`. Put `yes` in the `approve` column, then
  `php bin/console app:backfill-metadata --apply-review=<file>`.
- Below 0.5 / errors → `metadata-no-match-*.csv`.

```bash
php bin/console app:backfill-metadata --dry-run --limit=50   # sample run, writes reports only
php bin/console app:backfill-metadata                         # resumable (var/checkpoints/)
php bin/console app:backfill-metadata --ids=12,34 --include-matched
```

`--in-list` limits the run to titles in your list; `--missing-details` also picks titles without a synopsis or genres.
When a provider is down the run stops by itself without skipping titles; run the same command again to continue.

MyAnimeList needs a free `MAL_CLIENT_ID` (create it on <https://myanimelist.net/apiconfig>) in `.env.local`. The app sends
at most 60 requests a minute (enforced across processes), so ~10 000 candidates take ≈ 3 h. Jikan, used before, closed
on 1 October 2026.
TMDB needs `TMDB_API_KEY` in `.env` (a v3 key or a v4 read token); it is only ever used server-side.

### `app:import` / `app:export`

```bash
php bin/console app:import animelist.xml --dry-run     # MyAnimeList XML export (anime or manga, .xml or .xml.gz)
php bin/console app:import diary.csv                   # Letterboxd: watched/ratings/diary/watchlist.csv
php bin/console app:import mmr-export.json             # MMR's own JSON/CSV export
php bin/console app:export --format=csv --in-list -o my-list.csv
```

Preview shows create / update / skip counts. Duplicates are detected by external id first, then
title + year (title alone only when unambiguous), and repeated rows inside one file are skipped.
Updates never blank out existing values and never overwrite existing notes.

## API changes

| Request | Notes |
|---|---|
| `GET api.php?...&order_by=m.public_score DESC` | New sort key; legacy `m.score_mal DESC/ASC` still accepted |
| `GET api.php?category_ids=<Unknown id>` | Also returns uncategorized media |
| `POST api.php[?id=N]` with `public_score`, `score_source` (`mal`/`tmdb`/`imdb`/`manual`) | Empty or 0 → no score. Legacy `score_mal` still accepted (as MAL) |
| `DELETE api.php?id=N` | Soft delete; 404 if not found |
| `POST api.php?action=restore&id=N` | Undo a delete |
| `GET api.php?action=statuses` | Allowed status values |
| `POST api.php?action=update_tracking&id=N` | JSON with any of `progress_current`, `progress_total`, `progress_unit` (`episode`/`chapter`/`volume`/`page`), `started_at`, `finished_at` (`YYYY-MM-DD`), `rewatch_count`. Partial; validated (400 on error). Returns the updated row |
| `GET api.php?order_by=m.year ASC\|DESC` | Now numeric via `release_year`; unknown years (`N/A`) last |
| any write with an unknown `status` | 400 |
| `GET ?action=lookup&q=…&type=anime\|manga\|movie\|tv\|screen\|all\|auto[&category=…]` | Auto-fill suggestions (MyAnimeList/TMDB), cached 24 h server-side; `warnings` explains a missing TMDB key or a provider outage |
| `GET ?action=lookup_details&source=mal_anime\|mal_manga\|tmdb_movie\|tmdb_tv&id=N` | Full metadata + matching `category_id` / `rating_id`; 502 when the provider is down |
| `POST api.php[?id=N]` extras | `image_url` (poster from MAL/TMDB CDNs only), `external_source`, `external_id`, `synopsis`, `backdrop_url`, `genres` (array/JSON), `tags`, tracking fields, `runtime_min`, `page_count`, `chapter_count`, `volume_count`, `isbn13`, `original_language`, `country`, `external_ids` (JSON `{source: id}`, '' removes one) |
| `POST ?action=progress&id=N` `{by}` | +N progress; starts tracking (status → Watching/Reading, `started_at`). Returns `reached_total` |
| `POST ?action=complete&id=N` `[{finished_at}]` | Watched/Read, progress = total, `finished_at`; completing a Rewatching item logs the rewatch |
| `GET ?action=stats` | One aggregated dashboard payload, cached 10 min, invalidated by writes |
| `GET ?action=recommendations[&rows=2&limit=12]` | "Because you liked X" rows |
| `GET ?action=random&limit=N` + list filters | Random items respecting filters (`limit=1` = "pick one for me") |
| `GET ?action=detail&id=N` | Item + genres, tags, lists, rewatch log, related titles |
| `GET ?action=home_rows` | Continue watching, recently added, top rated, random picks |
| `GET ?action=export&format=json\|csv[&scope=filtered&…filters]` | File download |
| `POST ?action=import_preview` (multipart `file`) → `POST ?action=import_commit` `{token, create, update}` | Two-step import |

List filters (list, random, export): `keyword`, `category_ids`, `rating_ids`, `statuses`, `tag_ids`,
`genre_ids`, `list_id`, `finished_year`, `in_progress=1`, `exclude_adult=1`, `hide_extras=1`. New sort keys: `progress DESC|ASC`,
`m.status ASC|DESC`, `category ASC|DESC`, `finished DESC`.

Security changes: uploads are validated by content (JPEG/PNG/WebP/GIF only; previously any file type
could be uploaded into `medias/`), the wildcard CORS header was removed, and server errors no longer
leak SQL messages.

Responses now include `public_score`, `score_source`, `sort_title`, `created_at`, `release_year`, the progress/date fields and external metadata; `GET ?id=N` also returns `synopsis` (`score_mal` is no longer returned).

Phase 4 endpoints:

| Request | Notes |
|---|---|
| `POST ?action=batch` `{ids, op, value}` | One endpoint for bulk actions: `set_status` (wording adapted per category), `set_category`, `set_rating`, `add_to_list`, `add_tags`, `delete` (soft), `restore`. Max 1000 ids, transactional |
| `GET ?action=lists` · `POST list_create {name, description?, is_public?}` · `list_update&id` · `list_delete&id` · `list_reorder {ids}` | Custom lists |
| `POST list_add_items&id {media_ids}` · `list_remove_item&id {media_id}` · `list_reorder_items&id {media_ids}` | List contents (ordered) |
| `GET ?action=tags[&q=…]` · `POST ?action=media_tags&id=N {tags: [...]}` | Tag autocomplete / replace an item's tags |
| `GET ?action=diary&year=YYYY\|all` | Finished items + logged rewatches, newest first |
| `POST ?action=log_rewatch&id=N {started_at?, finished_at?, notes?}` | Adds history, increments `rewatch_count` |
| `GET ?action=settings` · `POST ?action=settings_save` | Public profile options |

## Frontend

Vue 3 + Vue Router from the CDN, ES modules, **no build step** (deploy = upload files).

```
index.php            app shell: <base href>, theme before first paint, per-route <title>/meta/Open Graph
app.js               router + header + global modals
js/api.js            fetch wrapper      js/store.js   prefs (localStorage), lookups, filters, toast/confirm
js/status.js         status groups + category wording      js/format.js  scores, progress, slugs
js/actions.js        +1 progress / complete / delete-with-undo shared by cards, table and detail page
js/components/       common (badge, pagination, modal, toast), cards (grid card, table, carousel),
                     forms (Add/Edit with auto-fill, tag input), modals (import/export, pick one, add to list),
                     bulk (selection bar), settings
js/views/            Home, Detail (/media/:id-slug), Stats, Diary, Lists
```

Routes: `/` (filters are kept in the URL: `?q=&cat=&status=&tag=&list=&finished=&sort=&page=`), `/media/12-slug`,
`/stats`, `/diary`, `/lists`, and the public `/u/{username}`. `.htaccess` rewrites unknown paths to `index.php`.

**Every deploy:** bump the asset version in `index.php` (`ASSET_VERSION`) **and** every `?v=` in the JS imports
(they must all match, otherwise a module loads twice with separate state):

```bash
grep -rl "2\.1\.2" app.js js index.php login.php | xargs sed -i "s/2\.1\.2/2.1.3/g"
```

UI preferences in `localStorage`: `theme`, `mmr.viewMode` (grid/list), `mmr.pageSize`, `mmr.collapsedRows`.

Status colours (badges, filters, stats) are CSS tokens `--st-plan|active|done|on_hold|dropped|rewatching`
with separate light/dark values, checked for colour-blind separation and contrast. Text never relies on
colour alone: badges show a coloured dot next to the label.

## Public profile (opt-in)

Settings (gear icon) → enable, choose a username. `/u/{username}` is server-rendered by `public.php`, shows stats,
your top 10 and lists marked public, never your notes or adult (Rx) items unless you tick those options.
`/u/{username}/og.png` (`og.php`) is a 1200×630 Open Graph card with your top posters, cached for an hour.
Set `OG_FONT=/path/to/font.ttf` in `.env` if the server has no DejaVu/Liberation font (a built-in fallback is used otherwise).

The built-in sign-in already leaves the profile public. If you also protect the site with basic auth, keep the app private but let the profile through — in the
production `.htaccess` (Apache 2.4; adjust the path prefix if MMR is installed in a sub-folder):

```apache
AuthType Basic
AuthName "MMR"
AuthUserFile /home/YOUR_USER/path/to/.htpasswd
<RequireAny>
    Require valid-user
    Require expr "%{THE_REQUEST} =~ m#^GET\s+/u/[A-Za-z0-9_-]{3,30}(/og\.png)?/?\s#"
    Require expr "%{THE_REQUEST} =~ m#^GET\s+/public\.php\?u=[A-Za-z0-9_-]{3,30}&poster=\d+\s#"
</RequireAny>
```

Then check from a private window: `/u/name` loads, `/` and `/api.php` still ask for the password.

## Deploying an update

1. `mysqldump --single-transaction DB > backup.sql`
2. Upload the files (keep your production `.htaccess` auth lines — merge, don't overwrite), then
   `composer install --no-dev --optimize-autoloader`
3. `php bin/console migrations:status` → `php bin/console migrations:migrate`
4. Data commands, always `--dry-run` first: `app:backfill-public-scores`, `app:normalize-titles`,
   `app:reset-imported-ratings`, `app:backfill-metadata`
5. Bump the asset version (see Frontend) so browsers load the new JS/CSS.

## Tests & lint

```bash
composer test     # PHPUnit: unit + integration (recreates the hostinger_mediarank_test database)
composer lint     # php -l on all project files
npm install       # once
npm run check     # ESLint + node:test for js/
```

Integration tests refuse to run against a database whose name doesn't end in `_test`.
