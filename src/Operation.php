<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic;

/**
 * The set of Bifröst (Silverstripe Search) API operations that the local
 * Elasticsearch translation layer recognises. A {@see RequestRoute} resolves an
 * incoming PSR-7 request to one of these so a translator can claim it.
 */
enum Operation
{

    case EnginesCreate;
    case SchemaGet;
    case SchemaUpdate;
    case SettingsGet;
    case SettingsUpdate;
    case DocumentsAdd;
    case DocumentsPatch;
    case DocumentsDelete;
    case DocumentsGet;
    case DocumentsList;
    case Search;
    case QuerySuggestion;
    case SpellingSuggestion;
    case SynonymsList;
    case SynonymsCreate;
    case SynonymGet;
    case SynonymUpdate;
    case SynonymDelete;
    case Unknown;

}
