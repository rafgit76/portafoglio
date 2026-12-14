const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '..');
const php = process.env.PHP_BIN || 'php';
const fixture = (mode) => execFileSync(php, ['-d', 'extension=pdo_sqlite', path.join(__dirname, 'economic_patrimony_ui_fixture.php'), mode]);
const output = fs.mkdtempSync(path.join(os.tmpdir(), 'portfolio-pne-'));
const alternateDashboards = new Map([
    ['/pending', 'dashboard-pending'],
    ['/mismatch', 'dashboard-mismatch'],
    ['/unconfirmed-credit', 'dashboard-unconfirmed-credit'],
    ['/no-credit', 'dashboard-no-credit'],
    ['/empty', 'dashboard-empty'],
]);
const pages = Object.fromEntries(['dashboard', 'dashboard-week', ...alternateDashboards.values(), 'history', 'history-detail', 'account'].map(mode => [mode, fixture(mode)]));
const assets = new Set(['/assets/style.css', '/assets/economic-patrimony.js', '/assets/vendor/chart.umd.min.js']);
const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://localhost');
    if (assets.has(url.pathname)) {
        res.setHeader('Content-Type', url.pathname.endsWith('.css') ? 'text/css' : 'text/javascript');
        return res.end(fs.readFileSync(path.join(root, url.pathname)));
    }
    const mode = url.pathname.includes('account_history.php')
        ? url.searchParams.has('view') ? 'history-detail' : 'history'
        : url.pathname.endsWith('/account.php') ? 'account' : url.searchParams.has('pne_period') ? 'dashboard-week'
            : alternateDashboards.get(url.pathname) ?? 'dashboard';
    res.setHeader('Content-Type', 'text/html; charset=utf-8');
    res.end(pages[mode]);
});

(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const url = `http://127.0.0.1:${server.address().port}`;
    let browser;
    try {
        assert.match(fixture('integration').toString(), /^OK:/);
        browser = await chromium.launch({ executablePath: process.env.BROWSER_BIN || undefined, headless: true });
        const errors = [];
        for (const width of [1600, 390, 320]) {
            const page = await browser.newPage({ viewport: { width, height: 1000 } });
            await page.route('**/*', route => route.request().url().startsWith(url) ? route.continue() : route.abort());
            page.on('pageerror', error => errors.push(error.message));
            await page.goto(url);
            assert.equal(await page.locator('.pne-headline-value').textContent(), 'EUR 154.570,35');
            const fineco = page.locator('.pne-summary-fineco');
            assert.equal(await fineco.locator('.pne-summary-value').textContent(), 'EUR 164.070,35');
            assert.match(await fineco.locator('.pne-summary-note').textContent(), /includere il fido accordato/);
            assert.match(await page.locator('.pne-summary-card').first().locator('.pne-summary-note').textContent(), /Al netto del fido accordato/);
            assert.equal(await page.locator('.pne-summary .status-pill').count(), 1);
            assert.equal(await page.locator('.pne-summary-review').count(), 0);
            assert.equal(await fineco.locator('.status-pill').count(), 0);
            assert.equal(await page.locator('#pne .pne-cards .card').count(), 4);
            const [pneBounds, finecoBounds] = await page.locator('.pne-summary-card').evaluateAll(cards => cards.map(card => card.getBoundingClientRect().toJSON()));
            if (width > 700) {
                assert.equal(pneBounds.top, finecoBounds.top, 'card affiancate su desktop');
                assert(finecoBounds.left >= pneBounds.right);
            } else {
                assert.equal(pneBounds.left, finecoBounds.left, 'card impilate su mobile');
                assert(finecoBounds.top >= pneBounds.bottom);
            }
            await page.locator('.pne-summary').screenshot({ path: path.join(output, `card-patrimonio-${width}.png`) });
            await page.waitForFunction(() => window.Chart?.getChart('pne-dashboard-chart'));
            assert.deepEqual(await page.evaluate(() => Chart.getChart('pne-dashboard-chart').data.datasets[0].data), [149700, null, 154586.60, 154570.35]);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `Dashboard deborda a ${width}px`);
            assert(await page.locator('#pne .actions-inline a').evaluateAll(links => links.every(link => link.getBoundingClientRect().right <= link.closest('#pne').getBoundingClientRect().right)), `Pulsanti tagliati a ${width}px`);
            await page.locator('#pne').screenshot({ path: path.join(output, `dashboard-${width}.png`) });
            if (width === 1600) await page.locator('#diversificazione-2027').screenshot({ path: path.join(output, 'diversificazione.png') });
            await page.getByRole('link', { name: '1 sett.' }).click();
            assert.equal(await page.locator('nav[aria-label="Periodo PNE"] [aria-current="true"]').textContent(), '1 sett.');
            await page.getByRole('link', { name: 'Storico patrimonio' }).click();
            assert.equal(await page.locator('.pne-compact-table thead th').count(), 8);
            assert.match(await page.locator('.pne-compact-table tbody tr').first().textContent(), /154\.570,35/);
            await page.locator('.pne-compact-table summary').filter({ hasText: 'DA VERIFICARE' }).click();
            assert.match(await page.locator('.pne-compact-table details[open]').textContent(), /0,63/);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `Archivio deborda a ${width}px`);
            if (width === 1600) await page.locator('.pne-compact-table').screenshot({ path: path.join(output, 'archivio.png') });
            await page.locator('#pne-history-view').selectOption('detail');
            await page.locator('#pne-history-status').selectOption('DA VERIFICARE');
            await page.getByRole('button', { name: 'Applica' }).click();
            assert.equal(await page.locator('.account-history-table tbody tr').count(), 1);
            await page.getByRole('link', { name: 'Dettaglio conto', exact: true }).click();
            assert(await page.getByRole('heading', { name: 'Capacita operativa' }).isVisible());
            assert.equal(await page.locator('canvas[id^="pne-account-"]').count(), 4);
            await page.waitForFunction(() => window.Chart?.getChart('pne-lombard-collateral'));
            assert.match(await page.locator('#credit-lombard-monitor').textContent(), /14\.250,30/);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `Conto deborda a ${width}px`);
            if (width === 1600) await page.screenshot({ path: path.join(output, 'conto.png'), fullPage: true });
            await page.getByRole('link', { name: 'Andamento patrimonio', exact: true }).click();
            assert.equal(await page.locator('.pne-compact-table thead th').count(), 8);
            await page.goto(url + '/pending');
            assert.equal(await page.locator('.pne-headline-value').textContent(), 'EUR 154.570,35');
            assert.equal(await page.locator('.pne-summary .status-pill').textContent(), 'PROVVISORIO');
            assert.equal(await fineco.locator('.pne-summary-value').textContent(), 'EUR 164.070,35');
            const review = page.locator('.pne-summary-review');
            assert.match(await review.locator('p').textContent(), /Operazioni in corso: EUR 200,95/);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `Card provvisoria deborda a ${width}px`);
            await page.locator('.pne-summary').screenshot({ path: path.join(output, `card-provvisoria-${width}.png`) });
            await review.locator('summary').click();
            assert.match(await review.locator('details[open] li').first().textContent(), /scarto EUR -200,95/);
            assert.deepEqual(await page.locator('#pne .pne-deltas dd').allTextContents(), ['N/D', 'N/D', 'N/D', 'N/D']);
            await page.waitForFunction(() => window.Chart?.getChart('pne-dashboard-chart'));
            assert.deepEqual(await page.evaluate(() => Chart.getChart('pne-dashboard-chart').data.datasets[0].data), [149700, null, 154586.60, null]);
            await page.close();
        }
        const page = await browser.newPage();
        await page.route('**/*', route => route.request().url().startsWith(url) ? route.continue() : route.abort());
        await page.goto(url + '/mismatch');
        assert.equal(await page.locator('.pne-headline-value').textContent(), 'EUR 154.570,35');
        assert.match(await page.locator('.pne-summary-review p').textContent(), /Saldo disponibile vs fido disponibile: scarto EUR 0,63/);
        await page.goto(url + '/unconfirmed-credit');
        assert.equal(await page.locator('.pne-summary .status-pill').textContent(), 'PROVVISORIO');
        assert.match(await page.locator('.pne-summary-card').first().locator('.pne-summary-note').textContent(), /sottrae tutto il fido accordato \(EUR 9\.500,00\)/);
        await page.goto(url + '/no-credit');
        assert.equal(await page.locator('.pne-headline-value').textContent(), 'N/D');
        assert.equal(await page.locator('.pne-summary .status-pill').textContent(), 'NON DISPONIBILE');
        assert.match(await page.locator('.pne-summary-review p').textContent(), /Fido incluso nel totale Fineco non dimostrato/);
        assert.equal(await page.locator('.pne-summary-fineco .pne-summary-value').textContent(), 'EUR 164.070,35');
        await page.goto(url + '/empty');
        assert.deepEqual(await page.locator('.pne-summary-value').allTextContents(), ['N/D', 'N/D']);
        assert(await page.getByRole('link', { name: 'Importa il patrimonio Fineco' }).isVisible());
        await page.close();
        assert.deepEqual(errors, []);
        console.log(`OK: dashboard, grafici con lacune, periodi, progetto 2027, archivio e filtro stato, Conto e garanzie. Screenshot: ${output}`);
    } finally {
        if (browser) await browser.close();
        await new Promise(resolve => server.close(resolve));
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
