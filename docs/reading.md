# Localizing results

Use localized projections for a response, a view or an export. The source model still decides which records are selected, and normal entity property access still reads the original text.

## Pick the right read method

| Method | Result |
| --- | --- |
| `$article->title` | Original property through CI4's entity accessors and casts. |
| `$article->getTranslation('title', 'de-CH')` | Stored value for the exact target if usable. Returns `null` on a miss or when the target is the source locale. |
| `$article->translated('title', 'de-CH')` | Exact translation, then configured fallbacks, then the original property. |
| `$article->toLocalizedArray('de-CH')` | Copy of the normal entity array with applicable translations substituted. |
| `$translations->find($reference, 'de-CH', 'title')` | Stored translation row and its metadata, including rows from an older source revision. |

When asking for display text, keep `''` and `null` distinct. An empty stored translation is a valid result and stops fallback. A missing exact translation returns `null`. A display method can also return `null` if it falls back to a null original. Escape values in the final rendering context, for example with CI4's `esc()` in an HTML view.

### Fallback and stale source text

Suppose an article is stored in Bosnian and the application configures `'de-CH' => ['de']`.

| Stored state | `getTranslation('title', 'de-CH')` | `translated('title', 'de-CH')` |
| --- | --- | --- |
| Swiss German is current | Swiss German title | Swiss German title |
| Swiss German is absent, German is current | `null` | German title |
| Swiss German is an intentionally empty translation | `''` | `''` |
| Swiss German is stale, German is current | `null` | German title |
| Neither target has a usable value | `null` | Bosnian original |

Editing an original title makes earlier translations of that title stale. Other fields keep their translations as long as their source text and source locale still match. A changed source locale affects every translated field on that record. The default `fallback` policy skips stale rows. `use_stale` makes them eligible in both exact and fallback reads. Editors can always inspect the stored rows using the service's raw reads.

A localized read in the source language uses the original immediately. See [locale configuration](configuration.md#choose-requested-and-source-locales) for implicit locale selection.

### Inspect translation coverage

```php
$coverage = $article->translationCoverage('title', 'de-CH');

$coverage->status->value; // current, stale, missing, or source
$coverage->requestedLocale; // de-CH
$coverage->displayLocale; // e.g. de when German supplies the fallback
```

The status describes the exact requested locale. With `use_stale`, a stale translation can still supply the display locale. An intentionally empty current translation counts as current. When the lookup falls back to the original, `displayLocale` is the source language. Use `$dataset->coverage($reference, 'title', 'de-CH')` for an explicit dataset. Coverage shares the same lazy batches as localized reads.

### Read the stored row before a write

A write flow needs the row that is actually stored, including a stale one: to remove a field an editor cleared, or to pass its `version` as a guard. `stored()` returns that `Translation` from the dataset's batch, with no per-record query. It is available since 3.1.0.

```php
$dataset          = $translations->dataset($model, $rows);
$expectedVersions = [];

foreach ($rows as $row) {
    // The dataset identifies each row by its primary key, not by its position in $rows.
    $id        = $row['id'];
    $reference = $translations->reference($model, $id);
    $stored    = $dataset->stored($reference, 'title', 'de');

    if ($stored !== null) {
        $expectedVersions[$id]['title'] = $stored->version;
        $isStale = $stored->source_hash !== TranslationService::sourceHash('bs', $row['title']);
    }
}
```

The returned entity is a copy, so editing it does not change the dataset's later reads. A bound entity offers the same read as `$article->storedTranslation('title', 'de')`. `stored()` reads only the exact locale, so a `de-CH` read does not return a `de` row. It returns `null` for the source locale and for a field without a row. It ignores the source hash and the stale policy, so compare `source_hash` with `TranslationService::sourceHash()` or use `coverage()` to tell a stale row from a current one. Unlike `getTranslation()` and `localized()`, it records no [requested translation](events.md#requested-translations), so preparing a write does not dispatch `translation.requested` for the fields being saved. Member, field and projection checks match the other dataset reads.

## Localize an entity page

A normal CI4 find or paginated query attaches one dataset to the selected entities when the model uses the [model trait](usage.md#model-and-entity-integration).

```php
$articles = model(ArticleModel::class)->orderBy('id', 'DESC')->paginate(20);
$localized = array_map(
    static fn (Article $article): array => $article->toLocalizedArray('de'),
    $articles,
);
```

The find and original reads issue zero translation SELECTs. The first lookup that needs German translations loads every declared field for the selected IDs in batches. Later German reads reuse those rows, including misses. If the target value is missing for a field, the first lookup that needs a fallback locale loads that locale for the same selection. Separate queries have independent datasets, even on the same shared model.

| Selection and access | Translation SELECTs with 500 IDs per batch |
| --- | ---: |
| Any number of originals, no localization | 0 |
| Empty selection | 0 |
| 100 records, German titles and bodies | 1 |
| Those 100 records, German and French | 2 total |
| 100 records without translations, repeated German lookups | 1 |
| 1,200 records, one target locale | 3 |

The counts assume one source identity group, successful reads, no invalidation and no lookup requiring fallback. CI4's original SELECT and pagination count are separate. Translating a result leaves its order and page membership intact. To select matching records by stored text in SQL, use the [translation filters](usage.md#filter-records-by-stored-translations).

## Localize arrays or Builder results

Pass the registered model and its result set explicitly when querying through the Builder or selecting an array or object return type. Use the actual primary-key column and the raw source text columns.

```php
$model = model(ArticleModel::class);
$rows = $model->builder()
    ->select('id, title, body')
    ->orderBy('id', 'DESC')
    ->limit(50)
    ->get()
    ->getResultArray();

$translations = service('translatable');
$dataset = $translations->dataset($model, $rows);
$data = $dataset->localized('de');
```

`dataset()` accepts a list or keyed array of raw rows, `stdClass` rows or CI4 entities, and also accepts a single CI4 entity. Wrap a single raw row or `stdClass` in a one-element array. `localized()` keeps the supplied array keys. For each record, provide all declared fields for a full localized projection and the per-record language column if declared. For a single-field lookup on a partial projection, select the key, that field and the language column. Requesting an omitted column throws `IncompleteProjection`. Using raw rows keeps an omitted column distinguishable from a default value that an entity or model cast may introduce.

For results from multiple models, supply them in output order.

```php
$dataset = service('translatable')->datasetFrom([
    ['model' => $articleModel, 'rows' => $articleRows],
    ['model' => $productModel, 'rows' => $productRows],
]);

$data = $dataset->localized('de');
```

The mixed projection is indexed in selection order. Translations load separately for each source connection and entity key. Repeated IDs in a source group share a lookup when their selected originals agree.

## Refresh a dataset or rebind an entity

Call `preload('de')` when every item in the view will need German and you want to run that read before rendering. Fallback locales still load when a lookup needs them.

After an independent write, `invalidate('de')` clears the German cache entry and loads it on the next lookup. `refresh('de')` rereads it immediately. Omit the locale from `invalidate()` to clear everything or from `refresh()` to reread every locale previously loaded. Invalidating also clears cached misses. Refetch the source results when the original fields or their language have changed. A translation refresh keeps the original source snapshot used for freshness checks.

When a find used `allowCallbacks(false)`, or an entity was cloned or unserialized, fetch the source again or explicitly bind the entity to the correct model and persisted snapshot. `attach()` returns the context to use for refresh or invalidation. Localize an attached entity through its own methods.

```php
$dataset = service('translatable')->attach($model, [$article]);
echo $article->translated('title', 'de');
```

For a long-lived entity selected from a large result, detach it with `detachTranslationContext()` and rebind it on its own to reduce the retained dataset. When implementing your own entity clone hook, call `detachTranslationContext()` in it. For a queued job, pass the source ID and any captured fingerprints, then rebuild the reference and fetch the required source in the worker.
