<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Favorites;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Application\UserInterface\Dashboard\Navigation\FavoritesNavigationCache;
use Concrete\Core\Application\UserInterface\Dashboard\Navigation\FavoritesNavigationFactory;
use Concrete\Core\Localization\Localization;
use Concrete\Core\Page\Page;
use Concrete\Core\User\User;

/**
 * Read stored favorites and build the manager, toolbar and export views.
 */
class DashboardFavoritesReader
{
    public const DISPLAY_ORDER_KEY = 'DASHBOARD_FAVORITES_MANAGER_DISPLAY_ORDER';

    protected const DISPLAY_ORDERS = ['manual', 'asc', 'desc'];

    protected $app;

    protected $normalizer;

    protected $pages;

    protected $transfer;

    private $managerPath;

    public function __construct($app, $managerPath, DashboardFavoriteNormalizer $normalizer)
    {
        $this->app = $app;
        $this->managerPath = $managerPath;
        $this->normalizer = $normalizer;
        $this->pages = new DashboardFavoritePageResolver($normalizer);
        $this->transfer = new DashboardFavoritesTransfer($normalizer, $this->pages);
    }

    public function getManagerPath()
    {
        return $this->managerPath;
    }

    public function getDashboardFavoritesManagerFavoriteItem(Page $page)
    {
        return $this->normalizer->createItem($page, $this->managerPath);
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
        $compare = static function ($left, $right) use ($collator) {
            $comparison = $collator ? $collator->compare($left, $right) : false;

            return $comparison === false ? strnatcasecmp($left, $right) : $comparison;
        };
        $direction = $order === 'asc' ? 1 : -1;
        usort($links, static function (array $a, array $b) use ($compare, $direction) {
            $comparison = $compare($a['name'], $b['name']) ?: $compare($a['path'], $b['path']);

            return $direction * $comparison;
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
        foreach ($this->pages->resolveItems($this->getCurrentUserDashboardFavoriteItems()) as $favorite) {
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
        foreach ($this->pages->resolveItems($this->getCurrentUserDashboardFavoriteItems()) as $favorite) {
            if (!$this->normalizer->hasSelectionIdentity($favorite)) {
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
        // The export preserves stored names and manual order, even in an alphabetical view.
        return $this->transfer->exportFavorites($this->buildManagerFavoriteLinks(true));
    }

    public function getFavoriteSelectionKey($pageID, $url, $name)
    {
        return $this->normalizer->getSelectionKey($pageID, $url, $name);
    }

    public function getFavoriteSelectionKeyFromItem(array $item)
    {
        return $this->normalizer->getSelectionKeyFromItem($item);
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

    public function clearFavoritesCache()
    {
        try {
            $this->app->make(FavoritesNavigationCache::class)->clear();
        } catch (\Throwable $e) {
            // Cache clearing is best-effort after favorite changes.
        }
    }

    protected function getUserStoredFavoriteItems(User $user)
    {
        $favorites = $user->config('DASHBOARD_FAVORITES');
        if ($favorites !== null && $favorites !== '') {
            $items = json_decode((string) $favorites, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($items)) {
                return $items;
            }
        }
    }

    protected function getDefaultFavoriteItems()
    {
        try {
            $this->clearFavoritesCache();

            return json_decode(json_encode($this->app->make(FavoritesNavigationFactory::class)->createNavigation()), true) ?: [];
        } catch (\Throwable $e) {
            // Fall back to no favorites if Concrete cannot build the navigation.
            return [];
        }
    }
}
