# Search configuration presets

MediaWiki 1.43 / PHP 8.4. The preset is resolved during registration; no request-time search, socket or database work is introduced.

For the existing FR and EN Wikidebates wikis, **after verifying the new release and complete coverage of the existing CirrusSearch indexes**, the intended configuration is:

```php
$wgWikidebatesSemanticSearchSocket = '/home/users/webmaster/wikidebates-semantic/run/search.sock';
$wgWikidebatesNativeSearchMode = 'full';

$wgNamespacesToBeSearchedDefault[102] = false;
$wgNamespacesToBeSearchedDefault[108] = false;
```

The two MediaWiki namespace settings are independent site policy; do not silently override them in the extension. Keep the default search engine CirrusSearch. The typed alternative is appended only when indexing is enabled, CirrusSearch is loaded and is the default backend, and the alternative is not already present.

| Preset | Grouped completion and results, both semantic enrichments, V2 | Type index | Public filters |
| --- | --- | --- | --- |
| native (default) | off | off | off |
| hybrid | on | off | off |
| indexing | on | on | off |
| full | on | on | on |

An unrecognized mode falls back to native defaults. The semantic service still needs a configured socket; no service or index migration is performed by choosing a preset. With no available semantic client, existing lexical fallback behavior is preserved. The type index and filters remain distinct: prepare mappings before indexing and audit complete coverage before full. Do not select full on an unprepared index.

The seven previous switches remain accepted as explicit overrides (including false). An omitted or null switch inherits its preset. Thus existing configurations behave the same after deployment, and removing legacy assignments is a separate manual step. Remove the manual typed alternative only after automatic registration is verified. For filter rollback on an already migrated index, use indexing; for a hybrid-only rollback that preserves native type indexing and filters, explicitly disable grouped completion and grouped results while keeping full. Do not set native on a migrated index as a routine presentation rollback, because it stops maintaining the type field. Diagnostic V1 code and explicit overrides remain available for controlled regression studies, not required production settings.

The default mode never automatically enables an index migration, even if a socket is already configured for another feature. No automatic server deployment, reindex or purge.
