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

This is a **private** module distributed over a Git (VCS) Composer repository. Add the
repository to the consuming project's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "git@github.com:satrun77/silverstripe-search-local-elastic.git"
        }
    ]
}
```

```bash
composer require --dev silverstripeltd/silverstripe-search-local-elastic:dev-main
```

Because the repository is private, any environment that runs `composer install` (CI, other
developers) needs Git access to it — an SSH deploy/user key or a GitHub token — the same as
any other private Composer dependency in the project.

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

Exact-match filters, sorts and value facets on a text field use its `keyword` sub-field, so a
filter such as `Criterion::EQUAL` against `"Bay of Plenty"` matches the whole stored value
while the field stays searchable as full text.

Nothing about the consuming project's schema is hardcoded. To make an identity/exact-match
field (e.g. a tenancy or isolation field) map as `keyword`, configure it in the project:

```yaml
SilverStripe\SearchLocalElastic\Support\SchemaMapper:
  keyword_fields:
    - my_identity_field
```

## Limitations

- Relevance/ranking will not byte-match hosted Bifröst; this targets functional fidelity
  for tests, not production search quality.
- Synonyms: CRUD is translated to the ES `_synonyms` API. Making synonyms actually affect
  search additionally requires wiring the index's search analyzer to the set
  (`synonym_graph` filter + `_reload_search_analyzers`), which is out of scope here.

## Tests

```bash
vendor/bin/phpunit vendor/silverstripeltd/silverstripe-search-local-elastic/tests
```

Every test drives the **real** Bifröst SDK through the translators against a mocked ES,
asserting both the ES request emitted and that the SDK deserialises the translated response.
