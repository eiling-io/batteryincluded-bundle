<?php

declare(strict_types=1);

namespace Batteryincluded\BatteryincludedBundle\Demo\Controller;

use Batteryincluded\BatteryincludedBundle\Demo\DemoShop;
use Batteryincluded\BatteryincludedBundle\Suggest\Suggester;
use BatteryIncludedSdk\Availability\AvailabilityResolver;
use BatteryIncludedSdk\I18n\I18nResolver;
use BatteryIncludedSdk\Pdp\PdpService;
use BatteryIncludedSdk\Pdp\PdpStruct;
use BatteryIncludedSdk\Shop\BrowseSearchStruct;
use BatteryIncludedSdk\Shop\BrowseService;
use BatteryIncludedSdk\Suggest\SuggestSearchStruct;
use BatteryIncludedSdk\Suggest\SuggestService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Demo shop of the sdk (`examples` directory) as symfony controller, import `@BatteryincludedBundle/config/routes/demo.yaml`.
 */
class DemoController
{
    public function __construct(
        private readonly DemoShop $demo,
        private readonly BrowseService $browseService,
        private readonly SuggestService $suggestService,
        private readonly Environment $twig,
        private readonly Suggester $suggester,
        private readonly PdpService $pdpService,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->demo->initialize($request);
        $query = mb_trim((string) $request->query->get('q', ''));
        $sort = (string) $request->query->get('sort', '');
        $sort = isset(DemoShop::SORTINGS[$sort]) ? $sort : '';
        $perPage = $request->query->getInt('per_page');
        $perPage = in_array($perPage, DemoShop::PER_PAGE, true) ? $perPage : DemoShop::PER_PAGE[0];
        $page = max(1, $request->query->getInt('page', 1));
        $filters = $this->demo->requestFilters($request);

        $this->demo->setState(['q' => $query, 'f' => $filters, 'sort' => $sort, 'per_page' => $perPage === DemoShop::PER_PAGE[0] ? null : $perPage, 'page' => $page]);

        $searchStruct = new BrowseSearchStruct();
        $searchStruct->setQuery($query);
        $searchStruct->addFilters($filters);
        $searchStruct->setSort($sort);
        $searchStruct->setPerPage($perPage);
        $searchStruct->setPage($page);
        $searchStruct->setLocale($this->demo->getLocale());
        // status, price and stock of the country, the sdk merges them into the hits after the translations
        $searchStruct->setAvailability($this->demo->getAvailability());

        $result = null;
        $error = null;
        try {
            $result = $this->browseService->browse($searchStruct);
        } catch (\Throwable $exception) {
            $error = $exception->getMessage();
        }

        $hits = $result?->getHits() ?? [];
        $facets = $result !== null ? $this->demo->visibleFacets($result->getFacets()) : [];

        // teasers are placed between the products, all other extensions are shown above the result
        $items = array_map(static fn (array $hit) => match ($hit['document']['type'] ?? 'PRODUCT') {
            'BLOG' => ['type' => 'blog', 'id' => (string) ($hit['document']['id'] ?? ''), 'data' => $hit['document']['_BLOG'] ?? []],
            // content pages of the test application (`App\Dto\ContentPageDto`)
            'CONTENT' => ['type' => 'content', 'id' => (string) ($hit['document']['id'] ?? ''), 'data' => $hit['document']['_CONTENT'] ?? []],
            default => ['type' => 'product', 'id' => (string) ($hit['document']['id'] ?? ''), 'data' => $hit['document']['_PRODUCT'] ?? []],
        }, $hits);
        foreach ($result?->getTeaserExtensions() ?? [] as $teaser) {
            $position = max(0, min(count($items), (int) ($teaser->getData()['position'] ?? 1) - 1));
            array_splice($items, $position, 0, [['type' => 'teaser', 'data' => $teaser->getData()]]);
        }

        $html = $this->twig->render('@Batteryincluded/demo/index.html.twig', [
            'demo' => $this->demo,
            'query' => $query,
            'sort' => $sort,
            'perPage' => $perPage,
            'page' => $page,
            'filters' => $filters,
            'searchStruct' => $searchStruct,
            'result' => $result,
            'error' => $error,
            'hits' => $hits,
            'items' => $items,
            'facets' => $facets,
            'facetLabels' => array_map(static fn (array $facet) => $facet['label'], $facets),
            'found' => $result?->getFound() ?? 0,
            'searchTime' => (int) ($result?->getBody()['search_time_ms'] ?? 0),
            'pageTitle' => $query,
            'homeUrl' => $this->demo->url(['q' => null, 'f' => null, 'sort' => null, 'page' => null]),
            // filters are language specific, they are kept only for the current language
            'languageUrls' => array_map(fn (string $code) => $this->demo->url(['lang' => $code, 'f' => $code === $this->demo->getLang() ? $filters : null, 'page' => null]), array_combine(array_keys(DemoShop::LANGUAGES), array_keys(DemoShop::LANGUAGES))),
            'countryUrls' => array_map(fn (string $code) => $this->demo->url(['country' => $code, 'page' => null]), array_combine(array_keys(DemoShop::COUNTRIES), array_keys(DemoShop::COUNTRIES))),
        ]);

        return $this->demo->applyCookies(new Response($html));
    }

    public function detail(Request $request, string $id): Response
    {
        $this->demo->initialize($request);
        $lang = $this->demo->getLang();
        $country = $this->demo->getCountry();
        $id = mb_trim($id);

        // one request delivers the document, the ai texts, the variants and the recommendations
        [$type, $identifier] = preg_match('/^([A-Za-z0-9_]+)-(.+)$/', $id, $matches) === 1 ? [$matches[1], $matches[2]] : ['PRODUCT', $id];
        $struct = (new PdpStruct($identifier, $type))
            ->setLocale($this->demo->getLocale())
            ->setAvailability($this->demo->getAvailability());

        $result = null;
        $error = null;
        try {
            $result = $this->pdpService->load($struct);
            // an unknown id answers with status 404 and renders the "not found" page
            if (!$result->isSuccessful() && $result->getStatusCode() !== 404) {
                $error = sprintf('Status %d: %s', $result->getStatusCode(), mb_substr((string) $result->getErrorMessage(), 0, 500));
            }
        } catch (\Throwable $exception) {
            $error = $exception->getMessage();
        }

        $rawDocument = $result?->getRawDocument() ?: null;
        $document = $result?->getDocument() ?: null;
        $type = (string) ($document['type'] ?? '');
        $payloadKey = '_' . $type;
        $data = $document[$payloadKey] ?? [];

        // fields delivered by the gateway in `_<TYPE>_i18n` for the requested locale, all others are the default values
        $translations = $rawDocument[I18nResolver::getKey($type)] ?? [];
        $translatedFields = is_array($translations) ? array_keys(I18nResolver::resolveDocument([$payloadKey => [], I18nResolver::getKey($type) => $translations], $lang)[$payloadKey]) : [];

        // fields delivered in `_<TYPE>_availability` for the requested country, they overwrite translations and default values
        $availabilities = $rawDocument[AvailabilityResolver::getKey($type)] ?? [];
        $availabilityFields = is_array($availabilities) ? array_keys(AvailabilityResolver::resolveDocument([$payloadKey => [], AvailabilityResolver::getKey($type) => $availabilities], $country)[$payloadKey]) : [];

        // categories link to the search, filtered with the translated categories if the document has some
        $categoryField = in_array('categories', $translatedFields, true) ? I18nResolver::getKey('PRODUCT') . '.categories' : '_PRODUCT.categories';
        $properties = array_merge(...array_values(array_filter((array) ($data['properties'] ?? []), 'is_array')) ?: [[]]);

        $facetLabels = $properties === [] ? [] : $this->facetLabels($struct->getDocumentId());
        $propertyLabels = [];
        foreach (array_keys($properties) as $name) {
            $propertyLabels[$name] = $facetLabels[I18nResolver::getKey('PRODUCT') . '.properties.' . $name] ?? $facetLabels['_PRODUCT.properties.' . $name] ?? $name;
        }

        // every field of the document with its source: availability of the country, translation or default value
        $fields = [];
        foreach ($this->demo->flattenData($data) as $field => $value) {
            $root = explode('.', $field)[0];
            $fields[$payloadKey . '.' . $field] = [
                'value' => is_array($value) ? implode(', ', $value) : (is_bool($value) ? var_export($value, true) : $value),
                'source' => in_array($root, $availabilityFields, true) ? 'availability' : (in_array($root, $translatedFields, true) ? 'translation' : 'default'),
            ];
        }

        // back to the search the visitor came from, otherwise to the start page
        $homeUrl = $this->demo->url();
        $referer = (string) $request->headers->get('referer', '');
        $backUrl = parse_url($referer, PHP_URL_HOST) === $request->getHost() && parse_url($referer, PHP_URL_PATH) === parse_url($homeUrl, PHP_URL_PATH)
            ? $referer
            : $homeUrl;

        $html = $this->twig->render('@Batteryincluded/demo/detail.html.twig', [
            'demo' => $this->demo,
            'id' => $id,
            'query' => '',
            'struct' => $struct,
            'result' => $result,
            'error' => $error,
            'rawDocument' => $rawDocument,
            'document' => $document,
            'catcher' => $result?->getCatcher(),
            'pick' => $result?->getPick(),
            'variants' => $result?->getVariants() ?? [],
            'recommendations' => array_filter($result?->getRecommendations() ?? []),
            'type' => $type,
            'data' => $data,
            'fields' => $fields,
            'availabilityFields' => $availabilityFields,
            'categoryField' => $categoryField,
            'properties' => $properties,
            'propertyLabels' => $propertyLabels,
            'backUrl' => $backUrl,
            'pageTitle' => (string) ($data['name'] ?? $data['title'] ?? $id),
            'homeUrl' => $homeUrl,
            'languageUrls' => array_map(fn (string $code) => $this->demo->detailUrl($id, $code), array_combine(array_keys(DemoShop::LANGUAGES), array_keys(DemoShop::LANGUAGES))),
            'countryUrls' => array_map(fn (string $code) => $this->demo->detailUrl($id, country: $code), array_combine(array_keys(DemoShop::COUNTRIES), array_keys(DemoShop::COUNTRIES))),
        ]);

        return $this->demo->applyCookies(new Response($html));
    }

    /**
     * Labels of the properties are translated in the backend and delivered with the facets of a search only, the pdp
     * endpoint has no labels.
     *
     * @return array<string, string> field => label
     */
    private function facetLabels(string $id): array
    {
        $searchStruct = new BrowseSearchStruct();
        $searchStruct->addFilter('id', $id);
        $searchStruct->setPerPage(1);
        $searchStruct->setLocale($this->demo->getLocale());
        $searchStruct->setAvailability($this->demo->getAvailability());

        $labels = [];
        try {
            foreach ($this->browseService->browse($searchStruct)->getFacets() as $facet) {
                $labels[$facet->getFieldName()] = $facet->getFieldLabel();
            }
        } catch (\Throwable) {
            // the names of the properties are shown instead
        }

        return $labels;
    }

    private const SUGGEST_ICONS = ['BLOG' => 'bi-journal-text', 'CONTENT' => 'bi-file-earmark-text'];

    /**
     * Suggestions of the Suggester (grouped by type, see the suggest configuration) with links to the detail pages,
     * prices of the country and translated group labels.
     */
    public function suggest(Request $request): JsonResponse
    {
        $this->demo->initialize($request);

        $query = mb_trim((string) $request->query->get('q', ''));
        if (mb_strlen($query) < 2) {
            return new JsonResponse(['completions' => [], 'groups' => [], 'found' => 0]);
        }

        $searchStruct = new SuggestSearchStruct();
        $searchStruct->setQuery($query);
        $searchStruct->setLocale($this->demo->getLocale());
        // selects the prices of the country and keeps it in the links to the detail page
        $searchStruct->setAvailability($this->demo->getAvailability());

        try {
            $response = $this->suggestService->suggestWithFilter($searchStruct);
        } catch (\Throwable $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        // without a document id under Suggest in the portal the title is searched within the type
        $url = fn (string $id, string $type, array $data) => $id !== ''
            ? $this->demo->detailUrl($id)
            : $this->demo->url(['q' => strip_tags((string) ($data['name'] ?? $data['title'] ?? '')), 'f' => ['type' => [$type]], 'sort' => null, 'page' => null]);
        $result = $this->suggester->build($response, $query, $this->demo->getLocale(), $this->demo->getAvailability(), url: $url);

        $groups = array_map(fn (array $group) => [
            'type' => $group['type'],
            'label' => $this->demo->facetValueLabel('type', $group['type']),
            'items' => array_map(fn (array $item) => [
                'html' => $item['html'],
                'image' => $item['image'],
                'icon' => self::SUGGEST_ICONS[$item['type']] ?? 'bi-file-earmark',
                'url' => $item['url'],
                'text' => $item['text'],
                'price' => $item['price'] !== null ? $this->demo->formatPrice($item['price']) : '',
                'stock' => $item['type'] === 'PRODUCT' && ($item['active'] !== null || $item['instock'] !== null) ? $this->demo->stockStatus($item['data']) : null,
            ], $group['items']),
        ], $result['groups']);

        $jsonResponse = new JsonResponse(['completions' => $result['completions'], 'groups' => $groups, 'found' => $result['found']]);
        $jsonResponse->setEncodingOptions($jsonResponse->getEncodingOptions() | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->demo->applyCookies($jsonResponse);
    }
}
