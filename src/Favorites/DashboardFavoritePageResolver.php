<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Favorites;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Page;

/**
 * Share page lookups across cleanup, the toolbar, the manager and file transfers.
 */
class DashboardFavoritePageResolver
{
    private $normalizer;

    private $pageCache = [];

    private $pagePathCache = [];

    public function __construct(DashboardFavoriteNormalizer $normalizer)
    {
        $this->normalizer = $normalizer;
    }

    public function resolveItems(array $items)
    {
        $favorites = [];
        foreach ($this->normalizer->flattenItems($items) as $item) {
            $pageID = $this->normalizer->getItemPageID($item);
            $urlPath = $this->normalizer->sanitizeFavoriteUrl($this->normalizer->getItemUrl($item));
            $page = $this->getFavoritePage($pageID, $urlPath);
            $pagePath = $this->normalizer->isDashboardPage($page) ? $this->normalizer->getPagePath($page) : '';

            $favorites[] = [
                'pageID' => $pageID,
                'page' => $page,
                'pagePath' => $pagePath,
                'name' => $this->normalizer->getItemName($item),
                'url' => $this->normalizer->getItemUrl($item),
                'urlPath' => $urlPath,
                'isAvailable' => $pagePath !== '' && $this->canViewPage($page),
            ];
        }

        return $favorites;
    }

    public function getFavoritePage($pageID, $urlPath): ?Page
    {
        if ($pageID > 0) {
            return $this->getPageByID($pageID);
        }
        if ($urlPath === null) {
            return null;
        }
        if (!array_key_exists($urlPath, $this->pagePathCache)) {
            $this->pagePathCache[$urlPath] = Page::getByPath($urlPath);
        }

        return $this->pagePathCache[$urlPath];
    }

    public function getPageByID($pageID): ?Page
    {
        $pageID = (int) $pageID;
        if ($pageID <= 0) {
            return null;
        }

        if (!array_key_exists($pageID, $this->pageCache)) {
            $this->pageCache[$pageID] = Page::getByID($pageID);
        }

        return $this->pageCache[$pageID];
    }

    public function getDashboardPathByID($pageID)
    {
        $page = $this->getPageByID($pageID);

        return $this->normalizer->isDashboardPage($page) ? $this->normalizer->getPagePath($page) : '';
    }

    private function canViewPage($page)
    {
        if (!$page instanceof Page) {
            return false;
        }

        try {
            $permissions = new \Permissions($page);

            return (bool) $permissions->canViewPage();
        } catch (\Throwable $e) {
            // Permission failures should hide the page instead of breaking it.
            return false;
        }
    }
}
