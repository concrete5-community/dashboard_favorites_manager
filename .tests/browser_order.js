(async function (page) {
    let checks = 0;
    const check = (condition, message) => {
        checks++;
        if (!condition) throw new Error(message);
    };
    const errors = [];
    const onError = error => errors.push(error.message);
    const routePattern = '**/fixture-only/reorder_favorites';
    const selector = page.getByRole('combobox', {name: 'Favorites order'});
    const rows = page.locator('tr[data-favorite-key]');
    const names = rows.locator('.dashboard-favorites-manager-name-cell');
    const menu = page.locator('.dashboard-favorites-toolbar-link-primary');
    const moves = rows.locator('[data-dashboard-favorites-move]');
    const orphan = rows.filter({hasText: 'Tiny File Manager'}).locator('input[type=checkbox]');
    page.on('pageerror', onError);
    try {
        for (const width of [1280, 390]) {
            await page.setViewportSize({width, height: 900});
            await page.goto('http://127.0.0.1:8765/.tests/smoke_fixture.php');
            const manual = await page.evaluate(() => window.fixtureRows);
            const asc = manual.slice().sort((a, b) => a.name.localeCompare(b.name));
            const orders = {asc, desc: asc.slice().reverse(), manual};
            check(await selector.inputValue() === 'manual', 'Missing manual default');
            await orphan.check();
            for (const [order, favorites] of Object.entries(orders)) {
                let posted;
                await page.route(routePattern, async route => {
                    posted = route.request().postData();
                    await route.fulfill({json: {success: true, displayOrder: order, favorites}});
                }, {times: 1});
                await selector.selectOption(order);
                await page.waitForFunction(order => {
                    const select = document.querySelector('[data-dashboard-favorites-order]');
                    return !select.disabled && select.value === order;
                }, order);
                check(posted.includes('name="display_order"\r\n\r\n' + order) && posted.includes('name="ccm_token"\r\n\r\nfixture'), 'Wrong mode or missing token');
                check(!posted.includes('favorite_key'), 'Sorting overwrote the manual list');
                check(JSON.stringify(await names.allTextContents()) === JSON.stringify(favorites.map(row => row.name)), 'Wrong table order');
                check(JSON.stringify(await menu.allTextContents()) === JSON.stringify(favorites.filter(row => row.url).map(row => row.name)), 'Wrong star order');
                check(await orphan.isChecked(), 'Selection was lost');
                check(await moves.count() === (order === 'manual' ? manual.length * 2 : 0), 'Unexpected move controls');
                check(await page.locator('tbody[data-dashboard-favorites-sort-url]').count() === (order === 'manual' ? 1 : 0), 'Unexpected drag state');
            }
            await page.evaluate(() => { window.ConcreteAlert = {error: error => { window.fixtureError = error.message; }}; });
            await page.route(routePattern, route => route.fulfill({status: 400, json: {error: {message: 'Order rejected'}}}), {times: 1});
            await selector.selectOption('asc');
            await page.waitForFunction(() => window.fixtureError === 'Order rejected');
            check(await selector.isEnabled() && await selector.inputValue() === 'manual', 'Failed request left selector changed or disabled');
            check(await orphan.isChecked() && await moves.nth(1).isEnabled(), 'Failed request lost selection or disabled manual moves');
            check(JSON.stringify(await names.allTextContents()) === JSON.stringify(manual.map(row => row.name)), 'Failed request changed the list');
        }
        check(errors.length === 0, errors.join('\n'));
        return {checks, status: 'passed'};
    } finally {
        await page.unroute(routePattern);
        page.off('pageerror', onError);
    }
})
