<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Favorites;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Page;

class DashboardFavoriteNormalizer
{
    public function normalizeUrlPath($url)
    {
        $path = (string) (parse_url((string) $url, PHP_URL_PATH) ?: '');
        if ($path === '') {
            return '';
        }

        $path = $this->stripApplicationBasePath($path);

        if (str_starts_with($path, '/index.php/')) {
            $path = substr($path, strlen('/index.php'));
        } elseif ($path === '/index.php') {
            $path = '/';
        }

        return $path;
    }

    private function stripApplicationBasePath($path)
    {
        $basePath = defined('DIR_REL') ? (string) DIR_REL : '';
        if ($basePath === '' || $basePath === '/') {
            return $path;
        }

        $basePath = '/' . trim($basePath, '/');
        if ($path === $basePath) {
            return '/';
        }

        return str_starts_with($path, $basePath . '/') ? substr($path, strlen($basePath)) : $path;
    }

    public function sanitizeFavoriteUrl($url)
    {
        $url = trim((string) $url);
        $invalid = $url === ''
            || preg_match('/[\x00-\x1F\x7F]/', $url)
            || preg_match('/^(?:javascript|data|vbscript):/i', $url);
        $path = $invalid ? '' : $this->normalizeUrlPath($url);

        return $path === '/dashboard' || str_starts_with($path, '/dashboard/') ? $path : null;
    }

    public function getDashboardFavoriteUrlFromPath($path)
    {
        return (string) \URL::to((string) $path);
    }

    public function getItemPageID(array $item)
    {
        return (int) ($item['pageID'] ?? 0);
    }

    public function getItemUrl(array $item)
    {
        return (string) ($item['url'] ?? '');
    }

    public function getItemName(array $item)
    {
        return (string) ($item['name'] ?? '');
    }

    public function hasSelectionIdentity(array $item)
    {
        return $this->getItemPageID($item) > 0 || $this->getItemUrl($item) !== '';
    }

    public function getSelectionKey($pageID, $url, $name)
    {
        return hash('sha256', (int) $pageID . '|' . (string) $url . '|' . (string) $name);
    }

    public function getSelectionKeyFromItem(array $item)
    {
        return $this->getSelectionKey(
            $this->getItemPageID($item),
            $this->getItemUrl($item),
            $this->getItemName($item)
        );
    }

    public function createItem(Page $page, $path = null)
    {
        return [
            'name' => (string) $page->getCollectionName(),
            'url' => $this->getDashboardFavoriteUrlFromPath($path ?? $this->getPagePath($page)),
            'pageID' => (int) $page->getCollectionID(),
            'isActive' => false,
            'children' => [],
        ];
    }

    public function normalizeItems(array $items)
    {
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $item['pageID'] = (int) ($item['pageID'] ?? 0);
            $path = $this->sanitizeFavoriteUrl($item['url'] ?? '');
            if ($path === null && $item['pageID'] > 0) {
                $page = Page::getByID($item['pageID']);
                if ($this->isDashboardPage($page)) {
                    $path = $this->getPagePath($page);
                }
            }
            $item['url'] = $path === null ? '' : $this->getDashboardFavoriteUrlFromPath($path);
            $item['name'] = (string) ($item['name'] ?? '');
            $item['isActive'] = (bool) ($item['isActive'] ?? false);

            if (!empty($item['children']) && is_array($item['children'])) {
                $item['children'] = $this->normalizeItems($item['children']);
            } else {
                $item['children'] = [];
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    public function flattenItems(array $items)
    {
        $flattened = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $flattened[] = $item;
            if (!empty($item['children']) && is_array($item['children'])) {
                $flattened = array_merge($flattened, $this->flattenItems($item['children']));
            }
        }

        return $flattened;
    }

    public function isDashboardPage($page)
    {
        if (!$page instanceof Page || $page->isError()) {
            return false;
        }

        $path = $this->getPagePath($page);

        return $path === '/dashboard' || str_starts_with($path, '/dashboard/');
    }

    public function getPagePath(Page $page)
    {
        return method_exists($page, 'getCollectionPath') ? (string) $page->getCollectionPath() : '';
    }
}
