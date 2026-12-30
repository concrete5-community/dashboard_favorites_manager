<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Favorites;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Page;

class DashboardFavoritesTransfer
{
    private const EXPORT_FORMAT = 'dashboard_favorites_manager';

    private const EXPORT_VERSION = 1;

    private $normalizer;

    private $pages;

    public function __construct(DashboardFavoriteNormalizer $normalizer, DashboardFavoritePageResolver $pages)
    {
        $this->normalizer = $normalizer;
        $this->pages = $pages;
    }

    public function exportFavorites(array $links)
    {
        $favorites = [];
        foreach ($links as $favorite) {
            $favorites[] = [
                'name' => (string) ($favorite['name'] ?? ''),
                'path' => $this->pages->getDashboardPathByID($favorite['pageID'] ?? 0),
            ];
        }

        return [
            'format' => self::EXPORT_FORMAT,
            'version' => self::EXPORT_VERSION,
            'exportedAt' => gmdate('c'),
            'favorites' => $favorites,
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

    public function importFavorites(array $favorites, callable $canImportPage, array $items)
    {
        $existingPaths = [];
        $existingSelectionKeys = [];

        foreach ($this->normalizer->flattenItems($items) as $item) {
            $pageID = $this->normalizer->getItemPageID($item);
            $url = $this->normalizer->sanitizeFavoriteUrl($this->normalizer->getItemUrl($item)) ?? '';
            $name = $this->normalizer->getItemName($item);
            $existingPath = $this->pages->getDashboardPathByID($pageID);
            if ($existingPath !== '') {
                $existingPaths[$existingPath] = true;
            }
            $existingSelectionKeys[$this->normalizer->getSelectionKey($pageID, $url, $name)] = true;
        }

        $report = [
            'imported' => 0,
            'skippedExisting' => 0,
            'skippedInvalid' => 0,
            'message' => empty($favorites) ? t('No favorites found in the selected file.') : '',
            'rows' => [],
        ];

        foreach ($favorites as $favorite) {
            $resolved = $this->resolveImportedFavorite($favorite, $canImportPage);
            $item = $resolved['item'];
            $path = $resolved['path'];
            $row = ['name' => $resolved['name'], 'path' => $path];
            if ($item === null) {
                $report['skippedInvalid']++;
                $report['rows'][] = $row + [
                    'status' => 'unavailable',
                    'message' => t('Dashboard page not found or not visible.'),
                ];
                continue;
            }

            $selectionKey = $this->normalizer->getSelectionKeyFromItem($item);
            if (($path !== '' && isset($existingPaths[$path])) || isset($existingSelectionKeys[$selectionKey])) {
                $report['skippedExisting']++;
                $report['rows'][] = $row + [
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
            $report['imported']++;
            $report['rows'][] = $row + [
                'status' => 'imported',
                'message' => t('Imported.'),
            ];
        }

        return ['items' => $items, 'report' => $report];
    }

    private function resolveImportedFavorite($favorite, callable $canImportPage)
    {
        $favorite = is_array($favorite) ? $favorite : [];
        $name = trim((string) ($favorite['name'] ?? ''));
        $path = trim((string) ($favorite['path'] ?? ''));
        $page = null;
        if ($path !== '' && ($path === '/dashboard' || str_starts_with($path, '/dashboard/'))) {
            $page = Page::getByPath($path);
        }

        if (!$this->normalizer->isDashboardPage($page) || !$canImportPage($page)) {
            return ['item' => null, 'name' => $name, 'path' => $path];
        }

        $item = $this->normalizer->createItem($page);

        return [
            'item' => $item,
            'name' => $item['name'],
            'path' => $this->pages->getDashboardPathByID($item['pageID']),
        ];
    }
}
