<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Favorites;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Application\UserInterface\Dashboard\Navigation\FavoritesNavigationCache;
use Concrete\Core\Application\UserInterface\Dashboard\Navigation\FavoritesNavigationFactory;
use Concrete\Core\Localization\Localization;
use Concrete\Core\Page\Page;
use Concrete\Core\User\User;

class DashboardFavoritesService
{
    public const DISPLAY_ORDER_KEY = 'DASHBOARD_FAVORITES_MANAGER_DISPLAY_ORDER';

    private const DISPLAY_ORDERS = ['manual', 'asc', 'desc'];

    private const EXPORT_FORMAT = 'dashboard_favorites_manager';

    private const EXPORT_VERSION = 1;

    private $app;

    private $managerPath;

    private $normalizer;

    private $pageCache = [];

    private $pagePathCache = [];

    public function __construct($app, $managerPath, DashboardFavoriteNormalizer $normalizer)
    {
        $this->app = $app;
        $this->managerPath = $managerPath;
        $this->normalizer = $normalizer;
    }

    public function getManagerPath()
    {
        return $this->managerPath;
    }

    public function addCurrentUserDashboardFavorite(User $user, Page $page)
    {
        $items = $this->getUserStoredFavoriteItems($user);
        if ($items === null || empty($items)) {
            $items = $this->getDefaultFavoriteItems();
        }

        $items = $this->mergeDashboardFavoritesManagerFavorite(
            $items,
            $this->getDashboardFavoritesManagerFavoriteItem($page)
        );

        $user->saveConfig('DASHBOARD_FAVORITES', json_encode($this->normalizeItems($items)));
        $this->clearFavoritesCache();
    }

    public function removeDashboardFavoritesManagerFavoriteFromAllUsers($page)
    {
        $db = $this->app->make('database')->connection();

        try {
            $rows = $db->fetchAllAssociative(
                'select cfValue, uID from ConfigStore where cfKey = ?',
                ['DASHBOARD_FAVORITES']
            );
        } catch (\Throwable $e) {
            // Uninstall cleanup is best-effort if user favorites cannot be queried.
            return;
        }

        $managerPageID = $page instanceof Page && !$page->isError() ? (int) $page->getCollectionID() : 0;
        $changed = false;
        foreach ($rows as $row) {
            $value = (string) ($row['cfValue'] ?? '');
            $items = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($items)) {
                continue;
            }

            $removed = false;
            $filteredItems = $this->removeDashboardFavoritesManagerFavoriteItems($items, $managerPageID, $removed);
            if (!$removed) {
                continue;
            }

            $db->executeStatement(
                'update ConfigStore set cfValue = ? where cfKey = ? and uID = ?',
                [json_encode($this->normalizeItems($filteredItems)), 'DASHBOARD_FAVORITES', (int) $row['uID']]
            );
            $changed = true;
        }

        if ($changed) {
            $this->clearFavoritesCache();
        }
    }

    public function getDashboardFavoritesManagerFavoriteItem(Page $page)
    {
        return [
            'name' => (string) $page->getCollectionName(),
            'url' => $this->normalizer->getDashboardFavoriteUrlFromPath($this->managerPath),
            'pageID' => (int) $page->getCollectionID(),
            'isActive' => false,
            'children' => [],
        ];
    }

    private function mergeDashboardFavoritesManagerFavorite(array $items, array $favoriteItem)
    {
        $found = false;
        $merged = $this->mergeDashboardFavoritesManagerFavoriteItems($items, $favoriteItem, $found);
        if (!$found) {
            $merged[] = $favoriteItem;
        }

        return $merged;
    }

    public function mergeDashboardFavoritesManagerFavoriteItems(array $items, array $favoriteItem, &$found)
    {
        $merged = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            if ($this->isDashboardFavoritesManagerFavoriteItem($item, $favoriteItem)) {
                if (!$found) {
                    $merged[] = $favoriteItem;
                    $found = true;
                }
                continue;
            }

            if (!empty($item['children']) && is_array($item['children'])) {
                $item['children'] = $this->mergeDashboardFavoritesManagerFavoriteItems($item['children'], $favoriteItem, $found);
            }

            $merged[] = $item;
        }

        return $merged;
    }

    public function normalizeItems(array $items)
    {
        return $this->normalizer->normalizeItems($items);
    }

    public function getDisplayOrder()
    {
        $user = new User();
        $order = $user->isRegistered() ? $user->config(self::DISPLAY_ORDER_KEY) : null;

        return in_array($order, self::DISPLAY_ORDERS, true) ? $order : 'manual';
    }

    public function setDisplayOrder($order)
    {
        $user = new User();
        if (!$user->isRegistered() || !in_array($order, self::DISPLAY_ORDERS, true)) {
            return false;
        }

        $user->saveConfig(self::DISPLAY_ORDER_KEY, $order);

        return true;
    }

    private function orderForDisplay(array $links)
    {
        $order = $this->getDisplayOrder();
        if ($order === 'manual' || count($links) < 2) {
            return $links;
        }

        $collator = class_exists(\Collator::class) ? \Collator::create(Localization::activeLocale()) : null;
        if ($collator) {
            $collator->setStrength(\Collator::SECONDARY);
            $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
        }
        $direction = $order === 'asc' ? 1 : -1;
        usort($links, static function ($a, $b) use ($collator, $direction) {
            foreach (['name', 'path'] as $field) {
                $left = (string) $a[$field];
                $right = (string) $b[$field];
                $comparison = $collator ? $collator->compare($left, $right) : false;
                if ($comparison === false) {
                    $comparison = strnatcasecmp($left, $right);
                }
                if ($comparison !== 0) {
                    return $direction * $comparison;
                }
            }

            return 0;
        });

        return $links;
    }

    private function getDisplayName(array $favorite)
    {
        $name = trim($favorite['name']);
        if ($name === '' && $favorite['isAvailable']) {
            $name = (string) $favorite['page']->getCollectionName();
        }

        return $name !== '' ? $name : $favorite['pagePath'];
    }

    public function getToolbarFavoriteLinks()
    {
        $links = [];
        $seenUrls = [];
        foreach ($this->getResolvedFavoriteItems() as $favorite) {
            if (!$favorite['isAvailable']) {
                continue;
            }

            $path = $favorite['pagePath'];
            if ($path === null || $path === '' || isset($seenUrls[$path])) {
                continue;
            }

            $seenUrls[$path] = true;
            $links[] = [
                'pageID' => (int) $favorite['pageID'],
                'name' => $this->getDisplayName($favorite),
                'path' => $path,
                'url' => $this->normalizer->getDashboardFavoriteUrlFromPath($path),
            ];
        }

        return $this->orderForDisplay($links);
    }

    public function getManagerFavoriteLinks()
    {
        return $this->orderForDisplay($this->buildManagerFavoriteLinks());
    }

    private function buildManagerFavoriteLinks($forExport = false)
    {
        $links = [];
        foreach ($this->getResolvedFavoriteItems() as $favorite) {
            if (!$this->hasFavoriteSelectionIdentity($favorite)) {
                continue;
            }

            $selectionKey = $this->getFavoriteSelectionKeyFromItem($favorite);
            if (isset($links[$selectionKey])) {
                continue;
            }

            $links[$selectionKey] = [
                'selectionKey' => $selectionKey,
                'pageID' => $favorite['pageID'],
                'name' => $forExport ? $favorite['name'] : $this->getDisplayName($favorite),
                'path' => $favorite['pagePath'] !== '' ? $favorite['pagePath'] : ($favorite['urlPath'] ?? ''),
                'url' => $favorite['isAvailable'] ? $this->normalizer->getDashboardFavoriteUrlFromPath($favorite['pagePath']) : '',
                'isUnavailable' => !$favorite['isAvailable'],
            ];
        }

        return array_values($links);
    }

    public function getDashboardFavoriteExportPayload()
    {
        return [
            'format' => self::EXPORT_FORMAT,
            'version' => self::EXPORT_VERSION,
            'exportedAt' => gmdate('c'),
            'favorites' => $this->getDashboardFavoriteExportItems(),
        ];
    }

    public function getImportPayloadFavorites(array $payload)
    {
        if (($payload['format'] ?? '') !== self::EXPORT_FORMAT || (int) ($payload['version'] ?? 0) !== self::EXPORT_VERSION) {
            return [
                'success' => false,
                'message' => t('The selected file is not a supported dashboard favorites export.'),
            ];
        }

        $favorites = $payload['favorites'] ?? null;
        if (!is_array($favorites)) {
            return [
                'success' => false,
                'message' => t('The selected file does not contain dashboard favorites.'),
            ];
        }

        return [
            'success' => true,
            'favorites' => $favorites,
        ];
    }

    public function importDashboardFavorites(array $favorites, callable $canImportPage)
    {
        $items = $this->getCurrentUserDashboardFavoriteItems();
        $existingPaths = [];
        $existingSelectionKeys = [];

        foreach ($this->normalizer->flattenItems($items) as $item) {
            $pageID = $this->getFavoriteItemPageID($item);
            $url = $this->normalizer->sanitizeFavoriteUrl($this->getFavoriteItemUrl($item)) ?? '';
            $name = $this->getFavoriteItemName($item);
            if ($pageID > 0) {
                $page = $this->getPageByID($pageID);
                if ($this->normalizer->isDashboardPage($page)) {
                    $existingPaths[$this->normalizer->getPagePath($page)] = true;
                }
            }
            $existingSelectionKeys[$this->getFavoriteSelectionKeyFromItem([
                'pageID' => $pageID,
                'url' => $url,
                'name' => $name,
            ])] = true;
        }

        $result = [
            'imported' => 0,
            'skippedExisting' => 0,
            'skippedInvalid' => 0,
            'message' => empty($favorites) ? t('No favorites found in the selected file.') : '',
            'rows' => [],
        ];

        foreach ($favorites as $favorite) {
            $reportedName = is_array($favorite) ? trim((string) ($favorite['name'] ?? '')) : '';
            $reportedPath = is_array($favorite) ? trim((string) ($favorite['path'] ?? '')) : '';
            $item = $this->resolveImportedFavoriteItem($favorite, $canImportPage);
            if ($item === null) {
                $result['skippedInvalid']++;
                $result['rows'][] = [
                    'name' => $reportedName,
                    'path' => $reportedPath,
                    'status' => 'unavailable',
                    'message' => t('Dashboard page not found or not visible.'),
                ];
                continue;
            }

            $pageID = $this->getFavoriteItemPageID($item);
            $path = '';
            if ($pageID > 0) {
                $page = $this->getPageByID($pageID);
                if ($this->normalizer->isDashboardPage($page)) {
                    $path = $this->normalizer->getPagePath($page);
                }
            }
            $selectionKey = $this->getFavoriteSelectionKeyFromItem($item);
            if (($path !== '' && isset($existingPaths[$path])) || isset($existingSelectionKeys[$selectionKey])) {
                $result['skippedExisting']++;
                $result['rows'][] = [
                    'name' => $this->getFavoriteItemName($item),
                    'path' => $path,
                    'status' => 'existing',
                    'message' => t('Already in favorites.'),
                ];
                continue;
            }

            $items[] = $item;
            if ($path !== '') {
                $existingPaths[$path] = true;
            }
            $existingSelectionKeys[$selectionKey] = true;
            $result['imported']++;
            $result['rows'][] = [
                'name' => $this->getFavoriteItemName($item),
                'path' => $path,
                'status' => 'imported',
                'message' => t('Imported.'),
            ];
        }

        if ($result['imported'] > 0) {
            $this->saveCurrentUserDashboardFavoriteItems($items);
        }

        return $result;
    }

    private function getDashboardFavoriteExportItems()
    {
        $favorites = [];
        foreach ($this->buildManagerFavoriteLinks(true) as $favorite) {
            $pageID = (int) ($favorite['pageID'] ?? 0);
            $path = '';
            if ($pageID > 0) {
                $page = $this->getPageByID($pageID);
                if ($this->normalizer->isDashboardPage($page)) {
                    $path = $this->normalizer->getPagePath($page);
                }
            }

            $favorites[] = [
                'name' => (string) ($favorite['name'] ?? ''),
                'path' => $path,
            ];
        }

        return $favorites;
    }

    private function resolveImportedFavoriteItem($favorite, callable $canImportPage)
    {
        if (!is_array($favorite)) {
            return;
        }

        $page = null;
        $path = trim((string) ($favorite['path'] ?? ''));
        if ($path !== '' && ($path === '/dashboard' || str_starts_with($path, '/dashboard/'))) {
            $page = Page::getByPath($path);
        }

        if ($this->normalizer->isDashboardPage($page) && $canImportPage($page)) {
            return [
                'name' => (string) $page->getCollectionName(),
                'url' => $this->normalizer->getDashboardFavoriteUrlFromPath($this->normalizer->getPagePath($page)),
                'pageID' => (int) $page->getCollectionID(),
                'isActive' => false,
                'children' => [],
            ];
        }
    }

    public function getFavoriteSelectionKey($pageID, $url, $name)
    {
        return hash('sha256', (int) $pageID . '|' . (string) $url . '|' . (string) $name);
    }

    public function getFavoriteSelectionKeyFromItem(array $item)
    {
        return $this->getFavoriteSelectionKey(
            $this->getFavoriteItemPageID($item),
            $this->getFavoriteItemUrl($item),
            $this->getFavoriteItemName($item)
        );
    }

    public function getCurrentUserDashboardFavoriteItems()
    {
        $user = new User();
        if (!$user->isRegistered()) {
            return [];
        }

        $items = $this->getUserStoredFavoriteItems($user);
        if ($items !== null) {
            return $items;
        }

        return $this->getDefaultFavoriteItems();
    }

    public function saveCurrentUserDashboardFavoriteItems(array $items)
    {
        $user = new User();
        $user->saveConfig('DASHBOARD_FAVORITES', json_encode($this->normalizeItems($items)));
        $this->clearFavoritesCache();
    }

    public function removeCurrentUserOrphanedFavorites()
    {
        $user = new User();
        if (!$user->isRegistered()) {
            return 0;
        }

        // Only clean explicitly stored favorites; do not persist the defaults.
        $items = $this->getUserStoredFavoriteItems($user);
        if (empty($items)) {
            return 0;
        }

        $removed = 0;
        $filtered = $this->filterOrphanedFavoriteItems($items, $removed);
        if ($removed > 0) {
            $this->saveCurrentUserDashboardFavoriteItems($filtered);
        }

        return $removed;
    }

    private function filterOrphanedFavoriteItems(array $items, &$removed)
    {
        $filtered = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $filtered[] = $item;
                continue;
            }

            $children = !empty($item['children']) && is_array($item['children'])
                ? $this->filterOrphanedFavoriteItems($item['children'], $removed)
                : [];
            $pageID = $this->getFavoriteItemPageID($item);
            $path = $this->normalizer->sanitizeFavoriteUrl($this->getFavoriteItemUrl($item));
            $page = $this->getFavoritePage($pageID, $path);
            // Permission failures and other page errors are not proof of deletion.
            if ($page instanceof Page && $page->isError(COLLECTION_NOT_FOUND)) {
                $removed++;
                foreach ($children as $child) {
                    $filtered[] = $child;
                }
                continue;
            }

            if (!empty($item['children']) && is_array($item['children'])) {
                $item['children'] = $children;
            }
            $filtered[] = $item;
        }

        return $filtered;
    }

    public function addCurrentUserDashboardPageFavorite(Page $page)
    {
        if ($this->getCurrentUserID() <= 0) {
            return [
                'success' => false,
                'message' => t('You must be logged in to update dashboard favorites.'),
            ];
        }

        $pageID = (int) $page->getCollectionID();
        $items = $this->getCurrentUserDashboardFavoriteItems();
        $name = (string) $page->getCollectionName();
        $url = $this->normalizer->getDashboardFavoriteUrlFromPath($this->normalizer->getPagePath($page));
        $favoriteItem = [
            'name' => $name,
            'url' => $url,
            'pageID' => $pageID,
            'isActive' => false,
            'children' => [],
        ];
        $selectionKey = $this->getFavoriteSelectionKeyFromItem($favoriteItem);

        foreach ($this->normalizer->flattenItems($items) as $item) {
            if ($this->getFavoriteItemPageID($item) === $pageID || $this->getFavoriteSelectionKeyFromItem($item) === $selectionKey) {
                return [
                    'success' => false,
                    'message' => t('That dashboard page is already in your favorites.'),
                ];
            }
        }

        $items[] = $favoriteItem;

        $this->saveCurrentUserDashboardFavoriteItems($items);

        return [
            'success' => true,
            'message' => t('Added "%s" to your dashboard favorites.', $name),
            'name' => $name,
        ];
    }

    public function removeCurrentUserDashboardPageFavorite($pageID)
    {
        if ($this->getCurrentUserID() <= 0) {
            return [
                'success' => false,
                'message' => t('You must be logged in to update dashboard favorites.'),
            ];
        }

        $page = $this->getPageByID((int) $pageID);
        if (!$this->normalizer->isDashboardPage($page)) {
            return [
                'success' => false,
                'message' => t('Invalid dashboard page selected.'),
            ];
        }

        $removed = 0;
        $filtered = $this->filterFavoriteItemsByPageID($this->getCurrentUserDashboardFavoriteItems(), (int) $pageID, $removed);
        if ($removed <= 0) {
            return [
                'success' => false,
                'message' => t('That dashboard page is not in your favorites.'),
            ];
        }

        $this->saveCurrentUserDashboardFavoriteItems($filtered);

        return [
            'success' => true,
            'message' => t('Removed "%s" from your dashboard favorites.', (string) $page->getCollectionName()),
        ];
    }

    public function removeCurrentUserDashboardFavorites(array $selectedKeys)
    {
        $selected = array_fill_keys($selectedKeys, true);
        $items = $this->getCurrentUserDashboardFavoriteItems();
        if ($this->getCurrentUserID() <= 0 || empty($items)) {
            return [
                'removed' => 0,
            ];
        }

        $removed = 0;
        $filtered = $this->filterFavoriteItems($items, $selected, $removed);
        if ($removed > 0) {
            $this->saveCurrentUserDashboardFavoriteItems($filtered);
        }

        return [
            'removed' => $removed,
        ];
    }

    public function reorderCurrentUserDashboardFavorites(array $favoriteKeys)
    {
        $items = $this->getCurrentUserDashboardFavoriteItems();
        if ($this->getCurrentUserID() <= 0 || empty($items)) {
            return [
                'success' => false,
                'message' => t('The favorites list is empty.'),
            ];
        }

        $submittedKeys = [];
        foreach ($favoriteKeys as $favoriteKey) {
            $favoriteKey = (string) $favoriteKey;
            if ($favoriteKey === '' || isset($submittedKeys[$favoriteKey])) {
                return [
                    'success' => false,
                    'message' => t('Invalid favorite order.'),
                ];
            }

            $submittedKeys[$favoriteKey] = true;
        }

        $favoritesByKey = [];
        foreach ($this->normalizer->flattenItems($items) as $item) {
            if (!$this->hasFavoriteSelectionIdentity($item)) {
                continue;
            }

            $favoritesByKey[$this->getFavoriteSelectionKeyFromItem($item)] = $item;
        }

        $ordered = [];
        foreach (array_keys($submittedKeys) as $selectionKey) {
            if (!isset($favoritesByKey[$selectionKey])) {
                return [
                    'success' => false,
                    'message' => t('Invalid favorite order.'),
                ];
            }

            $ordered[] = $favoritesByKey[$selectionKey];
        }

        foreach ($favoritesByKey as $selectionKey => $item) {
            if (!isset($submittedKeys[$selectionKey])) {
                $ordered[] = $item;
            }
        }

        $this->saveCurrentUserDashboardFavoriteItems($ordered);

        return [
            'success' => true,
            'message' => '',
        ];
    }

    public function moveCurrentUserDashboardFavorite($favoriteKey, $direction)
    {
        $items = $this->getCurrentUserDashboardFavoriteItems();
        if ($this->getCurrentUserID() <= 0 || empty($items)) {
            return [
                'success' => false,
                'message' => t('The favorites list is empty.'),
            ];
        }

        $favoriteKey = (string) $favoriteKey;
        if ($favoriteKey === '' || !in_array($direction, ['up', 'down'], true)) {
            return [
                'success' => false,
                'message' => t('Invalid favorite order.'),
            ];
        }

        $ordered = [];
        $currentIndex = null;
        foreach ($this->normalizer->flattenItems($items) as $item) {
            if (!$this->hasFavoriteSelectionIdentity($item)) {
                continue;
            }

            $ordered[] = $item;
            if ($this->getFavoriteSelectionKeyFromItem($item) === $favoriteKey) {
                $currentIndex = count($ordered) - 1;
            }
        }

        if ($currentIndex === null) {
            return [
                'success' => false,
                'message' => t('Invalid favorite order.'),
            ];
        }

        $targetIndex = $direction === 'up' ? $currentIndex - 1 : $currentIndex + 1;
        if (!isset($ordered[$targetIndex])) {
            return [
                'success' => true,
                'message' => '',
            ];
        }

        $current = $ordered[$currentIndex];
        $ordered[$currentIndex] = $ordered[$targetIndex];
        $ordered[$targetIndex] = $current;
        $this->saveCurrentUserDashboardFavoriteItems($ordered);

        return [
            'success' => true,
            'message' => '',
        ];
    }

    private function getResolvedFavoriteItems()
    {
        $favorites = [];
        foreach ($this->normalizer->flattenItems($this->getCurrentUserDashboardFavoriteItems()) as $item) {
            $pageID = $this->getFavoriteItemPageID($item);
            $urlPath = $this->normalizer->sanitizeFavoriteUrl($this->getFavoriteItemUrl($item));
            $page = $this->getFavoritePage($pageID, $urlPath);
            $pagePath = $this->normalizer->isDashboardPage($page) ? $this->normalizer->getPagePath($page) : '';

            $favorites[] = [
                'pageID' => $pageID,
                'page' => $page,
                'pagePath' => $pagePath,
                'name' => $this->getFavoriteItemName($item),
                'url' => $this->getFavoriteItemUrl($item),
                'urlPath' => $urlPath,
                'isAvailable' => $pagePath !== '' && $this->canViewPage($page),
            ];
        }

        return $favorites;
    }

    private function getFavoritePage($pageID, $urlPath)
    {
        if ($pageID > 0) {
            return $this->getPageByID($pageID);
        }
        if ($urlPath === null) {
            // No usable page ID or dashboard URL: return null without a page lookup.
            return;
        }
        if (!array_key_exists($urlPath, $this->pagePathCache)) {
            $this->pagePathCache[$urlPath] = Page::getByPath($urlPath);
        }

        return $this->pagePathCache[$urlPath];
    }

    private function getPageByID($pageID)
    {
        $pageID = (int) $pageID;
        if ($pageID <= 0) {
            return;
        }

        if (!array_key_exists($pageID, $this->pageCache)) {
            $this->pageCache[$pageID] = Page::getByID($pageID);
        }

        return $this->pageCache[$pageID];
    }

    private function hasFavoriteSelectionIdentity(array $item)
    {
        return $this->getFavoriteItemPageID($item) > 0 || $this->getFavoriteItemUrl($item) !== '';
    }

    private function getFavoriteItemPageID(array $item)
    {
        return (int) ($item['pageID'] ?? 0);
    }

    private function getFavoriteItemUrl(array $item)
    {
        return (string) ($item['url'] ?? '');
    }

    private function getFavoriteItemName(array $item)
    {
        return (string) ($item['name'] ?? '');
    }

    private function getCurrentUserID()
    {
        $user = new User();

        return (int) $user->getUserID();
    }

    private function filterFavoriteItems(array $items, array $selected, &$removed)
    {
        $filtered = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $filtered[] = $item;
                continue;
            }

            if (isset($selected[$this->getFavoriteSelectionKeyFromItem($item)])) {
                $removed++;
                continue;
            }

            if (!empty($item['children']) && is_array($item['children'])) {
                $item['children'] = array_values($this->filterFavoriteItems(
                    $item['children'],
                    $selected,
                    $removed
                ));
            }

            $filtered[] = $item;
        }

        return $filtered;
    }

    private function filterFavoriteItemsByPageID(array $items, $pageID, &$removed)
    {
        $filtered = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $filtered[] = $item;
                continue;
            }

            if ($this->getFavoriteItemPageID($item) === (int) $pageID) {
                $removed++;
                continue;
            }

            if (!empty($item['children']) && is_array($item['children'])) {
                $item['children'] = array_values($this->filterFavoriteItemsByPageID($item['children'], $pageID, $removed));
            }

            $filtered[] = $item;
        }

        return $filtered;
    }

    public function clearFavoritesCache()
    {
        try {
            $this->app->make(FavoritesNavigationCache::class)->clear();
        } catch (\Throwable $e) {
            // Cache clearing is best-effort after favorite changes.
        }
    }

    private function getUserStoredFavoriteItems(User $user)
    {
        $favorites = $user->config('DASHBOARD_FAVORITES');
        if ($favorites !== null && $favorites !== '') {
            $items = json_decode((string) $favorites, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($items)) {
                return $items;
            }
        }
    }

    private function getDefaultFavoriteItems()
    {
        try {
            $this->clearFavoritesCache();

            return json_decode(json_encode($this->app->make(FavoritesNavigationFactory::class)->createNavigation()), true) ?: [];
        } catch (\Throwable $e) {
            // Fall back to no favorites if Concrete cannot build the navigation.
            return [];
        }
    }

    private function isDashboardFavoritesManagerFavoriteItem(array $item, array $favoriteItem)
    {
        if ($this->normalizer->normalizeUrlPath($this->getFavoriteItemUrl($item)) === $this->managerPath) {
            return true;
        }

        if ($this->getFavoriteItemPageID($item) === $this->getFavoriteItemPageID($favoriteItem)) {
            return true;
        }

        return false;
    }

    private function removeDashboardFavoritesManagerFavoriteItems(array $items, $managerPageID, &$removed)
    {
        $filtered = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $path = $this->normalizer->normalizeUrlPath($this->getFavoriteItemUrl($item));
            $pageID = $this->getFavoriteItemPageID($item);
            if ($path === $this->managerPath || ($managerPageID > 0 && $pageID === $managerPageID)) {
                $removed = true;
                continue;
            }

            if (!empty($item['children']) && is_array($item['children'])) {
                $item['children'] = $this->removeDashboardFavoritesManagerFavoriteItems(
                    $item['children'],
                    $managerPageID,
                    $removed
                );
            }

            $filtered[] = $item;
        }

        return $filtered;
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
            // Permission failures should hide the page from search instead of breaking it.
            return false;
        }
    }
}
