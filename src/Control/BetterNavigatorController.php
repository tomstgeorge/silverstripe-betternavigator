<?php

namespace JonoM\BetterNavigator\Control;

use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Controllers\ModelAsController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;

/**
 * Serves the navigator for statically published pages, and regenerates their cache, at a fixed route:
 *
 *   _betternavigator/{PageID}                    navigator for the current viewer (JSON, or 204)
 *   _betternavigator/{PageID}/regeneratecache    rebuild the page's static cache file
 *
 * A fixed route rather than an action on the page's own controller, because a page controller with a
 * catch-all URL handler (e.g. '$Slug!' => 'show') would take "betternavigator" as a slug.
 */
class BetterNavigatorController extends Controller
{
    private static $url_segment = '_betternavigator';

    private static $url_handlers = [
        '$ID!/regeneratecache' => 'regeneratecache',
        '$ID!' => 'index',
    ];

    private static $allowed_actions = [
        'index',
        'regeneratecache',
    ];

    public function index(HTTPRequest $request)
    {
        $controller = $this->pageController($request);
        if (!$controller) {
            $response = HTTPResponse::create()->setStatusCode(204);
            $response->addHeader('Cache-Control', 'no-store, private');
            return $response;
        }

        return $this->withPageController($controller, function () use ($controller, $request) {
            return $controller->betterNavigatorFragment($request);
        });
    }

    public function regeneratecache(HTTPRequest $request)
    {
        $controller = $this->pageController($request);
        if (!$controller) {
            return $this->httpError(404);
        }

        return $this->withPageController($controller, function () use ($controller, $request) {
            return $controller->betterNavigatorRegenerateCache($request);
        });
    }

    /**
     * Controller for the requested page, or null if there's no such page or the viewer can't see it
     * @return ContentController|null
     */
    private function pageController(HTTPRequest $request)
    {
        $id = (int)$request->param('ID');
        $page = $id > 0 ? SiteTree::get()->byID($id) : null;
        if (!$page || !$page->canView()) {
            return null;
        }

        $controller = ModelAsController::controller_for($page);
        $controller->setRequest($request);

        return $controller;
    }

    /**
     * Run $callback with the page's controller as the current controller, as it would be when viewing the page
     */
    private function withPageController(ContentController $controller, callable $callback)
    {
        $controller->pushCurrent();
        try {
            return $callback();
        } finally {
            $controller->popCurrent();
        }
    }
}
