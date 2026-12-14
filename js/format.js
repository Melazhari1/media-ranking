export const SCORE_SOURCES = [
    { value: 'mal',    label: 'MAL' },
    { value: 'tmdb',   label: 'TMDB' },
    { value: 'imdb',   label: 'IMDb' },
    { value: 'manual', label: 'Manual' },
];

const SOURCE_LABELS = { mal: 'MAL', tmdb: 'TMDB', imdb: 'IMDb', manual: 'Score' };

/** Numeric public score or null when missing / 0. */
export function publicScoreValue(item) {
    const v = item?.public_score;
    const n = Number(v);
    return v === null || v === undefined || v === '' || !Number.isFinite(n) || n <= 0 ? null : n;
}

/** "MAL 6.7 ★", "TMDB 7.4 ★", or "—" when there is no score. */
export function formatPublicScore(item) {
    const n = publicScoreValue(item);
    if (n === null) return '—';
    const label = SOURCE_LABELS[item.score_source] ?? 'Score';
    return `${label} ${Number(n.toFixed(2))} ★`;
}

/** Tooltip for the public score badge. */
export function publicScoreTitle(item) {
    const src = SCORE_SOURCES.find(s => s.value === item?.score_source);
    return publicScoreValue(item) === null ? 'No public score' : `Public score (${src ? src.label : 'manual'})`;
}

/** Category name, falling back to "Unknown" for uncategorized media. */
export function categoryName(item) {
    return (item?.categories || '').trim() || 'Unknown';
}

export const MEDIUMS = [
    { value: 'anime',       label: 'Anime' },
    { value: 'animation',   label: 'Animation' },
    { value: 'live_action', label: 'Live action' },
    { value: 'comic',       label: 'Comics & manga' },
    { value: 'book',        label: 'Books' },
];
export const mediumLabel = (medium) => MEDIUMS.find(m => m.value === medium)?.label ?? 'Other';

/** Categories grouped by medium, in display order: [{ label, items }]. */
export function groupCategories(categories) {
    return [...MEDIUMS.map(m => m.value), null]
        .map(medium => ({ label: mediumLabel(medium), items: categories.filter(c => (c.medium ?? null) === medium) }))
        .filter(g => g.items.length);
}

/** 115 → "1 h 55 min" */
export function formatRuntime(minutes) {
    const h = Math.floor(minutes / 60);
    return [h ? `${h} h` : '', minutes % 60 ? `${minutes % 60} min` : ''].filter(Boolean).join(' ');
}

const displayName = (type, code) => {
    try { return new Intl.DisplayNames(undefined, { type }).of(code) ?? code; } catch { return code; }
};

/** Type-specific facts that are known, for the detail page: [{ label, value }]. */
export function mediaFacts(d) {
    const num = (n) => Number(n).toLocaleString();
    return [
        ['Runtime', d?.runtime_min && formatRuntime(Number(d.runtime_min))],
        ['Pages', d?.page_count && num(d.page_count)],
        ['Chapters', d?.chapter_count && num(d.chapter_count)],
        ['Volumes', d?.volume_count && num(d.volume_count)],
        ['Language', d?.original_language && displayName('language', d.original_language)],
        ['Country', d?.country && displayName('region', d.country)],
        ['ISBN', d?.isbn13],
    ].filter(([, value]) => value).map(([label, value]) => ({ label, value }));
}

const EXTERNAL_SITES = {
    mal_anime:  ['MyAnimeList', 'https://myanimelist.net/anime/'],
    mal_manga:  ['MyAnimeList', 'https://myanimelist.net/manga/'],
    tmdb_movie: ['TMDB', 'https://www.themoviedb.org/movie/'],
    tmdb_tv:    ['TMDB', 'https://www.themoviedb.org/tv/'],
    imdb:       ['IMDb', 'https://www.imdb.com/title/'],
};

/** Links to every site that knows this title: [{ label, url }]. */
export function externalLinks(item) {
    const ids = { ...(item?.external_ids || {}) };
    if (item?.external_id) ids[item.external_source] = item.external_id;
    return Object.entries(ids).filter(([s]) => EXTERNAL_SITES[s])
        .map(([s, id]) => ({ label: EXTERNAL_SITES[s][0], url: EXTERNAL_SITES[s][1] + encodeURIComponent(id) }));
}

export function myScore(item) {
    const n = Number(item?.score);
    return Number.isFinite(n) && n > 0 ? Number(n.toFixed(1)) : null;
}

export function posterUrl(item) {
    return item?.image ? 'medias/' + encodeURIComponent(item.image) : 'https://placehold.co/400x600/333/FFF?text=No+Image';
}

export function isAdult(item) {
    return (item?.rating_label || '').toLowerCase() === 'hentai' || item?.ratings === 'Rx';
}

export function slugify(text) {
    return String(text || '')
        .normalize('NFKD').replace(/[̀-ͯ]/g, '')
        .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
        .slice(0, 60) || 'media';
}

/** Route path for the detail page: /media/12-the-black-phone */
export function mediaPath(item) {
    return `/media/${item.id}-${slugify(item.title)}`;
}

const UNIT_SHORT = { episode: 'Ep', chapter: 'Ch', volume: 'Vol', page: 'p.' };
const UNIT_PLURAL = { episode: 'episodes', chapter: 'chapters', volume: 'volumes', page: 'pages' };

export const unitShort = (u) => UNIT_SHORT[u] ?? 'Ep';
export const unitPlural = (u) => UNIT_PLURAL[u] ?? 'episodes';

/** "Ep 7 / 24", "Ch 12", or '' when there is nothing to show. */
export function progressLabel(item) {
    const cur = item?.progress_current;
    const tot = item?.progress_total;
    if ((cur === null || cur === undefined) && !tot) return '';
    return `${unitShort(item.progress_unit)} ${Number(cur || 0)}${tot ? ' / ' + Number(tot) : ''}`;
}

/** 0–100, or null without a total. */
export function progressPct(item) {
    const tot = Number(item?.progress_total);
    if (!tot) return null;
    return Math.max(0, Math.min(100, Math.round((Number(item.progress_current || 0) / tot) * 100)));
}

export function formatDate(d) {
    if (!d) return '';
    const date = new Date(d + (d.length === 10 ? 'T00:00:00' : ''));
    return Number.isNaN(date.getTime()) ? d : date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

export const todayIso = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

export function formatNumber(n) {
    return Number(n || 0).toLocaleString();
}
