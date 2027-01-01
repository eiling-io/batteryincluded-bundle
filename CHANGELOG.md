# Changelog

All notable changes of the bundle. Changes up to 0.0.2 are listed in the git history only.

## 1.0.0-RC1

Needs batteryincluded/batteryincluded-php-sdk `^1.0@RC`. Composer ignores the stability of indirect dependencies,
require both packages: `composer require "batteryincluded/batteryincluded-bundle:^1.0@RC"
"batteryincluded/batteryincluded-php-sdk:^1.0@RC"`.

### Breaking

- `bi_recommendations()` returns the documents with the translations and the availability of the request merged into
  `_<TYPE>`, like `bi_search()`. Templates that read `_PRODUCT_i18n` themselves have to use `_PRODUCT` instead. The
  options `locale` and `availability` override the values of the request.
- `bi_recommendations()` and `bi_highlights()` always send the locale (`v[locale]`), cached responses are stored per
  locale.
- `SymfonyHttpClient` throws the `NetworkException` of the SDK instead of a `RuntimeException`. It still extends
  `RuntimeException`.
- `ApiException` extends the `BatteryIncludedException` of the SDK, its message contains the message of the API instead
  of the raw response.
- Demo shop: `DemoShop::visibleFacets()` takes only the facets, `DemoShop::categoryField()` is removed.
- The bundle sets the `User-Agent` of every api call: the one of the visitor in a web request, otherwise the SDK and
  PHP version. `ApiClient::setUserAgent()` has no effect on the clients of the bundle, `forward_user_agent: false`
  never sends the one of the visitor.
- The cache key of `batteryincluded.cache` contains the url and the API key instead of all headers. Existing entries
  are not found any more and expire.
- Demo shop: the detail page is loaded with the `PdpService`, the template gets `struct`, `rawDocument`, `catcher`,
  `pick`, `variants` and `recommendations` instead of `searchStruct` and `rawHit`, `DemoController` needs the
  `PdpService`.
- The classes of `BatteryIncludedSdk\Portal\` are only registered as services with `batteryincluded.portal`.
- Removed by the SDK: `SuggestService::suggest()` (use `suggestWithFilter()`), `ProductBaseDto::setId()`/`getId()` and
  `BlogBaseDto::setId()`/`getId()` (the document is identified by the identifier of the constructor), the second
  argument of `ApiClient::getJson()`.

### Added

- `batteryincluded.curl.timeout` (10 s) and `curl.connect_timeout` (5 s) for the requests with curl. Imports, updates
  and deletes have no limit.
- `bi_highlights()` accepts the option `locale`.
- Product detail page: the `PdpService` of the SDK is registered per collection (`PdpService $chPdpService`), the Twig
  function `bi_pdp()` returns the document, the AI texts, the variants and the recommendations of one request. The
  `InMemoryApi` answers `/documents/pdp`, the demo shop shows AI texts, variants and recommendations on the detail page.
- `batteryincluded.forward_user_agent` (true): the api calls of a web request carry the `User-Agent` of the visitor of
  the main request, read from the request stack instead of `$_SERVER`, so it is correct with FrankenPHP, RoadRunner
  and Swoole. The profiler shows the header that is sent.
- Experimental, not covered by semantic versioning like the namespace of the SDK: `batteryincluded.portal` registers
  the `PortalClient` and the services of the portal API (`SchemaService`, `ConfigService`, `SynonymService`,
  `ExtensionService`, `OverruleService`, `ApiKeyService`, `CustomerService`) per collection. The bundle logs in with
  the portal user, keeps the token in a cache pool (`portal.token_cache`) and logs in again on status 401. The calls
  are logged, but not shown in the profiler.

### Changed

- `bi:export`, `bi:sync`, `bi:delete` and `bi:diff` handle every exception of the SDK. A network error stops a full
  import before the commit, the collection stays unchanged.
- The dry run of `bi:export` encodes the documents like the export and reports a document that cannot be encoded
  (e.g. a price of `NAN`) with its id. Invalid UTF-8 is replaced instead of failing.
- `SyncDocumentsHandler` does not retry documents that cannot be encoded.
- The demo shop leaves the choice of the category facet and the facets of other languages to the SDK.

### Fixed

- With the SDK 1.0 every browser got its own cache entries, the `User-Agent` of the visitor was part of the cache key.

- `bi:search` fails with the message of the API on an error status instead of printing an empty result.
