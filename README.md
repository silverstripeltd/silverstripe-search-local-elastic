# Silverstripe Search — Local Elasticsearch adaptor

Runs the [Silverstripe Search](https://github.com/silverstripeltd) (Bifröst) stack —
`silverstripe-forager-bifrost` + `silverstripe-discoverer-bifrost` — against a **local
Elasticsearch** for automated tests and local development, **without changing any
application code** and **without a hosted Bifröst engine**.

> ⚠️ **Test / CI / local-dev only.** This module must not be enabled in production. It
> is deliberately shipped as a `require-dev` dependency and is additionally gated behind
> an environment variable (below), so it stays completely inert unless explicitly turned
> on.

## How it works

Bifröst is a hosted service with no self-hostable image, so integration tests can't reach
a real engine. Instead of re-implementing the forager/discoverer adaptors, this module
replaces a **single seam** — the PSR-18 HTTP client the Bifröst SDK
(`silverstripe/silverstripe-search-client-php`) sends requests through.

```
app → forager/discoverer (Bifrost, unchanged) → Bifröst SDK → [ ElasticTranslatingHttpClient ] → Elasticsearch
```

`ElasticTranslatingHttpClient` (a `Psr\Http\Client\ClientInterface`) receives each
fully-formed Bifröst request (e.g. `POST /api/v1/{engine}/search`), `RequestRoute` resolves
it to an `Operation`, and a per-operation `EndpointTranslator` rewrites the payload to the
equivalent Elasticsearch call and maps the ES response back into the exact JSON the Bifröst
SDK expects to deserialise. Every operation is covered: engines, schema, settings, documents
(bulk/mget/list), search (query + `all/any/none` filters + facets + pagination + sort),
query-suggestion, spelling-suggestion and synonyms.

## Installation

This module is not on Packagist, so add its Git (VCS) repository to the consuming project's
`composer.json`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/silverstripeltd/silverstripe-search-local-elastic.git"
        }
    ]
}
```

```bash
composer require --dev silverstripeltd/silverstripe-search-local-elastic:dev-main
```

## Enabling

The layer is off until `SEARCH_ELASTIC_ENABLED` is set. When it is, the module rebuilds the
two Bifröst SDK clients to use its translating transport. It **reuses the existing Bifröst
env vars** rather than introducing new connection vars:

```dotenv
SEARCH_ELASTIC_ENABLED=1
BIFROST_ENDPOINT="http://localhost:9200"   # the local Elasticsearch
BIFROST_ENGINE_PREFIX="local"              # engine/index name = <prefix>-<index suffix>
BIFROST_QUERY_API_KEY="local-elastic"      # required non-empty by the Bifröst factory; ignored here
BIFROST_MANAGEMENT_API_KEY="local-elastic" # required non-empty by the Bifröst factory; ignored here
```

`BIFROST_ENDPOINT` is repointed at the local ES; the API keys only need to be non-empty
(the Bifröst client factory throws on empty) — their values are ignored because ES security
is disabled locally.

## Running Elasticsearch locally

```bash
docker run -d --name es -p 9200:9200 \
  -e discovery.type=single-node \
  -e xpack.security.enabled=false \
  -e "ES_JAVA_OPTS=-Xms512m -Xmx1g" \
  docker.elastic.co/elasticsearch/elasticsearch:8.13.0
```

Then create the schema and index content through the normal Forager tasks:

```bash
vendor/bin/sake tasks:SearchConfigure --flush   # creates the ES index + mapping
vendor/bin/sake tasks:ProcessJobQueueTask
vendor/bin/sake tasks:SearchReindex             # indexes content
vendor/bin/sake tasks:ProcessJobQueueTask
```

## CI

The project's CircleCI integration job runs a single `elasticsearch:8.13.0` container
(security off), sets the env vars above, then runs `SearchConfigure` → `SearchReindex`
before the end-to-end tests — no hosted engine, no API-key harvesting.

## Field mapping

`SchemaMapper` turns each Forager index field into an ES mapping:

| Forager field type | Elasticsearch mapping |
| --- | --- |
| `date` | `date` |
| `number` | `double` |
| `geolocation` | `geo_point` |
| fields listed in `keyword_fields` (empty by default; configure per project) | `keyword` — stored and matched as-is, with no full-text analysis |
| everything else (text) | `text` + `keyword`, `suggest` (`search_as_you_type`), `trigram` (shingle) sub-fields |

`SearchConfigure` against an existing index also updates its analysis settings when they differ
from the module's, closing and reopening the index to do so. Documents already indexed keep their
old tokens until `SearchReindex` runs.

A document write to a configured index that does not exist yet, such as content published before the
first `SearchConfigure`, creates the index from this mapping first. Otherwise ES would create it with
field types guessed from the document, which a later `SearchConfigure` cannot change.

Exact-match filters, sorts and value facets on a text field use its `keyword` sub-field, so a
filter such as `Criterion::EQUAL` against `"Bay of Plenty"` matches the whole stored value
while the field stays searchable as full text.

The `keyword` sub-field holds values of up to 256 characters. A longer value stays searchable as
full text, but drops out of value facets, exact-match filters and sorts. To keep longer values, raise
the limit:

```yaml
SilverStripe\SearchLocalElastic\Support\SchemaMapper:
  keyword_ignore_above: 8100
```

Keep it at 8100 or below. A value made of multi-byte characters can otherwise pass Lucene's
32,766-byte limit on a single term, and fail to index.

Boolean document values, such as a `Boolean` database field, are stored as `1` or `0`, as hosted
Bifröst stores them, including booleans inside list values. Filter them on `'1'` or `'0'`: a filter
on `'true'` matches nothing, locally as against Bifröst, and the raw value in results is `1` or `0`.

Nothing about the consuming project's schema is hardcoded. To make an identity/exact-match
field (e.g. a tenancy or isolation field) map as `keyword`, configure it in the project:

```yaml
SilverStripe\SearchLocalElastic\Support\SchemaMapper:
  keyword_fields:
    - my_identity_field
```

## Boosts

Query-time `boosts` on a search request are translated to an ES `function_score` query
wrapping the normal query, with `score_mode` and `boost_mode` both `sum`: a matching value
boost adds its `factor` to the document's relevance score, and a proximity boost adds up to its
`factor`, scaled by the decay.

| Boost type | Elasticsearch function |
| --- | --- |
| `value` | a `terms` filter with `weight` set to the factor. Values match the exact-match form of the field (the `keyword` sub-field for text fields, as in filters) |
| `proximity` | a `gauss`, `exp` or `linear` decay (for `gaussian`, `exponential` or `linear`) on the field as given, with `origin` set to the centre, a `scale` and `weight` set to the factor. An `exists` filter limits it to documents with a value in the field, since ES would otherwise score a document without one as if it sat on the centre |

Several boosts on one field become separate functions. A request with no boosts (absent, `{}`
or empty lists) produces exactly the query it did before.

The functions always end with a `script_score` function returning `0`. ES scores a document that
matches no function as 1, so without it a document missed by every value boost would gain 1, and
a value boost would lead by its factor minus 1. A factor of 0 is a no-op, because ES ignores a
function weighted 0.

Hosted Bifröst sends no `scale`, but ES decay functions need one, so the module resolves it in
this order, first match wins:

1. `proximity_scales.<field>`: project config for one field.
2. `proximity_scale_defaults.<type>`: project config for a field type (`number`, `date`, `geolocation`).
3. The built-in scale:

| Field type | Built-in scale |
| --- | --- |
| `number` | half the absolute centre, truncated to an integer, minimum `1` |
| `date` | `30d` |
| `geolocation` | `10km` |

Both settings are optional and empty by default. The module is a `require-dev` dependency, so
guard them so they are ignored where it is not installed:

```yaml
---
Only:
  classexists: SilverStripe\SearchLocalElastic\Support\SchemaMapper
---
SilverStripe\SearchLocalElastic\Support\SchemaMapper:
  proximity_scales:
    popularity: 10000
    location: 2.5km
  proximity_scale_defaults:
    date: 14d
```

- Configured scales are sent to ES as given and are not checked; ES rejects a malformed one.
- A malformed boost throws, so the search fails like an ES 400 rather than being silently
  ignored. For example: an unknown `type`, a non-numeric `factor` or one outside 0 to 10, a
  value boost with no `value` or on a geolocation field, a proximity boost with no `center` or an
  unknown `function`, a proximity boost on a text, unconfigured or `keyword_fields` field, or a
  non-numeric `center` on a number field.
- `operation` is ignored, as it is by Bifröst.
- Proximity boost fields must be defined in the index configuration, because the scale depends
  on the field type.

Two things to watch when relying on boost ordering:

- A proximity boost used as a tie-breaker adds at most its factor. Value-boost tiers closer
  together than that factor can reorder.
- A decay that has fallen to near zero adds nothing, so documents beyond that distance tie and
  come back in a fixed order. With `gaussian` that is about 5 scales from the centre; under the
  built-in number rule that is any document more than about 2.5 times the centre away, which
  with a centre low in the range ties much of the range. `linear` reaches zero at twice the
  scale. A project that relies on proximity to reshuffle or order every document should set
  `proximity_scales` for the field so the whole range sits within about 4 scales of any centre
  (for a 0 to 100000 field, a scale of 25000 or more).

## Limitations

- Relevance/ranking will not byte-match hosted Bifröst; this targets functional fidelity
  for tests, not production search quality. Absolute scores differ from hosted Bifröst; only
  the relative order boosts produce is targeted.
- Stored engine boosts (`/{engine}/field/{field}/boosts`) are not supported; only boosts sent
  on the search request are.
- Synonyms: CRUD is translated to the ES `_synonyms` API. Making synonyms actually affect
  search additionally requires wiring the index's search analyzer to the set
  (`synonym_graph` filter + `_reload_search_analyzers`), which is out of scope here.

## Tests

```bash
vendor/bin/phpunit vendor/silverstripeltd/silverstripe-search-local-elastic/tests
```

Every test drives the **real** Bifröst SDK through the translators against a mocked ES,
asserting both the ES request emitted and that the SDK deserialises the translated response.
