<?php

namespace JonoM\BetterNavigator\Extension;

use JonoM\BetterNavigator\Control\BetterNavigatorController;
use SilverStripe\Admin\Navigator\SilverStripeNavigator;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Security\LogoutForm;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use SilverStripe\Model\ArrayData;
use SilverStripe\ORM\FieldType\DBHTMLText;

class BetterNavigatorExtension extends Extension
{
    private static $better_navigator_edit_permission = 'CMS_ACCESS_CMSMain';
    private static $better_navigator_edit_permission_mode = 'any';

    /**
     * Target attribute for CMS link
     * Options: '_blank' (new tab each time) or 'silverstripe-cms' (reuse same CMS tab)
     * @config
     * @var string
     */
    private static $cms_link_target = '_blank';

    /**
     * Allow the navigator to be added to statically published pages (e.g. silverstripe/staticpublishqueue).
     * When a static build is detected a small loader script is injected instead of the navigator.
     * The loader fetches the real navigator for the current viewer from BetterNavigatorController.
     * @config
     * @var bool
     */
    private static $static_cache_support = true;

    /**
     * On statically published pages, also return the Environment Awareness label
     * (jonom/silverstripe-environment-awareness) with the navigator the loader fetches.
     * The label's own template decides who sees it (CMS users, SS_ENVIRONMENT_LABEL set).
     * @config
     * @var bool
     */
    private static $static_environment_awareness = true;

    /**
     * User agent sent by the static publisher when it builds pages
     * @config
     * @var string
     */
    private static $static_publisher_user_agent = 'silverstripe/staticpublishqueue';

    /**
     * Static publisher service and extension (silverstripe/staticpublishqueue), referenced by name
     * so the module stays optional
     */
    private const STATIC_PUBLISHER = 'SilverStripe\\StaticPublishQueue\\Publisher';
    private const PUBLISHABLE_EXTENSION = 'SilverStripe\\StaticPublishQueue\\Extension\\Publishable\\PublishableSiteTree';

    /**
     * Extensions are singleton, so any cached results need to use a unique key
     */
    private $shouldDisplay = [];

    /**
     * @param $request
     * @param $action
     * @param DBHTMLText|HTTPResponse  $result (actually could be anything such as a string, controller or object)
     * @return DBHTMLText|HTTPResponse
     */
    public function afterCallActionHandler($request, $action, $result)
    {
        // Known issue: if $result is a Controller then BetterNavigator won't be rendered.
        // See https://github.com/jonom/silverstripe-betternavigator/issues/47#issuecomment-682120739

        // Actions that return an array are rendered by Controller::handleAction, which runs after this hook.
        // Render them here (as the controller would) so there's HTML to inject into. Only done when the
        // navigator will be shown, so other array results are left for the controller to handle.
        if (is_array($result) && $this->owner instanceof Controller
            && ($this->isStaticBuild() ? $this->owner->showBetterNavigator() : $this->shouldDisplay())
        ) {
            $result = $this->owner->getViewer($action)->process($this->owner->customise($result));
        }

        // Check that we're dealing with HTML
        $isHtmlResponse = $result instanceof DBHTMLText ||
            $result instanceof HTTPResponse && strpos($result->getHeader('content-type'), 'text/html') !== false;

        if (!$isHtmlResponse) {
            return $result;
        }

        if ($this->isStaticBuild()) {
            // Static pages are built without a user, so add a loader that fetches the navigator for the viewer
            if (!$this->owner->showBetterNavigator()) {
                return $result;
            }
            $navigatorHTML = $this->generateStaticLoader();
        } elseif ($this->shouldDisplay()) {
            $navigatorHTML = $this->generateNavigator()->getValue();
        } else {
            return $result;
        }

        $html = $result instanceof DBHTMLText ? $result->getValue() : $result->getBody();

        // Inject the NavigatorHTML before the closing </body> tag
        $html = preg_replace(
            '/(<\/body[^>]*>)/i',
            $navigatorHTML . '\\1',
            $html ?? ''
        );
        if ($result instanceof DBHTMLText) {
            $result->setValue($html);
        } else {
            $result->setBody($html);
        }

        return $result;
    }

    /**
     * Returns the navigator for the current viewer as JSON, for pages that were served from a static cache.
     * Responds with 204 and no body if the viewer shouldn't see the navigator.
     * Served by BetterNavigatorController (_betternavigator/{PageID}), not as an action on the page.
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function betterNavigatorFragment(HTTPRequest $request)
    {
        $response = HTTPResponse::create();
        // The response depends on who is logged in, so it must never be cached
        $response->addHeader('Cache-Control', 'no-store, private');
        $response->addHeader('Vary', 'Cookie');

        if (!$this->owner->config()->get('static_cache_support') || !$this->shouldDisplay()) {
            return $response->setStatusCode(204);
        }

        $html = $this->generateNavigator((bool)$request->getVar('cached'))->getValue();
        if ($this->owner->config()->get('static_environment_awareness')
            && ModuleLoader::inst()->getManifest()->moduleExists('jonom/silverstripe-environment-awareness')
        ) {
            $html .= ArrayData::create([])
                ->renderWith(['type' => 'Includes', 'JonoM\\EnvironmentAwareness\\BetterNavigator_Environment'])
                ->getValue();
        }
        $response->addHeader('Content-Type', 'application/json');
        $response->setBody(json_encode(['html' => $html]));

        return $response;
    }

    /**
     * Rebuilds the static cache file for this page, then shows the cached copy.
     * Needs edit permission on the page and a valid security token.
     * Served by BetterNavigatorController (_betternavigator/{PageID}/regeneratecache).
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function betterNavigatorRegenerateCache(HTTPRequest $request)
    {
        $page = $this->owner->dataRecord;
        if (!$this->isCacheable() || !$page->canEdit() || !SecurityToken::inst()->checkRequest($request)) {
            return $this->owner->httpError(403);
        }

        $url = $this->cachedURL();
        if (!$url) {
            return $this->owner->httpError(404);
        }
        // Build as an anonymous visitor on the live stage, as the static publisher's queue would
        Member::actAs(null, function () use ($url) {
            Versioned::withVersionedMode(function () use ($url) {
                Versioned::set_stage(Versioned::LIVE);
                Injector::inst()->get(self::STATIC_PUBLISHER)->publishURL($url, true);
            });
        });

        return $this->owner->redirect($url);
    }

    /**
     * BetterNavigatorController's URL for this page
     * @return string
     */
    private function navigatorRoute()
    {
        return Controller::join_links(
            Director::baseURL(),
            BetterNavigatorController::config()->get('url_segment'),
            $this->owner->dataRecord->ID
        );
    }

    /**
     * Can this page be statically published?
     * @return bool
     */
    private function isCacheable()
    {
        return $this->isAPage()
            && class_exists(self::PUBLISHABLE_EXTENSION)
            && $this->owner->dataRecord->hasExtension(self::PUBLISHABLE_EXTENSION);
    }

    /**
     * URL the static cache serves this page from: the published page's URL, without a stage parameter.
     * Read on the live stage, because in draft mode page links carry ?stage=Stage (which has no cache file)
     * and a renamed draft's URL isn't the published one.
     * @return string|null Null if the page isn't published
     */
    private function cachedURL()
    {
        $id = $this->owner->dataRecord->ID;

        return Versioned::withVersionedMode(function () use ($id) {
            Versioned::set_stage(Versioned::LIVE);
            $live = SiteTree::get()->byID($id);

            return $live ? $live->AbsoluteLink() : null;
        });
    }

    /**
     * Is there a static cache file for this page?
     * @return bool
     */
    private function hasCachedCopy()
    {
        if (!$this->isCacheable() || !function_exists('SilverStripe\\StaticPublishQueue\\URLtoPath')) {
            return false;
        }
        $publisher = Injector::inst()->get(self::STATIC_PUBLISHER);
        if (!method_exists($publisher, 'getDestPath')) {
            return false;
        }
        $url = $this->cachedURL();
        if (!$url) {
            return false;
        }
        $path = \SilverStripe\StaticPublishQueue\URLtoPath(
            $url,
            BASE_URL,
            Config::inst()->get('SilverStripe\\StaticPublishQueue\\Publisher\\FilesystemPublisher', 'domain_based_caching')
        );

        return $path && file_exists($publisher->getDestPath() . DIRECTORY_SEPARATOR . $path . '.html');
    }

    /**
     * Is the current request the static publisher building a page?
     * @return bool
     */
    private function isStaticBuild()
    {
        if (!$this->owner->config()->get('static_cache_support')) {
            return false;
        }
        $agent = $this->owner->config()->get('static_publisher_user_agent');

        // The static publisher sets the agent on the request it builds, not in $_SERVER
        $request = $this->owner->getRequest();

        return $agent && $request && $request->getHeader('User-Agent') === $agent;
    }

    /**
     * Markup baked into static pages. Contains no user specific information.
     * @return string
     */
    private function generateStaticLoader()
    {
        $bnModule = ModuleLoader::getModule('jonom/silverstripe-betternavigator');
        $loaderUrl = $bnModule->getResource('javascript/betternavigator-static.js')->getURL();
        $fragmentUrl = Controller::join_links($this->navigatorRoute(), '?cached=1');

        return sprintf(
            '<script src="%s" data-better-navigator-url="%s" async></script>',
            Convert::raw2att($loaderUrl),
            Convert::raw2att($fragmentUrl)
        );
    }

    /**
     * Override on a per-controller basis to add custom logic
     * @return bool
     */
    public function showBetterNavigator()
    {
        return $this->isAPage();
    }

    /**
     * Provides a front-end utility menu with administrative functions and developer tools
     * Relies on SilverStripeNavigator
     *
     * @param bool $cached The page the user is looking at was served from a static cache
     * @return DBHTMLText
     */
    private function generateNavigator($cached = false)
    {
        // Get SilverStripeNavigator links & stage info (CMS/Stage/Live/Archive)
        $nav = [];
        $viewing = '';
        $viewingTitle = '';
        $navigator = SilverStripeNavigator::create($this->owner->dataRecord);
        $isDev = Director::isDev();

        $items = $navigator->getItems();
        foreach ($items as $item) {
            $name = $item->getName();
            $active = $item->isActive();
            $nav[$name] = [
                'Link' => $item->getLink(),
                'Active' => $active
            ];
            if ($active) {
                if ($name == 'LiveLink') {
                    $viewing = 'Live';
                    $viewingTitle = _t('JonoM\BetterNavigator.VIEWING_LIVE', 'Live');
                }
                else if ($name == 'StageLink') {
                    $viewing = 'Draft';
                    $viewingTitle = _t('JonoM\BetterNavigator.VIEWING_DRAFT', 'Draft');
                }
                else if ($name == 'ArchiveLink') {
                    $viewing = 'Archived';
                    $viewingTitle = _t('JonoM\BetterNavigator.VIEWING_ARCHIVED', 'Archived');
                }
            }
        }

        // A statically cached page is a copy of the live page, but it's useful to see the difference
        if ($cached) {
            if (isset($nav['LiveLink'])) {
                $nav['LiveLink']['Active'] = false; // Offer a link to the uncached live page
            }
            $viewing = 'Cached';
            $viewingTitle = _t('JonoM\BetterNavigator.VIEWING_CACHED', 'Cached');
        }

        // Only show edit link if user has CMS access
        $editLink = null;
        if($isDev || Permission::check($this->owner->config()->better_navigator_edit_permission, $this->owner->config()->better_navigator_edit_permission_mode)) {
            // Check for edit link override, e.g. for a DataObject
            if(method_exists($this->owner, 'BetterNavigatorEditLink')) {
                $editLink = $this->owner->BetterNavigatorEditLink();
            } else {
                // Only show edit link if user has permission to edit this page
                $editLink = array_key_exists('CMSLink', $nav)
                && ($isDev || $this->owner->dataRecord->canEdit())
                ? $nav['CMSLink']['Link'] : false;
            }
        }

        // Is the logged in member nominated as a developer?
        $member = Security::getCurrentUser();
        $devs = Config::inst()->get('JonoM\BetterNavigator', 'developers');
        $identifierField = Member::config()->unique_identifier_field;
        $isDeveloper = $member && is_array($devs) ? in_array($member->{$identifierField}, $devs) : false;

        // Add other data for template
        $backURL = '?BackURL=' . urlencode($this->owner->Link());
        $logoutForm = LogoutForm::create($this->owner)->setName('BetterNavigatorLogoutForm');
        $logoutForm->Fields()->fieldByName('BackURL')->setValue($this->owner->Link());
        $bnModule = ModuleLoader::getModule('jonom/silverstripe-betternavigator');
        $bNData = array_merge($nav, [
            'Member' => $member,
            'Stage' => Versioned::get_stage(),
            'Viewing' => $viewing, // What we're viewing doesn't necessarily align with the active Stage
            'CssClass' => $this->BetterNavigatorCssClass(),
            'ViewingTitle' => $viewingTitle,
            'LoginLink' => Controller::join_links(Director::absoluteBaseURL(), Security::config()->login_url, $backURL),
            'LogoutLink' => Controller::join_links(Director::absoluteBaseURL(), Security::config()->logout_url, $backURL),
            'LogoutForm' => $logoutForm,
            'EditLink' => $editLink,
            'CmsLinkTarget' => $this->owner->config()->get('cms_link_target'),
            'CachedLink' => !$cached && $this->hasCachedCopy() ? $this->cachedURL() : null,
            'RegenerateCacheLink' => $this->isCacheable() && $this->owner->dataRecord->canEdit()
                ? SecurityToken::inst()->addToUrl(
                    Controller::join_links($this->navigatorRoute(), 'regeneratecache')
                )
                : null,
            'Mode' => Director::get_environment_type(),
            'IsDeveloper' => $isDeveloper,
            'ScriptUrl' => $bnModule->getResource('javascript/betternavigator.js')->getURL(),
            'CssUrl' => $bnModule->getResource('css/betternavigator.css')->getURL(),
        ]);

        // Merge with page data, send to template and render
        $navigator = new ArrayData($bNData);

        return $this->owner->customise($navigator)->renderWith('JonoM\\BetterNavigator\\BetterNavigator');
    }

    /**
     * Internally compute and cache weather the navigator should display
     * @return bool
     */
    private function shouldDisplay()
    {
        $key = $this->owner->getUniqueKey();

        if (array_key_exists($key, $this->shouldDisplay)) {
            return $this->shouldDisplay[$key];
        }

        // Make sure this is a page
        if (!$this->owner->showBetterNavigator()) {
            $this->shouldDisplay[$key] = false;

            return false;
        }

        // Only show navigator to appropriate users
        $isDev = Director::isDev();
        $canViewDraft = (Permission::check('VIEW_DRAFT_CONTENT') || Permission::check('CMS_ACCESS_CMSMain'));

        $result = ($isDev || $canViewDraft);
        $this->shouldDisplay[$key] = $result;

        return $result;
    }

    /**
     * @return boolean
     */
    private function isAPage()
    {
        return $this->owner
            && $this->owner->dataRecord
            && $this->owner->dataRecord instanceof SiteTree
            && $this->owner->dataRecord->ID > 0;
    }


    /**
     * @return string
     */
    private function BetterNavigatorCssClass() {
        $classes = '';

        $position = Config::inst()->get('JonoM\BetterNavigator', 'position');
        $translucent = Config::inst()->get('JonoM\BetterNavigator', 'translucent');

        if ($position === 'left-top' || $position === 'left-bottom' || $position === 'right-bottom') {
            $classes .= ' ' . $position;
        } else {
            $classes .= ' right-top';
        }

        if ($translucent && $translucent == 'true') {
            $classes .= ' translucent';
        }

        return $classes;
    }
}
