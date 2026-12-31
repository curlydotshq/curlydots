<?php

namespace App\Modules\Projects\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Projects\Data\LanguageCatalogEntryData;
use App\Modules\Projects\Data\LanguageCatalogIndexResponseData;
use App\Modules\Projects\Services\LanguageCatalogService;
use Illuminate\Http\Request;

class ApiLanguageCatalogController extends Controller
{
    private const SEARCH_RESULTS_LIMIT = 20;

    public function index(Request $request, LanguageCatalogService $languageCatalogService): LanguageCatalogIndexResponseData
    {
        $searchQuery = $request->query('search');
        $search = is_string($searchQuery) ? trim($searchQuery) : '';

        $entries = $search === ''
            ? $languageCatalogService->commonEntries()
            : $languageCatalogService->searchEntries($search, self::SEARCH_RESULTS_LIMIT);

        $entries = array_map(
            static fn (array $entry): LanguageCatalogEntryData => new LanguageCatalogEntryData(
                tag: $entry['tag'],
                name: $entry['name'],
                descriptions: $entry['descriptions'],
                search_text: $entry['search_text'],
            ),
            $entries,
        );

        return new LanguageCatalogIndexResponseData(data: $entries);
    }
}
