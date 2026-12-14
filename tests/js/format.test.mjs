import { test } from 'node:test';
import assert from 'node:assert/strict';
import { formatPublicScore, categoryName, formatRuntime, mediaFacts, externalLinks, groupCategories } from '../../js/format.js';

test('public score label per source', () => {
    assert.equal(formatPublicScore({ public_score: '6.70', score_source: 'mal' }), 'MAL 6.7 ★');
    assert.equal(formatPublicScore({ public_score: 7.4, score_source: 'tmdb' }), 'TMDB 7.4 ★');
    assert.equal(formatPublicScore({ public_score: '8.75', score_source: 'imdb' }), 'IMDb 8.75 ★');
    assert.equal(formatPublicScore({ public_score: 5, score_source: 'manual' }), 'Score 5 ★');
});

test('no score shows a dash, never 0', () => {
    for (const v of [null, undefined, '', 0, '0', '0.00']) {
        assert.equal(formatPublicScore({ public_score: v, score_source: 'mal' }), '—');
    }
});

test('missing category falls back to Unknown', () => {
    assert.equal(categoryName({ categories: null }), 'Unknown');
    assert.equal(categoryName({ categories: '  ' }), 'Unknown');
    assert.equal(categoryName({ categories: 'TV' }), 'TV');
});

test('type facts and site links', () => {
    assert.equal(formatRuntime(115), '1 h 55 min');
    assert.equal(formatRuntime(120), '2 h');
    assert.equal(formatRuntime(24), '24 min');
    assert.deepEqual(mediaFacts({ runtime_min: 24, page_count: null, country: null }), [{ label: 'Runtime', value: '24 min' }]);
    assert.deepEqual(mediaFacts(undefined), []);
    assert.deepEqual(externalLinks({ external_source: 'mal_anime', external_id: '47', external_ids: { imdb: 'tt0094625', other: '1' } }).map(l => l.url),
        ['https://www.imdb.com/title/tt0094625', 'https://myanimelist.net/anime/47']);
});

test('categories are grouped by medium, unknown last', () => {
    const groups = groupCategories([{ name: 'Unknown', medium: null }, { name: 'Book', medium: 'book' }, { name: 'OVA', medium: 'anime' }]);
    assert.deepEqual(groups.map(g => g.label), ['Anime', 'Books', 'Other']);
});
