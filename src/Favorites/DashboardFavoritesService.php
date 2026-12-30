<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Favorites;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Page;
use Concrete\Core\User\User;

class DashboardFavoritesService extends DashboardFavoritesReader
{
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

    public function setDisplayOrder($order)
    {
        $user = new User();
        if (!$user->isRegistered() || !in_array($order, self::DISPLAY_ORDERS, true)) {
            return false;
        }

        $user->saveConfig(self::DISPLAY_ORDER_KEY, $order);

        return true;
    }

    public function getImportPayloadFavorites(array $payload)
    {
        return $this->transfer->getImportPayloadFavorites($payload);
    }

    public function importDashboardFavorites(array $favorites, callable $canImportPage)
    {
        $result = $this->transfer->importFavorites($favorites, $canImportPage, $this->getCurrentUserDashboardFavoriteItems());
        if ($result['report']['imported'] > 0) {
            $this->saveCurrentUserDashboardFavoriteItems($result['items']);
        }

        return $result['report'];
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
            $pageID = $this->normalizer->getItemPageID($item);
            $path = $this->normalizer->sanitizeFavoriteUrl($this->normalizer->getItemUrl($item));
            $page = $this->pages->getFavoritePage($pageID, $path);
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

        $items = $this->getCurrentUserDashboardFavoriteItems();
        $favoriteItem = $this->normalizer->createItem($page);
        $pageID = $favoriteItem['pageID'];
        $name = $favoriteItem['name'];
        $selectionKey = $this->getFavoriteSelectionKeyFromItem($favoriteItem);

        foreach ($this->normalizer->flattenItems($items) as $item) {
            if ($this->normalizer->getItemPageID($item) === $pageID || $this->getFavoriteSelectionKeyFromItem($item) === $selectionKey) {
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

        $page = $this->pages->getPageByID((int) $pageID);
        if (!$this->normalizer->isDashboardPage($page)) {
            return [
                'success' => false,
                'message' => t('Invalid dashboard page selected.'),
            ];
        }

        $removed = 0;
        $filtered = $this->filterFavoriteItems($this->getCurrentUserDashboardFavoriteItems(), function (array $item) use ($pageID) {
            return $this->normalizer->getItemPageID($item) === (int) $pageID;
        }, $removed);
        $success = $removed > 0;
        if ($success) {
            $this->saveCurrentUserDashboardFavoriteItems($filtered);
        }

        return [
            'success' => $success,
            'message' => $success
                ? t('Removed "%s" from your dashboard favorites.', (string) $page->getCollectionName())
                : t('That dashboard page is not in your favorites.'),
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
        $filtered = $this->filterFavoriteItems($items, function (array $item) use ($selected) {
            return isset($selected[$this->getFavoriteSelectionKeyFromItem($item)]);
        }, $removed);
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

        $favoritesByKey = [];
        foreach ($this->normalizer->flattenItems($items) as $item) {
            if (!$this->normalizer->hasSelectionIdentity($item)) {
                continue;
            }

            $favoritesByKey[$this->getFavoriteSelectionKeyFromItem($item)] = $item;
        }

        $ordered = [];
        foreach ($favoriteKeys as $selectionKey) {
            $selectionKey = (string) $selectionKey;
            if ($selectionKey === '' || !isset($favoritesByKey[$selectionKey])) {
                return [
                    'success' => false,
                    'message' => t('Invalid favorite order.'),
                ];
            }

            $ordered[] = $favoritesByKey[$selectionKey];
            // A repeated key must fail just like an unknown key.
            unset($favoritesByKey[$selectionKey]);
        }

        foreach ($favoritesByKey as $item) {
            $ordered[] = $item;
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
        $ordered = [];
        $currentIndex = null;
        if ($favoriteKey !== '' && in_array($direction, ['up', 'down'], true)) {
            foreach ($this->normalizer->flattenItems($items) as $item) {
                if (!$this->normalizer->hasSelectionIdentity($item)) {
                    continue;
                }

                $ordered[] = $item;
                if ($this->getFavoriteSelectionKeyFromItem($item) === $favoriteKey) {
                    $currentIndex = count($ordered) - 1;
                }
            }
        }

        if ($currentIndex === null) {
            return [
                'success' => false,
                'message' => t('Invalid favorite order.'),
            ];
        }

        $targetIndex = $direction === 'up' ? $currentIndex - 1 : $currentIndex + 1;
        if (isset($ordered[$targetIndex])) {
            $current = $ordered[$currentIndex];
            $ordered[$currentIndex] = $ordered[$targetIndex];
            $ordered[$targetIndex] = $current;
            $this->saveCurrentUserDashboardFavoriteItems($ordered);
        }

        return [
            'success' => true,
            'message' => '',
        ];
    }

    private function getCurrentUserID()
    {
        $user = new User();

        return (int) $user->getUserID();
    }

    private function filterFavoriteItems(array $items, callable $matches, &$removed)
    {
        $filtered = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $filtered[] = $item;
                continue;
            }

            if ($matches($item)) {
                $removed++;
                continue;
            }

            if (!empty($item['children']) && is_array($item['children'])) {
                $item['children'] = array_values($this->filterFavoriteItems(
                    $item['children'],
                    $matches,
                    $removed
                ));
            }

            $filtered[] = $item;
        }

        return $filtered;
    }

    private function isDashboardFavoritesManagerFavoriteItem(array $item, array $favoriteItem)
    {
        if ($this->normalizer->normalizeUrlPath($this->normalizer->getItemUrl($item)) === $this->getManagerPath()) {
            return true;
        }

        if ($this->normalizer->getItemPageID($item) === $this->normalizer->getItemPageID($favoriteItem)) {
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

            $path = $this->normalizer->normalizeUrlPath($this->normalizer->getItemUrl($item));
            $pageID = $this->normalizer->getItemPageID($item);
            if ($path === $this->getManagerPath() || ($managerPageID > 0 && $pageID === $managerPageID)) {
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
}
