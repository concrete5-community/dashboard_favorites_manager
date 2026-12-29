<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Toolbar;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Asset\AssetList;
use Concrete\Core\Page\Page;
use Concrete\Core\Page\View\PageView;
use Concrete\Core\Support\Facade\Events;
use Concrete\Core\User\User;
use Concrete\Core\View\View;
use Concrete\Package\DashboardFavoritesManager\Favorites\DashboardFavoritesService;
use Concrete\Package\DashboardFavoritesManager\Message\OverlayMessageQueue;

class ToolbarManager
{
    public const DASHBOARD_ASSET = 'dashboard-favorites-manager/dashboard';

    private const OVERLAY_ASSET = 'dashboard-favorites-manager/overlay';

    private const SEARCH_ASSET = 'dashboard-favorites-manager/search';

    private const TOOLBAR_ASSET = 'dashboard-favorites-manager/toolbar';

    private $app;

    private $settings;

    private $favoritesService;

    private $managerPath;

    public function __construct(
        $app,
        ToolbarSettings $settings,
        DashboardFavoritesService $favoritesService,
        $managerPath
    ) {
        $this->app = $app;
        $this->settings = $settings;
        $this->favoritesService = $favoritesService;
        $this->managerPath = $managerPath;
    }

    public function start($package)
    {
        $this->registerAssets($package);

        $favoritesEnabled = $this->settings->isFavoritesEnabled();
        $concreteVersionEnabled = $this->settings->isConcreteVersionEnabled();
        if (!$favoritesEnabled && !$concreteVersionEnabled) {
            return;
        }

        Events::addListener('on_before_render', function ($event) use ($favoritesEnabled, $concreteVersionEnabled) {
            $view = method_exists($event, 'getArgument') ? $event->getArgument('view') : View::getInstance();
            if (!$view instanceof PageView) {
                return;
            }
            if (!$this->shouldRenderToolbarFavorites($view)) {
                return;
            }

            $toolbarConfig = $this->buildToolbarConfig($view, $favoritesEnabled, $concreteVersionEnabled);
            $view->addFooterItem('<script>window.DashboardFavoritesManagerToolbar=' . json_encode($toolbarConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>');
            $view->requireAsset(self::TOOLBAR_ASSET);
        });
    }

    private function buildToolbarConfig(PageView $view, $favoritesEnabled, $concreteVersionEnabled)
    {
        $toolbarConfig = [
            'enabled' => true,
            'favoritesEnabled' => $favoritesEnabled,
            'favorites' => $favoritesEnabled ? $this->favoritesService->getToolbarFavoriteLinks() : [],
            'currentPageID' => (int) $view->getCollectionObject()->getCollectionID(),
            'toolbarTooltips' => (bool) $this->app->make('config')->get('concrete.accessibility.toolbar_tooltips') && $this->settings->isTooltipsEnabled(),
            'emptyText' => t('The favorites list is empty.'),
            'title' => t('Dashboard favorites'),
            'openInNewTabText' => t('Open in new tab'),
            'dismissText' => t('Dismiss message'),
            'sessionExpiredText' => t('Session expired. Please sign in again.'),
            'overlayMessages' => $this->pullOverlayMessages(),
            'keepOpenOnPageChange' => $favoritesEnabled && $this->settings->isKeepOpenOnPageChangeEnabled(),
        ];
        if ($concreteVersionEnabled) {
            $toolbarConfig['concreteVersion'] = [
                'name' => 'ConcreteCMS',
                'version' => $this->getConcreteCmsVersion(),
            ];
        }
        if (!$favoritesEnabled) {
            return $toolbarConfig;
        }

        if ($this->settings->isSearchEnabled()) {
            $toolbarConfig['search'] = $this->buildSearchConfig();
        }
        if ($this->settings->isClearCacheEnabled() && $this->canUseToolbarClearCache()) {
            $toolbarConfig['clearCache'] = $this->buildClearCacheConfig();
        }
        if ($this->settings->isLogoutEnabled()) {
            $toolbarConfig['logout'] = $this->buildLogoutConfig();
        }

        return $toolbarConfig;
    }

    private function buildSearchConfig()
    {
        return [
            'url' => (string) \URL::to($this->managerPath, 'search_dashboard_pages'),
            'toggleUrl' => (string) \URL::to($this->managerPath, 'toggle_dashboard_page'),
            'token' => $this->app->make('token')->generate('dashboard_favorites_manager_toggle_dashboard_page'),
            'placeholder' => t('Search dashboard pages by name or path'),
            'loadingText' => t('Loading dashboard pages...'),
            'emptyText' => t('No dashboard pages found.'),
            'errorText' => t('Unable to search dashboard pages.'),
            'minLength' => ToolbarSettings::SEARCH_MIN_LENGTH,
            'clearText' => t('Clear search'),
            'resultCountText' => t('results: %s'),
            'orderByText' => t('Order by'),
            'orderByLabelText' => t('order by: '),
            'nameText' => t('name'),
            'pathText' => t('path'),
            'addText' => t('Add to favorites'),
            'removeText' => t('Remove from favorites'),
            'openText' => t('Open page'),
        ];
    }

    private function buildClearCacheConfig()
    {
        return [
            'url' => (string) \URL::to($this->managerPath, 'toolbar_clear_cache'),
            'token' => $this->app->make('token')->generate('clear_cache'),
            'label' => t('Clear cache now!'),
            'errorText' => t('Unable to clear cache.'),
        ];
    }

    private function buildLogoutConfig()
    {
        return [
            'url' => (string) \URL::to('/login', 'do_logout', $this->app->make('token')->generate('do_logout')),
            'label' => t('Log out'),
        ];
    }

    private function registerAssets($package)
    {
        $assetList = AssetList::getInstance();
        $assetList->register('css', self::OVERLAY_ASSET, 'assets/css/overlay_messages.css', [], $package);
        $assetList->register('javascript', self::SEARCH_ASSET, 'assets/js/dashboard_search.js', [], $package);
        $assetList->register('css', self::DASHBOARD_ASSET, 'assets/css/dashboard/welcome/favorites_manager.css', [], $package);
        $assetList->register('javascript', self::DASHBOARD_ASSET, 'assets/js/dashboard/welcome/favorites_manager.js', [], $package);
        $assetList->register('css', self::TOOLBAR_ASSET, 'assets/css/toolbar_favorites.css', [], $package);
        $assetList->register('javascript', self::TOOLBAR_ASSET, 'assets/js/toolbar_favorites.js', [], $package);
        $assetList->registerGroup(self::DASHBOARD_ASSET, [
            ['css', self::OVERLAY_ASSET],
            ['css', self::DASHBOARD_ASSET],
            ['javascript', self::SEARCH_ASSET],
            ['javascript', self::DASHBOARD_ASSET],
        ]);
        $assetList->registerGroup(self::TOOLBAR_ASSET, [
            ['css', self::OVERLAY_ASSET],
            ['css', self::TOOLBAR_ASSET],
            ['javascript', self::SEARCH_ASSET],
            ['javascript', self::TOOLBAR_ASSET],
        ]);
    }

    private function shouldRenderToolbarFavorites(PageView $view)
    {
        $user = new User();
        if (!$user->isRegistered()) {
            return false;
        }

        $page = $view->getCollectionObject();
        if (!$page instanceof Page || $page->isError()) {
            return false;
        }

        return true;
    }

    private function canUseToolbarClearCache()
    {
        $page = Page::getByPath('/dashboard/system/optimization/clearcache');
        if (!$page instanceof Page || $page->isError()) {
            return false;
        }

        return $this->canViewPage($page);
    }

    private function canViewPage(Page $page)
    {
        try {
            $permissions = new \Permissions($page);

            return (bool) $permissions->canViewPage();
        } catch (\Throwable $e) {
            // Permission failures should hide toolbar actions instead of breaking the toolbar.
            return false;
        }
    }

    private function getConcreteCmsVersion()
    {
        return defined('APP_VERSION') ? (string) APP_VERSION : '';
    }

    private function pullOverlayMessages()
    {
        return (new OverlayMessageQueue($this->app->make('session')))->pull();
    }
}
