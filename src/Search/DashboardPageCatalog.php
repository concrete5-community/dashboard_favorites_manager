<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Search;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Page;
use Concrete\Core\Page\PageList;
use Concrete\Package\DashboardFavoritesManager\Favorites\DashboardFavoriteNormalizer;

class DashboardPageCatalog
{
    private const DASHBOARD_PATH = '/dashboard';

    private $dashboardDirectTargetCache = [];

    private $dashboardParentActionCache = [];

    private $normalizer;

    private $search;

    public function __construct(DashboardFavoriteNormalizer $normalizer, DashboardPageSearch $search)
    {
        $this->normalizer = $normalizer;
        $this->search = $search;
    }

    public function getDashboardPageTree(array $favorites)
    {
        $favoritePageIDs = [];
        foreach ($favorites as $favorite) {
            $pageID = (int) ($favorite['pageID'] ?? 0);
            if ($pageID > 0) {
                $favoritePageIDs[$pageID] = true;
            }
        }

        $pages = [];
        $addedPageIDs = [];

        $dashboardPage = Page::getByPath(self::DASHBOARD_PATH);
        if ($dashboardPage instanceof Page) {
            $this->addDashboardPageTreeItem($dashboardPage, $favoritePageIDs, $pages, $addedPageIDs);
        }

        $pageList = new PageList();
        if (method_exists($pageList, 'includeSystemPages')) {
            $pageList->includeSystemPages();
        }
        $pageList->filterByPath(self::DASHBOARD_PATH);

        // PageList already filters by view permission. The dashboard root is loaded separately.
        foreach ($pageList->getResults() as $page) {
            $this->addDashboardPageTreeItem($page, $favoritePageIDs, $pages, $addedPageIDs, false);
        }

        usort($pages, static function ($a, $b) {
            $nameComparison = strnatcasecmp($a['name'], $b['name']);
            if ($nameComparison !== 0) {
                return $nameComparison;
            }

            return strnatcasecmp($a['path'], $b['path']);
        });

        return $pages;
    }

    private function addDashboardPageTreeItem(Page $page, array $favoritePageIDs, array &$pages, array &$addedPageIDs, $checkPermissions = true)
    {
        if (!$this->isSearchableDashboardPage($page) || ($checkPermissions && !DashboardPageAccess::canView($page))) {
            return;
        }

        $pageID = (int) $page->getCollectionID();
        if (isset($addedPageIDs[$pageID])) {
            return;
        }

        $addedPageIDs[$pageID] = true;
        $path = $this->normalizer->getPagePath($page);
        $pages[] = $this->search->preparePage([
            'id' => $pageID,
            'name' => (string) $page->getCollectionName(),
            'path' => $path,
            'url' => $this->normalizer->getDashboardFavoriteUrlFromPath($path),
            'isFavorite' => isset($favoritePageIDs[$pageID]),
        ]);
    }

    public function canAddFavorite($page)
    {
        return $this->isSearchableDashboardPage($page) && DashboardPageAccess::canView($page);
    }

    private function isSearchableDashboardPage($page)
    {
        if (!$this->normalizer->isDashboardPage($page) || (int) $page->getCollectionID() <= 0) {
            return false;
        }

        return $this->isDirectDashboardFavoriteTarget($page, $this->normalizer->getPagePath($page));
    }

    private function isDirectDashboardFavoriteTarget(Page $page, $path)
    {
        $path = (string) $path;
        if (isset($this->dashboardDirectTargetCache[$path])) {
            return $this->dashboardDirectTargetCache[$path];
        }

        $this->dashboardDirectTargetCache[$path] = true;

        if ($path === self::DASHBOARD_PATH || $this->hasDedicatedDashboardController($page)) {
            return true;
        }

        $parentPath = $this->getDashboardParentPath($path);
        if ($parentPath !== '' && $parentPath !== $path) {
            $parentPage = Page::getByPath($parentPath);
            $segment = basename($path);
            if ($this->normalizer->isDashboardPage($parentPage) && $segment !== '') {
                $this->dashboardDirectTargetCache[$path] = !$this->parentDashboardControllerHandlesSegment($parentPage, $segment);
            }
        }

        return $this->dashboardDirectTargetCache[$path];
    }

    private function hasDedicatedDashboardController(Page $page)
    {
        try {
            $controller = $page->getPageController();
        } catch (\Throwable $e) {
            // Fall back to checking whether the parent controller handles this path.
            return false;
        }

        return is_object($controller) && get_class($controller) !== 'Concrete\Core\Page\Controller\PageController';
    }

    private function getDashboardParentPath($path)
    {
        $path = trim((string) $path);
        if ($path === '' || $path === self::DASHBOARD_PATH) {
            return '';
        }

        $parentPath = rtrim(dirname($path), '\\/');

        return $parentPath === '' || $parentPath === '.' ? '' : $parentPath;
    }

    private function parentDashboardControllerHandlesSegment(Page $parentPage, $segment)
    {
        $parentPath = $this->normalizer->getPagePath($parentPage);
        $segment = trim((string) $segment);
        if ($parentPath === '' || $segment === '') {
            return false;
        }

        $cacheKey = $parentPath . '|' . $segment;
        if (isset($this->dashboardParentActionCache[$cacheKey])) {
            return $this->dashboardParentActionCache[$cacheKey];
        }

        $this->dashboardParentActionCache[$cacheKey] = false;

        try {
            $controller = $parentPage->getPageController();
        } catch (\Throwable $e) {
            // If the parent controller cannot load, treat the segment as unsupported.
            $controller = null;
        }

        if (is_object($controller)) {
            $normalizedSegment = str_replace('-', '_', $segment);
            $methods = array_unique([
                $segment,
                $normalizedSegment,
                $segment . '_page',
                $normalizedSegment . '_page',
            ]);

            foreach ($methods as $method) {
                if ($this->isPublicDashboardControllerAction($controller, $method)) {
                    $this->dashboardParentActionCache[$cacheKey] = true;
                    break;
                }
            }
        }

        return $this->dashboardParentActionCache[$cacheKey];
    }

    private function isPublicDashboardControllerAction($controller, $method)
    {
        try {
            $reflection = new \ReflectionMethod(get_class($controller), (string) $method);
        } catch (\ReflectionException $e) {
            // Missing methods simply mean the dashboard segment is not a public action.
            return false;
        }

        $declaringClass = $reflection->getDeclaringClass()->getName();
        if (in_array($declaringClass, [
            'Concrete\Core\Controller\Controller',
            'Concrete\Core\Controller\AbstractController',
            'Concrete\Core\Page\Controller\PageController',
        ], true)) {
            return false;
        }

        return $reflection->isPublic()
            && !$reflection->isConstructor()
            && !str_starts_with((string) $method, 'on_')
            && !str_starts_with((string) $method, '__');
    }
}
