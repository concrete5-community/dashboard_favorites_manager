(async function (page) {
    const failures = [];
    const errors = [];
    let checks = 0;
    const assert = (value, message) => {
        checks++;
        if (!value) failures.push(message);
    };
    const onError = error => errors.push(error.message);
    page.on('pageerror', onError);
    const baseUrl = 'http://127.0.0.1:8765/.tests/smoke_fixture.php';
    const searchUrl = '**/fixture-only/search_dashboard_pages*';
    const rows = () => page.locator('tr[data-favorite-key]');
    const toolbarRows = () => page.locator('.dashboard-favorites-toolbar-link-row');
    const arrowStyle = link => link.evaluate(el => {
        const style = getComputedStyle(el);
        return {background: style.backgroundColor, color: style.color};
    });
    const unavailableRows = () => rows().filter({hasText: 'Page unavailable'});
    const arrowAreas = () => rows().locator('.dashboard-favorites-manager-open-new-tab').evaluateAll(links => {
        return links.map(el => {
            const rect = el.getBoundingClientRect();
            const cell = el.closest('td').getBoundingClientRect();
            const path = el.previousElementSibling.getBoundingClientRect();
            return {
                center: rect.left + rect.width / 2,
                height: rect.height,
                gap: rect.left - path.right,
                square: Math.abs(rect.width - rect.height) < 1,
                fullHeight: Math.abs(rect.top - cell.top) <= 1 && Math.abs(rect.bottom - cell.bottom) <= 1
            };
        });
    });

    try {
        for (const width of [1280, 390]) {
            for (const theme of ['light', 'dark']) {
                const context = `${width}px ${theme}`;
                await page.setViewportSize({width, height: 900});
                await page.goto(baseUrl);
                await page.evaluate(theme => {
                    document.documentElement.setAttribute('data-bs-theme', theme);
                    document.body.setAttribute('data-theme', theme);
                }, theme);
                await rows().first().waitFor();
                assert(await rows().count() === 5, `${context}: missing rows`);
                assert(await unavailableRows().count() === 3, `${context}: missing unavailable labels`);
                assert(await unavailableRows().locator('a').count() === 0, `${context}: orphan is clickable`);
                const pathLink = rows().first().locator('.dashboard-favorites-manager-path-link');
                const arrow = rows().first().getByRole('link', {name: 'Open in new tab /dashboard/current', exact: true});
                assert(await pathLink.getAttribute('href') === 'https://example.test/index.php/dashboard/current', `${context}: stale URL`);
                assert(await pathLink.getAttribute('target') === null, `${context}: normal link changed target`);
                assert(await arrow.isVisible() && await arrow.getAttribute('href') === await pathLink.getAttribute('href'), `${context}: missing or mismatched arrow`);
                assert(await arrow.getAttribute('target') === '_blank' && await arrow.getAttribute('rel') === 'noopener noreferrer', `${context}: incorrect new-tab attributes`);
                const rowBackground = () => rows().first().evaluate(async row => {
                    await Promise.all(row.getAnimations({subtree: true}).map(animation => animation.finished));
                    return Array.from(row.cells, cell => getComputedStyle(cell).backgroundColor);
                });
                await page.mouse.move(1, 1);
                const idle = await rowBackground();
                await pathLink.hover();
                const highlighted = await rowBackground();
                assert(highlighted.every((color, i) => color !== idle[i]), `${context}: hovering the path did not highlight the row`);
                await arrow.hover({position: {x: 2, y: 2}});
                assert((await rowBackground()).every((color, i) => color === idle[i]), `${context}: arrow hover highlighted the row`);
                const managerHover = await arrowStyle(arrow);
                const managerLine = await arrow.evaluate(el => getComputedStyle(el.parentElement).boxShadow);
                assert(managerLine === 'none', `${context}: arrow hover added a line under the manager path`);
                const areas = await arrowAreas();
                assert(areas.length === 2 && Math.abs(areas[0].center - areas[1].center) < 1, `${context}: misaligned arrows`);
                assert(Math.min(...areas.map(area => area.gap)) === 10, `${context}: incorrect minimum arrow gap`);
                assert(areas[0].square && areas.every(area => area.fullHeight), `${context}: arrow should fill the height of the path cell`);
                assert(await toolbarRows().count() === 2, `${context}: toolbar includes orphans`);
                assert(await page.locator('.dashboard-favorites-manager-table img, .dashboard-favorites-manager-table script').count() === 0, `${context}: stored markup executed`);
                assert(await page.evaluate(() => !window.fixtureXss), `${context}: XSS marker set`);
                assert(await unavailableRows().locator('input[type=checkbox]').count() === 3, `${context}: orphan cannot be selected`);
                const remove = page.locator('[data-dashboard-favorites-remove]');
                assert(await remove.isDisabled(), `${context}: remove enabled without selection`);
                const orphan = rows().filter({hasText: 'Tiny File Manager'});
                await orphan.locator('input[type=checkbox]').check();
                assert(await remove.isEnabled(), `${context}: orphan selection did not enable removal`);
                await remove.click();
                assert(await page.locator('[data-dashboard-favorites-remove-confirm]').isVisible(), `${context}: confirmation not shown`);
                await page.locator('[data-dashboard-favorites-remove-confirm-no]').click();
                assert(await rows().count() === 5, `${context}: cancel removed rows`);
                const selectAll = width < 576
                    ? page.locator('[data-dashboard-favorites-select-all-mobile]')
                    : page.locator('#dashboard-favorites-manager-select-all');
                await selectAll.check();
                assert(await page.locator('.dashboard-favorites-manager-checkbox:checked').count() === 5, `${context}: select all failed`);
                await selectAll.uncheck();
                assert(await remove.isDisabled(), `${context}: unselect all failed`);
                const star = page.locator('[data-dashboard-favorites-toolbar-button]');
                await star.click();
                assert(await star.getAttribute('aria-expanded') === 'true', `${context}: toolbar did not open`);
                assert(await page.locator('.dashboard-favorites-toolbar-link-primary').count() === 2, `${context}: wrong menu links`);
                const newTab = page.locator('[data-dashboard-favorites-toolbar-open-new-tab]').first();
                assert(await newTab.getAttribute('target') === '_blank' && (await newTab.getAttribute('rel')).includes('noopener'), `${context}: new-tab behavior changed`);
                await newTab.hover();
                const menuHover = await arrowStyle(newTab);
                const menuLine = await newTab.evaluate(el => getComputedStyle(el.previousElementSibling).boxShadow);
                assert(managerHover.background === menuHover.background && managerHover.color === menuHover.color, `${context}: arrow hover differs from the star menu`);
                assert(menuLine !== 'none', `${context}: star menu lost its hover line`);
                await star.click();
                assert(await star.getAttribute('aria-expanded') === 'false', `${context}: toolbar did not close`);
                await page.evaluate(() => window.DashboardFavoritesManagerToolbarUpdate(window.fixtureRows));
                assert(await toolbarRows().count() === 2, `${context}: refresh restored orphan links`);
                await page.evaluate(() => {
                    const favorites = window.fixtureRows.map((row, index) => index === 1
                        ? {...row, path: '/dashboard/system/registration/password_requirements'}
                        : row);
                    window.dispatchEvent(new CustomEvent('dashboardFavoritesManager:favoritesChanged', {detail: {favorites}}));
                });
                assert(await unavailableRows().locator('a').count() === 0 && await unavailableRows().count() === 3, `${context}: table refresh restored orphan links`);
                assert(await rows().locator('a[target="_blank"]').count() === 2, `${context}: table refresh lost new-tab links`);
                const [short, longest] = await arrowAreas();
                assert(longest.fullHeight && (width < 576 ? longest.height > short.height : longest.square), `${context}: unexpected path wrapping`);
                assert(longest.gap === 10 && Math.abs(short.center - longest.center) < 1, `${context}: longest path did not align arrows`);
                assert(longest.center > areas[0].center, `${context}: arrow column did not expand`);
                await page.evaluate(() => window.dispatchEvent(new CustomEvent('dashboardFavoritesManager:favoritesChanged', {
                    detail: {favorites: window.fixtureRows}
                })));
                assert((await arrowAreas())[0].center === areas[0].center, `${context}: arrow column did not shrink`);
            }
        }

        await page.goto(baseUrl);
        let model = await page.evaluate(() => window.fixtureRows);
        let selectedKey;
        await page.route('**/fixture-only/remove_favorites', async route => {
            const posted = route.request().postData() || '';
            assert(posted.includes(selectedKey), 'AJAX removal lost the original selection key');
            model = model.filter(row => row.selectionKey !== selectedKey);
            await route.fulfill({json: {success: true, message: 'Removed fixture favorite.', favorites: model}});
        });
        const orphan = rows().filter({hasText: 'Tiny File Manager'});
        selectedKey = await orphan.getAttribute('data-favorite-key');
        await orphan.locator('input[type=checkbox]').check();
        await page.locator('[data-dashboard-favorites-remove]').click();
        await page.locator('[data-dashboard-favorites-remove-confirm-yes]').click();
        await page.waitForFunction(() => document.querySelectorAll('tr[data-favorite-key]').length === 4);
        assert(await rows().filter({hasText: 'Tiny File Manager'}).count() === 0, 'AJAX removal left the orphan row');
        assert(await toolbarRows().count() === 2, 'AJAX removal changed valid toolbar links');
        assert(await unavailableRows().count() === 2, 'AJAX removal lost unrelated unavailable rows');
        await page.unroute('**/fixture-only/remove_favorites');

        await page.goto(baseUrl);
        await page.route('**/fixture-only/remove_favorites', route => route.fulfill({status: 500, json: {message: 'Fixture removal failed.'}}));
        await rows().filter({hasText: 'Settings'}).locator('input[type=checkbox]').check();
        await page.locator('[data-dashboard-favorites-remove]').click();
        await page.locator('[data-dashboard-favorites-remove-confirm-yes]').click();
        await page.locator('[data-dashboard-favorites-overlay-message]').filter({hasText: 'Fixture removal failed.'}).waitFor();
        assert(await rows().count() === 5, 'Failed AJAX removal changed table');
        assert(await page.locator('[data-dashboard-favorites-remove]').isEnabled(), 'Failed AJAX removal left controls disabled');
        await page.unroute('**/fixture-only/remove_favorites');

        await page.setViewportSize({width: 390, height: 900});
        await page.goto(baseUrl);
        model = await page.evaluate(() => window.fixtureRows);
        await page.route('**/fixture-only/reorder_favorites', async route => {
            assert((route.request().postData() || '').includes(model[2].selectionKey), 'Mobile move lost orphan identity');
            [model[1], model[2]] = [model[2], model[1]];
            await route.fulfill({json: {success: true, favorites: model}});
        });
        await rows().filter({hasText: 'Tiny File Manager'}).locator('[data-dashboard-favorites-move=up]').click();
        await page.waitForFunction(() => !document.querySelector('[data-dashboard-favorites-reorder-busy]'));
        assert((await rows().nth(1).innerText()).includes('Tiny File Manager'), 'Mobile move did not move the orphan');
        assert(await unavailableRows().locator('a').count() === 0 && await toolbarRows().count() === 2, 'Mobile move restored orphan links');
        await page.unroute('**/fixture-only/reorder_favorites');

        await page.goto(baseUrl);
        const before = await rows().allTextContents();
        await page.route('**/fixture-only/reorder_favorites', route => route.fulfill({status: 500, json: {message: 'Fixture reorder failed.'}}));
        await page.evaluate(() => { window.ConcreteAlert = {error: error => { window.fixtureError = error.message; }}; });
        await rows().filter({hasText: 'Tiny File Manager'}).locator('[data-dashboard-favorites-move=up]').click();
        await page.waitForFunction(() => window.fixtureError === 'Fixture reorder failed.');
        assert(JSON.stringify(await rows().allTextContents()) === JSON.stringify(before), 'Failed mobile move did not restore order');
        assert(await rows().filter({hasText: 'Tiny File Manager'}).locator('[data-dashboard-favorites-move=up]').isEnabled(), 'Failed mobile move left controls disabled');
        await page.unroute('**/fixture-only/reorder_favorites');

        await page.evaluate(() => {
            window.DashboardFavoritesManagerToolbarUpdate([]);
            window.dispatchEvent(new CustomEvent('dashboardFavoritesManager:favoritesChanged', {detail: {favorites: []}}));
        });
        assert(await rows().count() === 0 && await toolbarRows().count() === 0, 'Empty state retained links');
        assert(await page.locator('.dashboard-favorites-manager-empty-favorites').isVisible(), 'Empty state message missing');

        // Hold both searches until a newer favorites list has reached the page and menu.
        await page.route(baseUrl, async route => {
            const response = await route.fetch();
            const search = {url: '/fixture-only/search_dashboard_pages', toggleUrl: '/fixture-only/toggle_dashboard_page', token: 'fixture'};
            const body = (await response.text()).replace('window.DashboardFavoritesManagerToolbar = {',
                'window.DashboardFavoritesManagerToolbar = {search: ' + JSON.stringify(search) + ',');
            await route.fulfill({response, body});
        }, {times: 1});
        const stalePages = [
            {id: 1, name: 'Test page A', path: '/dashboard/current', isFavorite: true},
            {id: 8, name: 'Test page B', path: '/dashboard/files', isFavorite: false},
        ];
        let release;
        const pending = new Promise(resolve => { release = resolve; });
        await page.route(searchUrl, async route => {
            await pending;
            await route.fulfill({json: {success: true, pages: stalePages}});
        });
        await page.goto(baseUrl);
        try {
            const managerRequest = page.waitForRequest(searchUrl);
            await page.locator('#dashboard-favorites-manager-page-search').fill('Test page');
            await managerRequest;
            const menuRequest = page.waitForRequest(searchUrl);
            await page.locator('[data-dashboard-favorites-toolbar-button]').press('Enter');
            await page.locator('.dashboard-favorites-toolbar-search-input').fill('Test page');
            await menuRequest;
            await page.evaluate(() => {
                const favorites = [{pageID: 8, name: 'Test page B', path: '/dashboard/files', url: '/dashboard/files'}];
                window.DashboardFavoritesManagerToolbarUpdate(favorites);
                window.dispatchEvent(new CustomEvent('dashboardFavoritesManager:favoritesChanged', {detail: {favorites}}));
            });
        } finally {
            release();
        }
        for (const [id, expected] of [[1, 'false'], [8, 'true']]) {
            const manager = page.locator(`[data-dashboard-page-id="${id}"] [data-dashboard-page-toggle]`);
            const menu = page.locator(`[data-dashboard-favorites-toolbar-search-page-id="${id}"] [data-dashboard-favorites-toolbar-search-toggle]`);
            assert(await manager.getAttribute('aria-pressed') === expected, 'Late page search reverted favorite ' + id);
            assert(await menu.getAttribute('aria-pressed') === expected, 'Late menu search reverted favorite ' + id);
        }
        assert(errors.length === 0, 'Browser JavaScript errors: ' + errors.join('; '));
        if (failures.length) throw new Error(failures.join('\n'));
        return {checks, status: 'passed', variants: ['desktop light', 'desktop dark', 'mobile light', 'mobile dark'], ajax: 'mocked responses; real jQuery and DFM scripts', errors};
    } finally {
        await page.unroute(searchUrl);
        await page.unroute('**/fixture-only/remove_favorites');
        await page.unroute('**/fixture-only/reorder_favorites');
        page.off('pageerror', onError);
    }
})
