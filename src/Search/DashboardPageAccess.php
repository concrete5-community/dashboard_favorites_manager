<?php

declare(strict_types=1);

namespace Concrete\Package\DashboardFavoritesManager\Search;

defined('C5_EXECUTE') or die('Access Denied.');

use Concrete\Core\Page\Page;

class DashboardPageAccess
{
    public static function canView($page)
    {
        if (!$page instanceof Page || $page->isError()) {
            return false;
        }

        try {
            return (bool) (new \Permissions($page))->canViewPage();
        } catch (\Throwable $e) {
            // Hide unavailable pages when the CMS cannot verify permissions.
            return false;
        }
    }

    public static function canClearCache()
    {
        return self::canView(Page::getByPath('/dashboard/system/optimization/clearcache'));
    }
}
