---
title: Search in controllers
nav_order: 8
---

# Search in controllers
{: .no_toc }

1. TOC
{:toc}

## Search struct arguments

A controller argument of the type `BrowseSearchStruct` or `SuggestSearchStruct` is filled from the request. Pass it to
the service of the SDK:

```php
use BatteryIncludedSdk\Shop\BrowseSearchStruct;
use BatteryIncludedSdk\Shop\BrowseService;

#[Route('/search')]
public function search(BrowseSearchStruct $searchStruct, BrowseService $browseService): Response
{
    return $this->render('search.html.twig', [
        'searchStruct' => $searchStruct,
        'result' => $browseService->browse($searchStruct),
    ]);
}
```

| Query parameter | Struct | Example |
|---|---|---|
| `q` | Query, trimmed | `?q=laptop` |
| `f[<field>][]` | Filter values, empty values removed | `?f[type][]=PRODUCT&f[_PRODUCT.manufacturer][]=Acme` |
| `f[<field>][from]`, `f[<field>][till]` | Range filter, one bound is enough | `?f[_PRODUCT.price][from]=100` |
| `sort` | Sorting | `?sort=_PRODUCT.price:asc` |
| `page` | Page, at least 1 (browse only) | `?page=2` |
| `per_page` | Hits per page, limited to `max_per_page` (browse only) | `?per_page=48` |

The locale is the one of the request (`$request->getLocale()`), the availability comes from the
[request attribute](#availability). Invalid values like `per_page=abc` are ignored instead of answering with 400.

## MapSearchStruct

Fine-tune an argument with the optional attribute:

```php
use Batteryincluded\BatteryincludedBundle\Http\Attribute\MapSearchStruct;

public function sale(
    #[MapSearchStruct(perPage: 12, maxPerPage: 48, sortings: ['', '_PRODUCT.price:asc', '_PRODUCT.price:desc'], presetId: 'sale')]
    BrowseSearchStruct $searchStruct,
): Response
```

| Option | Default | Meaning |
|---|---|---|
| `perPage` | `search.per_page` (24) | Hits per page without `per_page` |
| `maxPerPage` | `search.max_per_page` (100) | Upper limit of `per_page` |
| `sortings` | all | Allowed values of `sort`, others are ignored |
| `locale` | locale of the request | Fixed locale |
| `availability` | request attribute | Fixed availability scope |
| `presetId` | – | Preset of the search |

Build a `SuggestSearchStruct` the same way for search-as-you-type endpoints, it takes `q`, `f`, locale and
availability.

## Availability

Prices and stock of a country or sales channel are selected with the availability scope (see
[Availability in the SDK](https://eiling-io.github.io/batteryincluded-php-sdk/availability)). Configure where it comes
from:

```yaml
batteryincluded:
    availability:
        hosts:
            'shop.ch': ch
            '*.shop.at': at        # all subdomains
        locales:
            de_CH: ch              # first the full locale (de_CH, de-CH) …
            de: de                 # … then the language
        default: de
```

The `AvailabilityListener` runs on `kernel.request` after the locale was set (priority 15) and stores the first match
in the request attribute `_batteryincluded_availability`: host, locale, language, default. An attribute that is set
already wins, so set it in your own listener with a higher priority to use another source, e.g. the sales channel
of the session:

```php
#[AsEventListener(event: KernelEvents::REQUEST, priority: 20)]
public function onRequest(RequestEvent $event): void
{
    $event->getRequest()->attributes->set(SearchStructValueResolver::AVAILABILITY_ATTRIBUTE, $this->channel->getCountry());
}
```

Outside of controllers `RequestAvailabilityResolver::resolve($request)` returns the scope.

## Product detail page

`PdpService` of the SDK loads everything a product detail page needs with one request: the document, the AI texts,
the variants of the product group and the recommendations. It is registered for every collection
(`PdpService $chPdpService`):

```php
use Batteryincluded\BatteryincludedBundle\Http\RequestAvailabilityResolver;
use BatteryIncludedSdk\Pdp\PdpService;
use BatteryIncludedSdk\Pdp\PdpStruct;

#[Route('/product/{id}')]
public function product(string $id, Request $request, PdpService $pdpService, RequestAvailabilityResolver $availability): Response
{
    $struct = (new PdpStruct($id))                      // identifier of the product, PRODUCT- is added
        ->setLocale($request->getLocale())
        ->setAvailability($availability->resolve($request))
        ->setInclude([PdpStruct::INCLUDE_VARIANTS]);    // recommendations later, they take most of the time

    $pdp = $pdpService->load($struct);
    if ($pdp->getDocument() === []) {
        throw $this->createNotFoundException();         // unknown id, status 404 of the api
    }

    return $this->render('product.html.twig', [
        'product' => $pdp->getDocument()['_PRODUCT'],
        'catcher' => $pdp->getCatcher(),                // AI generated selling phrase or null
        'pick' => $pdp->getPick(),                      // ['name' => 'bestseller', 'category' => ...] or null
        'variants' => $pdp->getVariants(),
    ]);
}
```

In templates [`bi_pdp()`](frontend#twig-functions) does the same. BatteryIncluded generates the AI texts per
collection, ask BatteryIncluded to activate them, until then `getCatcher()` and `getPick()` return `null`. The
response is not cached by default, it contains prices and stock. See the
[documentation of the SDK](https://sdk.batteryincluded.eiling.io/product-detail-page.html) for all options.

## Several collections

Inject the service of another [collection](configuration#several-collections) by its argument name, the struct stays
the same:

```php
public function search(BrowseSearchStruct $searchStruct, BrowseService $chBrowseService): Response
```

## Filters in your own code

`RequestFilterParser::parse($request)` returns the filters of a request in the format of `addFilters()`, the demo shop
uses it as well.
