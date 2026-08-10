<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Support;

/**
 * Maps a Bifröst engine name (already environmentised by the module as
 * `<prefix>-<suffix>`) to an Elasticsearch index name. ES requires lowercase
 * index names, which Bifröst engine names already satisfy in practice.
 */
final class IndexNaming
{

    public static function toIndex(string $engine): string
    {
        return strtolower(trim($engine));
    }

}
