---
title: Portal API
nav_order: 9.5
---

# Portal API
{: .no_toc }

Configure a collection by code: schema, filters, suggest fields, relevance, synonyms, redirects and more, everything
the [BatteryIncluded portal](https://portal.batteryincluded.io) offers.

1. TOC
{:toc}

{: .warning }
Experimental. The SDK excludes `BatteryIncludedSdk\Portal\` from semantic versioning, its classes follow the portal
API and can change in a minor version. The same applies to `batteryincluded.portal` and the services below.

## Configuration

The portal API does not accept the API key of the collection, it expects the login of a **portal user**. Create a
dedicated user with a password for the integration (the login is rejected for users with a passkey) and enable the
portal API:

```yaml
# config/packages/batteryincluded.yaml
batteryincluded:
    portal:
        enabled: true
        email: '%env(BATTERYINCLUDED_PORTAL_EMAIL)%'         # default
        password: '%env(BATTERYINCLUDED_PORTAL_PASSWORD)%'   # default
        base_url: 'https://api.batteryincluded.io/portal/v1/'
        write_timeout: 120       # seconds, a schema update indexes all documents again
        token_cache: cache.app   # pool which keeps the token, null logs in once per process
```

{: .warning }
The portal user can change and delete the whole configuration of its collections. Keep the password in the secrets of
the server and use the portal API in commands and deployments only, never in code which runs for shop visitors.

## Services

With `portal.enabled` the bundle registers the `PortalClient` and the services of the SDK for every
[collection](configuration#several-collections):

| Service | Purpose |
|---|---|
| `Portal\SchemaService` | Fields of the collection: filterable, sortable, language, label, unit; setup checklist |
| `Portal\ConfigService` | Filters, suggest, searched fields, ranking, variants, response fields, variables |
| `Portal\SynonymService` | Synonyms and AI synonym suggestions |
| `Portal\ExtensionService` | Redirects, promotions, teasers, codes and overrules |
| `Portal\OverruleService` | Overrules, with import and deletion of all entries |
| `Portal\ApiKeyService` | Scoped API keys |
| `Portal\CustomerService` | Customers and collections of the portal user |
| `Portal\PortalClient` | Client of the services, for endpoints the services do not cover |

```php
use BatteryIncludedSdk\Portal\Dto\SchemaFieldDto;
use BatteryIncludedSdk\Portal\SchemaService;
use BatteryIncludedSdk\Portal\SynonymService;

class SetupCollectionCommand extends Command
{
    public function __construct(
        private readonly SchemaService $schemaService,        // default collection
        private readonly SynonymService $chSynonymService,    // collection "ch"
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $response = $this->schemaService->updateFields([
            (new SchemaFieldDto('_PRODUCT.price'))->setFacet(true)->setSort(true)->setLabel('Price')->setUnit('€'),
        ]);

        return $response->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }
}
```

`CollectionRegistry::get('ch', SchemaService::class)` returns the service of a collection by its name. The
[documentation of the SDK](https://sdk.batteryincluded.eiling.io/portal-api.html) describes every service and DTO.

## Login and token

You do not call `login()`. The bundle logs in before the first call, keeps the token (valid for 8 hours) for 7 hours
in the `token_cache` pool and logs in again once the API answers with status 401. All collections share the login. A
rejected login throws an `ApiException`, the password is masked in its message.

| Topic | Behaviour |
|---|---|
| Transport | curl or the Symfony client of `http_client`, changes use `portal.write_timeout` |
| Logging | Like the other calls in the `batteryincluded` channel, without headers and request bodies |
| Profiler | Not shown, the calls carry the password and the token |
| Cache | Never cached |
| Own token | A `PortalClient` with `setToken()` or an own `login()` is sent unchanged |

{: .note }
The token in the cache pool gives access to the portal API until it expires. Use a pool which is not shared with
other applications, or `token_cache: ~` for one login per process.

## Tests

With [`in_memory_api`](testing) the portal services talk to the `InMemoryApi` without a login. It does not know the
endpoints of the portal API and answers with status 404, queue the responses your code expects:

```php
$api = self::getContainer()->get(InMemoryApi::class);
$api->queueResponse(200, [['id' => 'tv', 'synonyms' => ['tv', 'television']]]);

// ... call your code, then inspect $api->getRequests()
```
