<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Concrete\Core\Page\Page;
use Concrete\Core\User\User;
use Concrete\Package\DashboardFavoritesManager\Favorites\DashboardFavoriteNormalizer;
use Concrete\Package\DashboardFavoritesManager\Favorites\DashboardFavoritesReader;
use Concrete\Package\DashboardFavoritesManager\Favorites\DashboardFavoritesService;
use Concrete\Package\DashboardFavoritesManager\Search\DashboardPageAccess;
use Concrete\Package\DashboardFavoritesManager\Search\DashboardPageCatalog;
use Concrete\Package\DashboardFavoritesManager\Search\DashboardPageSearch;

$passed = 0;
function scenario($name, callable $test)
{
    global $passed;
    User::$items = [];
    User::$settings = [];
    User::$registered = true;
    User::$rawConfig = null;
    User::$writes = 0;
    Page::$idReads = Page::$pathReads = 0;
    Page::$pages = [
        1 => new Page(1, '/dashboard/current'),
        2 => new Page(2, '/dashboard/legacy'),
        3 => new Page(3, '/dashboard/private', false),
        4 => new Page(4, '/outside'),
        5 => new Page(5, '/dashboard/permission-error', 'throw'),
    ];
    $service = new DashboardFavoritesService(new stdClass(), '/dashboard/manager', new DashboardFavoriteNormalizer());
    try {
        $test($service);
    } catch (Throwable $e) {
        throw new RuntimeException($name . ': ' . $e->getMessage(), 0, $e);
    }
    $passed++;
    echo "PASS $name\n";
}

$validCases = [
    'page ID only' => ['pageID' => 1],
    'page ID and absolute URL' => ['pageID' => 1, 'url' => URL::to('/dashboard/current')],
    'page ID with old URL' => ['pageID' => 1, 'url' => '/dashboard/old'],
    'page ID with invalid URL' => ['pageID' => 1, 'url' => 'javascript:alert(1)'],
    'string page ID' => ['pageID' => '1'],
    'legacy relative URL' => ['url' => '/dashboard/current'],
    'legacy absolute URL' => ['url' => URL::to('/dashboard/current')],
    'legacy index.php URL' => ['url' => DIR_REL . '/index.php/dashboard/current'],
    'legacy zero ID' => ['pageID' => 0, 'url' => '/dashboard/current'],
    'legacy URL with query and fragment' => ['url' => '/dashboard/current?old=1#section'],
];
foreach ($validCases as $name => $item) {
    scenario($name, function ($service) use ($item) {
        User::$items = [$item];
        $toolbar = $service->getToolbarFavoriteLinks();
        $rows = $service->getManagerFavoriteLinks();
        check(count($toolbar) === 1 && count($rows) === 1, 'Valid favorite disappeared.');
        check($toolbar[0]['url'] === URL::to('/dashboard/current'), 'Toolbar used a stale URL.');
        check($rows[0]['url'] === URL::to('/dashboard/current') && !$rows[0]['isUnavailable'], 'Manager must link to the verified page.');
        check(User::$writes === 0, 'Read must not write user data.');
        check($rows[0]['selectionKey'] === $service->getFavoriteSelectionKeyFromItem($item), 'Stored identity changed during resolution.');
    });
}

$invalidCases = [
    'deleted page ID' => ['pageID' => 99, 'url' => '/dashboard/deleted'],
    'deleted ID with reused path' => ['pageID' => 99, 'url' => '/dashboard/current'],
    'deleted URL without ID' => ['url' => URL::to('/dashboard/deleted')],
    'deleted URL with zero ID' => ['pageID' => 0, 'url' => '/dashboard/deleted'],
    'non-dashboard page ID' => ['pageID' => 4, 'url' => '/dashboard/current'],
    'non-dashboard URL' => ['url' => '/outside'],
    'denied page ID' => ['pageID' => 3],
    'denied URL without ID' => ['url' => '/dashboard/private'],
    'permission exception by ID' => ['pageID' => 5],
    'permission exception by URL' => ['url' => '/dashboard/permission-error'],
    'javascript URL' => ['url' => 'javascript:alert(1)'],
    'data URL' => ['url' => 'data:text/html,test'],
    'malformed URL' => ['url' => 'http://[bad'],
    'control character in URL' => ['url' => "/dashboard/cur\nrent"],
    'dashboard prefix collision' => ['url' => '/dashboard-evil'],
];
foreach ($invalidCases as $name => $item) {
    scenario($name, function ($service) use ($item) {
        User::$items = [$item];
        check($service->getToolbarFavoriteLinks() === [], 'Unavailable favorite leaked into toolbar.');
        $rows = $service->getManagerFavoriteLinks();
        check(count($rows) === 1, 'Unavailable favorite must remain removable.');
        check($rows[0]['isUnavailable'] && $rows[0]['url'] === '', 'Unavailable favorite is clickable.');
        check($rows[0]['selectionKey'] === $service->getFavoriteSelectionKeyFromItem($item), 'Removal identity changed.');
        check($service->removeCurrentUserDashboardFavorites([$rows[0]['selectionKey']])['removed'] === 1, 'Cannot remove unavailable favorite.');
        check($service->getManagerFavoriteLinks() === [], 'Removed favorite reappeared.');
    });
}

scenario('empty favorites', function ($service) {
    check($service->getToolbarFavoriteLinks() === [] && $service->getManagerFavoriteLinks() === [], 'Empty list rendered favorites.');
});
scenario('guest reads and mutations', function ($service) {
    User::$registered = false;
    User::$items = [['pageID' => 1]];
    check($service->getToolbarFavoriteLinks() === [] && $service->getManagerFavoriteLinks() === [], 'Guest saw user favorites.');
    check(!$service->addCurrentUserDashboardPageFavorite(Page::$pages[1])['success'], 'Guest added a favorite.');
    check($service->removeCurrentUserDashboardFavorites(['x'])['removed'] === 0 && User::$writes === 0, 'Guest changed favorites.');
});
scenario('malformed stored JSON fallback', function ($service) {
    User::$rawConfig = '{broken';
    check($service->getToolbarFavoriteLinks() === [], 'Malformed JSON caused unsafe output.');
});
scenario('non-array entries and identity-free rows', function ($service) {
    User::$items = [null, false, 'junk', 12, [], ['name' => 'No identity'], ['pageID' => 1]];
    check(count($service->getManagerFavoriteLinks()) === 1 && count($service->getToolbarFavoriteLinks()) === 1, 'Junk affected valid favorites.');
});
scenario('duplicate favorite removal', function ($service) {
    User::$items = [['pageID' => 99, 'url' => '/dashboard/gone'], ['pageID' => 99, 'url' => '/dashboard/gone']];
    $rows = $service->getManagerFavoriteLinks();
    check(count($rows) === 1, 'Duplicate row displayed twice.');
    check($service->removeCurrentUserDashboardFavorites([$rows[0]['selectionKey']])['removed'] === 2, 'Duplicate orphan survived removal.');
});
scenario('canonical URL deduplication', function ($service) {
    User::$items = [['pageID' => 1, 'url' => '/dashboard/old'], ['url' => URL::to('/dashboard/current')]];
    check(count($service->getToolbarFavoriteLinks()) === 1, 'Canonical destination duplicated in toolbar.');
    check(count($service->getManagerFavoriteLinks()) === 2, 'Distinct stored identities were lost.');
});
scenario('nested children survive orphan parent', function ($service) {
    User::$items = [['pageID' => 99, 'children' => [['pageID' => 1], ['url' => '/dashboard/gone']]]];
    check(count($service->getManagerFavoriteLinks()) === 3, 'Nested rows disappeared.');
    check(array_column($service->getToolbarFavoriteLinks(), 'pageID') === [1], 'Orphan parent hid valid child.');
});
scenario('nested orphan removal preserves siblings', function ($service) {
    User::$items = [['children' => [['pageID' => 99], ['pageID' => 1]]]];
    $rows = $service->getManagerFavoriteLinks();
    check($service->removeCurrentUserDashboardFavorites([$rows[0]['selectionKey']])['removed'] === 1, 'Nested orphan not removed.');
    check(array_column($service->getManagerFavoriteLinks(), 'pageID') === [1], 'Valid sibling lost.');
});
scenario('unknown selection does not write', function ($service) {
    User::$items = [['pageID' => 1]];
    check($service->removeCurrentUserDashboardFavorites(['unknown'])['removed'] === 0 && User::$writes === 0, 'Unknown selection changed data.');
});
scenario('reorder valid and orphan favorites', function ($service) {
    User::$items = [['pageID' => 1], ['pageID' => 99, 'url' => '/dashboard/gone'], ['pageID' => 2]];
    $keys = array_reverse(array_column($service->getManagerFavoriteLinks(), 'selectionKey'));
    check($service->reorderCurrentUserDashboardFavorites($keys)['success'], 'Reorder failed.');
    check(array_column($service->getManagerFavoriteLinks(), 'pageID') === [2, 99, 1], 'Reorder lost or changed favorites.');
    check(count($service->getToolbarFavoriteLinks()) === 2, 'Reorder restored orphan link.');
});
scenario('invalid reorder does not write', function ($service) {
    User::$items = [['pageID' => 1]];
    $key = $service->getManagerFavoriteLinks()[0]['selectionKey'];
    check(!$service->reorderCurrentUserDashboardFavorites(['unknown'])['success'], 'Unknown key accepted.');
    check(!$service->reorderCurrentUserDashboardFavorites([$key, $key])['success'], 'Duplicate key accepted.');
    check(User::$writes === 0, 'Invalid reorder wrote data.');
});
scenario('move orphan up and down', function ($service) {
    User::$items = [['pageID' => 1], ['pageID' => 99]];
    $key = $service->getManagerFavoriteLinks()[1]['selectionKey'];
    check($service->moveCurrentUserDashboardFavorite($key, 'up')['success'], 'Move up failed.');
    $rows = $service->getManagerFavoriteLinks();
    check(array_column($rows, 'pageID') === [99, 1], 'Move up lost identity.');
    check($service->moveCurrentUserDashboardFavorite($rows[0]['selectionKey'], 'down')['success'], 'Move down failed.');
    check(array_column($service->getManagerFavoriteLinks(), 'pageID') === [1, 99], 'Move down lost identity.');
});
scenario('name fallback', function ($service) {
    User::$items = [['pageID' => 1, 'name' => ' ']];
    check($service->getToolbarFavoriteLinks()[0]['name'] === 'Page 1', 'Missing toolbar label.');
});
scenario('display order preserves the manual list, selection keys and export', function ($service) {
    Page::$pages[6] = new Page(6, '/dashboard/extra');
    User::$items = [
        ['pageID' => 1, 'name' => 'Page 10'],
        ['pageID' => 3, 'name' => 'Private'],
        ['pageID' => 2, 'name' => ''],
        ['pageID' => 6, 'name' => 'alpha'],
    ];
    $original = User::$items;
    $manual = $service->getManagerFavoriteLinks();
    $export = $service->getDashboardFavoriteExportPayload()['favorites'];
    check($service->getDisplayOrder() === 'manual' && User::$writes === 0, 'Manual must be the default without a write.');
    check($service->setDisplayOrder('asc'), 'Ascending order rejected.');
    $fresh = new DashboardFavoritesService(new stdClass(), '/dashboard/manager', new DashboardFavoriteNormalizer());
    check(array_column($fresh->getManagerFavoriteLinks(), 'pageID') === [6, 2, 1, 3], 'Wrong A-Z order after reload.');
    check(array_column($fresh->getToolbarFavoriteLinks(), 'pageID') === [6, 2, 1], 'Toolbar A-Z order or permissions changed.');
    check($fresh->getManagerFavoriteLinks()[1]['selectionKey'] === $manual[2]['selectionKey'], 'Name fallback changed selection identity.');
    check($fresh->getDashboardFavoriteExportPayload()['favorites'] === $export, 'Alphabetical view changed export.');
    check($fresh->setDisplayOrder('desc'), 'Descending order rejected.');
    check(array_column($fresh->getManagerFavoriteLinks(), 'pageID') === [3, 1, 2, 6], 'Wrong Z-A order.');
    check(array_column($fresh->getToolbarFavoriteLinks(), 'pageID') === [1, 2, 6], 'Toolbar Z-A order diverged.');
    check($fresh->setDisplayOrder('manual') && $fresh->getManagerFavoriteLinks() === $manual, 'Manual order was not restored.');
    check(User::$items === $original && User::$writes === 3, 'Changing the display order rewrote favorites.');
});
scenario('equal names use the entire path regardless of depth', function ($service) {
    Page::$pages[6] = new Page(6, '/dashboard/utenti');
    Page::$pages[7] = new Page(7, '/dashboard/archivio/2026/report');
    Page::$pages[8] = new Page(8, '/dashboard/archivio/2026/storico/annuale');
    User::$items = [
        ['pageID' => 8, 'name' => 'Report'],
        ['pageID' => 6, 'name' => 'Report'],
        ['pageID' => 7, 'name' => 'Report'],
        ['pageID' => 1, 'name' => 'Zebra'],
    ];
    foreach (['asc' => [7, 8, 6, 1], 'desc' => [1, 6, 8, 7], 'manual' => [8, 6, 7, 1]] as $order => $expected) {
        $service->setDisplayOrder($order);
        check(array_column($service->getManagerFavoriteLinks(), 'pageID') === $expected, "Wrong table path order for $order.");
        check(array_column($service->getToolbarFavoriteLinks(), 'pageID') === $expected, "Wrong toolbar path order for $order.");
    }
});
scenario('new favorites join the alphabetical view and append to manual order', function ($service) {
    User::$items = [['pageID' => 1, 'name' => 'Zebra']];
    $service->setDisplayOrder('asc');
    check($service->addCurrentUserDashboardPageFavorite(Page::$pages[2])['success'], 'Adding favorite failed.');
    check(array_column($service->getManagerFavoriteLinks(), 'pageID') === [2, 1], 'New favorite was not sorted.');
    check(array_column($service->getToolbarFavoriteLinks(), 'pageID') === [2, 1], 'New toolbar favorite was not sorted.');
    $service->setDisplayOrder('manual');
    check(array_column($service->getManagerFavoriteLinks(), 'pageID') === [1, 2], 'New favorite replaced manual order.');
});
scenario('invalid display order and guest writes are rejected', function ($service) {
    User::$settings[DashboardFavoritesService::DISPLAY_ORDER_KEY] = 'unknown';
    check($service->getDisplayOrder() === 'manual', 'Invalid saved order did not fall back to manual.');
    check(!$service->setDisplayOrder('unknown') && !$service->setDisplayOrder(['asc']), 'Invalid display order accepted.');
    User::$registered = false;
    check(!$service->setDisplayOrder('asc') && User::$writes === 0, 'Guest or invalid order wrote settings.');
});
scenario('cache permission follows page visibility and fails closed', function () {
    check(!DashboardPageAccess::canClearCache(), 'Missing cache page allowed.');
    $page = new Page(6, '/dashboard/system/optimization/clearcache');
    Page::$pages[6] = $page;
    check(DashboardPageAccess::canClearCache(), 'Visible cache page rejected.');
    $page->visible = false;
    check(!DashboardPageAccess::canClearCache(), 'Hidden cache page allowed.');
    $page->visible = 'throw';
    check(!DashboardPageAccess::canClearCache(), 'Failed permission check allowed cache clearing.');
});
scenario('catalog distinguishes direct pages from parent actions and rechecks access', function () {
    $catalog = new DashboardPageCatalog(new DashboardFavoriteNormalizer(), new DashboardPageSearch());
    Page::$pages[6] = new class(6, '/dashboard/reports') extends Page {
        public function getPageController()
        {
            return new class {
                public function edit()
                {
                    check(false, 'Looking up a dashboard action must not execute it.');
                }
            };
        }
    };
    $action = new Page(7, '/dashboard/reports/edit');
    $direct = new Page(8, '/dashboard/reports/summary');
    check(!$catalog->canAddFavorite($action), 'Parent action accepted as a direct favorite.');
    check($catalog->canAddFavorite($direct), 'Direct page rejected.');
    $direct->visible = false;
    check(!$catalog->canAddFavorite($direct), 'Cached route bypassed the permission check.');
    check(Page::$pathReads === 2, 'Repeated parent lookups for the same route.');
});
scenario('lookup cache within request', function ($service) {
    User::$items = [['url' => '/dashboard/current'], ['url' => '/dashboard/current'], ['pageID' => 2], ['pageID' => 2]];
    $service->getToolbarFavoriteLinks();
    $service->getManagerFavoriteLinks();
    check(Page::$idReads === 1 && Page::$pathReads === 1, 'Repeated page queries within one request.');
});
scenario('fresh request sees removed package', function ($service) {
    User::$items = [['url' => '/dashboard/current'], ['pageID' => 2]];
    check(count($service->getToolbarFavoriteLinks()) === 2, 'Initial pages unavailable.');
    Page::$pages = [];
    $fresh = new DashboardFavoritesService(new stdClass(), '/dashboard/manager', new DashboardFavoriteNormalizer());
    check($fresh->getToolbarFavoriteLinks() === [], 'Removed package retained live toolbar links.');
    check(count(array_filter($fresh->getManagerFavoriteLinks(), function ($row) { return $row['isUnavailable']; })) === 2, 'Fresh request did not mark orphans.');
});
scenario('add remove and duplicate prevention', function ($service) {
    check($service->addCurrentUserDashboardPageFavorite(Page::$pages[1])['success'], 'Add failed.');
    check(!$service->addCurrentUserDashboardPageFavorite(Page::$pages[1])['success'], 'Duplicate added.');
    check(count($service->getToolbarFavoriteLinks()) === 1, 'Added favorite not visible.');
    check($service->removeCurrentUserDashboardPageFavorite(1)['success'], 'Remove failed.');
    check($service->getToolbarFavoriteLinks() === [], 'Removed favorite still visible.');
});
scenario('export import round trip and unavailable report', function ($service) {
    User::$items = [['pageID' => 1, 'name' => 'Valid'], ['pageID' => 99, 'name' => 'Orphan']];
    $payload = $service->getDashboardFavoriteExportPayload();
    check($service->getImportPayloadFavorites($payload)['success'], 'Own export rejected.');
    User::$items = [];
    $report = $service->importDashboardFavorites($payload['favorites'], function ($page) { return $page->visible === true; });
    check($report['imported'] === 1 && $report['skippedInvalid'] === 1, 'Import counts wrong.');
    check(count($service->getToolbarFavoriteLinks()) === 1, 'Import restored an orphan.');
    check($service->importDashboardFavorites($payload['favorites'], function () { return true; })['skippedExisting'] === 1, 'Repeated import duplicated favorite.');
});
scenario('shared reader preserves stored names and checks visibility on every read', function ($service) {
    User::$items = [['pageID' => 1, 'name' => ''], ['pageID' => 3, 'name' => 'Hidden']];
    $reader = new DashboardFavoritesReader(new stdClass(), $service->getManagerPath(), new DashboardFavoriteNormalizer());
    check(array_column($reader->getToolbarFavoriteLinks(), 'pageID') === [1], 'Toolbar included a private page.');
    check($reader->getManagerFavoriteLinks()[0]['name'] === Page::$pages[1]->getCollectionName(), 'Display fallback was lost.');
    check(array_column($reader->getDashboardFavoriteExportPayload()['favorites'], 'name') === ['', 'Hidden'], 'Export substituted display labels.');
    Page::$pages[1]->visible = false;
    check($reader->getToolbarFavoriteLinks() === [], 'Cached page bypassed the permission check.');
    check(Page::$idReads === 2 && User::$writes === 0, 'Reading links repeated lookups or saved preferences.');
});
scenario('mixed import saves once and repeating it preserves the list', function ($service) {
    $payload = [];
    foreach ([1, 3, 2, 1] as $id) {
        $payload[] = ['path' => Page::$pages[$id]->getCollectionPath(), 'name' => 'Source label'];
    }
    $allowed = static function (Page $page) {
        return $page->visible === true;
    };
    $report = $service->importDashboardFavorites($payload, $allowed);
    check(array_column($report['rows'], 'status') === ['imported', 'unavailable', 'imported', 'existing'], 'Incorrect row statuses.');
    check(array_column(User::$items, 'pageID') === [1, 2] && User::$writes === 1, 'Import did not save both visible pages together.');
    $saved = User::$items;
    $repeat = $service->importDashboardFavorites($payload, $allowed);
    check($repeat['skippedExisting'] === 3 && $repeat['skippedInvalid'] === 1, 'Repeated import miscounted duplicates.');
    check(User::$items === $saved && User::$writes === 1, 'A duplicate import rewrote the list.');
});
scenario('import rejects invalid format and permissions', function ($service) {
    check(!$service->getImportPayloadFavorites(['format' => 'other', 'version' => 1, 'favorites' => []])['success'], 'Wrong format accepted.');
    check(!$service->getImportPayloadFavorites(['format' => 'dashboard_favorites_manager', 'version' => 99, 'favorites' => []])['success'], 'Wrong version accepted.');
    check(!$service->getImportPayloadFavorites(['format' => 'dashboard_favorites_manager', 'version' => 1, 'favorites' => 'bad'])['success'], 'Malformed list accepted.');
    $report = $service->importDashboardFavorites([['path' => '/dashboard/private'], ['path' => '/outside'], ['path' => '/dashboard/gone']], function ($page) { return $page->visible === true; });
    check($report['skippedInvalid'] === 3 && User::$writes === 0, 'Unavailable import changed data.');
});

scenario('automatic cleanup removes only missing pages', function ($service) {
    User::$items = [
        ['pageID' => 1, 'name' => 'Valid'],
        ['pageID' => 99, 'url' => '/dashboard/current', 'name' => 'Deleted ID with reused path'],
        ['url' => '/dashboard/gone', 'name' => 'Deleted legacy URL'],
        ['pageID' => 3, 'name' => 'Denied ID'],
        ['url' => '/dashboard/private', 'name' => 'Denied URL'],
        ['pageID' => 5, 'name' => 'Permission error'],
        ['pageID' => 4, 'name' => 'Outside dashboard'],
    ];
    check($service->removeCurrentUserOrphanedFavorites() === 2, 'Cleanup must remove only missing pages.');
    check(array_column(User::$items, 'name') === ['Valid', 'Denied ID', 'Denied URL', 'Permission error', 'Outside dashboard'], 'Existing favorites or order changed.');
    check(User::$writes === 1, 'Cleanup must save once.');
    check(count($service->getToolbarFavoriteLinks()) === 1, 'Toolbar did not use the cleaned list.');
    check(count($service->getManagerFavoriteLinks()) === 5, 'Manager did not use the cleaned list.');
    check($service->removeCurrentUserOrphanedFavorites() === 0 && User::$writes === 1, 'Clean favorites were saved again.');
});
scenario('automatic cleanup preserves nested valid favorites', function ($service) {
    User::$items = [
        ['pageID' => 99, 'children' => [['pageID' => 1], ['pageID' => 100]]],
        ['pageID' => 2, 'children' => [['url' => '/dashboard/gone'], ['pageID' => 3]]],
    ];
    check($service->removeCurrentUserOrphanedFavorites() === 3, 'Nested orphans not removed.');
    check(array_column(User::$items, 'pageID') === [1, 2], 'Valid favorites lost or reordered.');
    check(array_column(User::$items[1]['children'], 'pageID') === [3], 'Valid nested favorite lost.');
});
scenario('automatic cleanup empty and guest favorites do not write', function ($service) {
    check($service->removeCurrentUserOrphanedFavorites() === 0 && User::$writes === 0, 'Empty list was saved.');
    User::$registered = false;
    User::$items = [['pageID' => 99]];
    check($service->removeCurrentUserOrphanedFavorites() === 0 && User::$writes === 0, 'Guest favorites were changed.');
});
scenario('automatic cleanup does not materialize defaults or malformed data', function ($service) {
    foreach (['', '{broken', 'null'] as $raw) {
        User::$rawConfig = $raw;
        check($service->removeCurrentUserOrphanedFavorites() === 0 && User::$writes === 0, 'Missing or malformed settings were overwritten.');
    }
});
scenario('automatic cleanup preserves unknown page errors and invalid URLs', function ($service) {
    Page::$pages[6] = new Page(6, '/dashboard/unknown-error');
    Page::$pages[6]->error = 11;
    User::$items = [['pageID' => 6], ['url' => 'javascript:alert(1)'], ['url' => '/outside']];
    $before = User::$items;
    check($service->removeCurrentUserOrphanedFavorites() === 0 && User::$writes === 0, 'Uncertain data was deleted.');
    check(User::$items === $before, 'Uncertain data changed.');
});
scenario('automatic cleanup reuses page lookups for toolbar', function ($service) {
    User::$items = [['pageID' => 1], ['pageID' => 1], ['url' => '/dashboard/legacy'], ['url' => '/dashboard/legacy']];
    $service->removeCurrentUserOrphanedFavorites();
    $service->getToolbarFavoriteLinks();
    check(Page::$idReads === 1 && Page::$pathReads === 1, 'Cleanup and toolbar repeated page lookups.');
    check(User::$writes === 0, 'Clean list was saved.');
});
scenario('automatic cleanup persists an empty list after last orphan', function ($service) {
    User::$items = [['pageID' => 99]];
    check($service->removeCurrentUserOrphanedFavorites() === 1 && User::$items === [], 'Last orphan was not removed.');
    check($service->getToolbarFavoriteLinks() === [] && $service->getManagerFavoriteLinks() === [], 'Defaults reappeared after cleanup.');
});

echo "$passed scenarios passed (base path: " . (DIR_REL ?: '/') . ").\n";
