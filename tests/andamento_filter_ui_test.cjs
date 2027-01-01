const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '..');
const fixture = path.join(__dirname, 'andamento_route_fixture.php');
const php = process.env.PHP_BIN || 'php';
const modes = { all: 'main', ETF: 'etf', BTP: 'btp', AZIONE: 'azione', PAC: 'pac' };
const rendered = Object.fromEntries(Object.entries(modes).flatMap(([type, mode]) => [false, true].map((showFormer) => [
    type + showFormer,
    execFileSync(php, ['-d', 'extension=pdo_sqlite', fixture, mode, ...(showFormer ? ['former'] : [])], { encoding: 'utf8' }),
])));
const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    if (url.pathname === '/assets/style.css' || url.pathname === '/assets/andamento-extremes.js') {
        res.writeHead(200, { 'Content-Type': url.pathname.endsWith('.css') ? 'text/css' : 'text/javascript' });
        res.end(fs.readFileSync(path.join(root, url.pathname)));
        return;
    }
    const type = url.searchParams.get('asset_type') || 'all';
    const showFormer = url.searchParams.get('include_former') === '1';
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end('<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/style.css"></head><body><main class="container">' + (rendered[type + showFormer] || rendered['all' + showFormer]) + '</main></body></html>');
});

(async () => {
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;
    const browser = await chromium.launch({ headless: true, executablePath: process.env.BROWSER_BIN || undefined });
    try {
        for (const width of [2560, 1920, 1280, 768, 375]) {
            const page = await browser.newPage({ viewport: { width, height: 900 } });
            await page.goto(base + '/andamento.php');
            const mainBounds = await page.locator('main.container').boundingBox();
            assert(mainBounds.width >= width - 60, `contenuti sufficientemente larghi a ${width}px`);
            assert(mainBounds.x >= 10, `margine laterale leggibile a ${width}px`);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'nessuno scorrimento orizzontale della pagina');
            assert.equal(await page.locator('.andamento-extremes-table tbody tr').count(), 5);
            const quickFilters = page.getByRole('navigation', { name: 'Filtri rapidi per strumento' });
            const filters = quickFilters.getByRole('link');
            const includeFormer = page.locator('input[name="include_former"]');
            assert.equal(await page.locator('#andamentoAssetType').inputValue(), 'all');
            assert(!(await includeFormer.isChecked()), 'i titoli storici si mostrano su richiesta');
            assert.equal(await quickFilters.locator('[aria-current]').count(), 0);
            assert.equal(await page.locator('.andamento-quick-filters time').getAttribute('datetime'), '2026-11-17');
            assert.deepEqual((await filters.allTextContents()).map((s) => s.replace(/\s+/g, ' ').trim()), [
                'ETF 1 titolo EUR 350,00', 'Azioni 1 titolo EUR 125,00', 'BTP 3 titoli EUR 1.700,00', 'PAC 0 titoli EUR 0,00',
            ]);
            if (process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR) {
                fs.mkdirSync(process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR, { recursive: true });
                await page.screenshot({ path: path.join(process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR, `selettori-${width}.png`) });
            }
            await Promise.all([
                page.waitForURL('**/andamento.php?asset_type=ETF&year=2026'),
                quickFilters.getByRole('link', { name: /^ETF/ }).click(),
            ]);
            assert.equal(await page.locator('#andamentoAssetType').inputValue(), 'ETF');
            assert.equal(await quickFilters.getByRole('link', { name: /^ETF/ }).getAttribute('aria-current'), 'true');
            assert.equal(await quickFilters.getByRole('link', { name: /^BTP/ }).locator('strong').textContent(), 'EUR 1.700,00');
            assert.equal(await page.locator('.andamento-extremes-table tbody tr').count(), 1);
            assert((await page.locator('.andamento-extremes-table tbody').textContent()).includes('ETF test'));
            assert.equal(await page.locator('#andamentoTable thead tr:first-child th').count(), 2);
            assert((await page.locator('.andamento-export-actions a').getAttribute('href')).includes('asset_type=ETF'));
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
            assert(await page.locator('.andamento-table-wrap').evaluate((element) => element.scrollWidth <= element.clientWidth), 'un solo titolo non richiede scorrimento orizzontale');
            if (process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR) {
                fs.mkdirSync(process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR, { recursive: true });
                await page.screenshot({ path: path.join(process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR, `filtro-${width}.png`) });
            }
            await Promise.all([
                page.waitForURL('**/andamento.php?asset_type=ETF&include_former=1&year=2026'),
                includeFormer.check(),
            ]);
            assert(await includeFormer.isChecked());
            assert.equal(await page.locator('#andamentoTable thead tr:first-child th').count(), 3);
            assert.deepEqual(await page.locator('#andamentoTable .andamento-heading-title').allTextContents(), ['ETX', 'ETS']);
            assert((await page.locator('.andamento-extremes-table tbody').textContent()).includes('ETF uscito'));
            assert((await page.locator('.andamento-export-actions a').getAttribute('href')).includes('include_former=1'));
            if (process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR) {
                await page.screenshot({ path: path.join(process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR, `storico-${width}.png`) });
            }
            await Promise.all([
                page.waitForURL('**/andamento.php?asset_type=PAC&include_former=1&year=2026'),
                quickFilters.getByRole('link', { name: /^PAC/ }).click(),
            ]);
            assert.equal(await quickFilters.getByRole('link', { name: /^PAC/ }).getAttribute('aria-current'), 'true');
            assert((await page.locator('.andamento-extremes-table tbody').textContent()).includes('Fondo storico'));
            await Promise.all([
                page.waitForURL('**/andamento.php?asset_type=PAC&year=2026'),
                includeFormer.uncheck(),
            ]);
            assert(await page.getByText("Nessun titolo della categoria selezionata in portafoglio nell'ultimo snapshot.", { exact: false }).isVisible());
            await Promise.all([
                page.waitForURL('**/andamento.php?asset_type=BTP&year=2026'),
                page.locator('#andamentoAssetType').selectOption('BTP'),
            ]);
            assert.equal(await quickFilters.getByRole('link', { name: /^BTP/ }).getAttribute('aria-current'), 'true');
            const bonds = page.locator('#andamentoTable .andamento-heading-bond');
            assert.equal(await bonds.count(), 3);
            assert.deepEqual(await bonds.allTextContents(), ['BTP test', 'BTP-13GN27 VALORE SU', 'BTP-13GN27 VALSU CUM']);
            if (width === 375) {
                const wrapper = page.locator('.andamento-table-wrap');
                const sticky = page.locator('#andamentoTable tbody .sticky-col').first();
                const stickyHeader = page.locator('#andamentoTable thead .sticky-col');
                const before = await sticky.boundingBox();
                const headerBefore = await stickyHeader.boundingBox();
                const scrollLeft = await wrapper.evaluate((element) => { element.scrollLeft = 180; return element.scrollLeft; });
                const after = await sticky.boundingBox();
                const headerAfter = await stickyHeader.boundingBox();
                assert(scrollLeft > 0 && Math.abs(before.x - after.x) < 1, `data fissa durante lo scorrimento: scroll=${scrollLeft}, prima=${before.x}, dopo=${after.x}`);
                assert(Math.abs(headerBefore.x - headerAfter.x) < 1, 'intestazione Data fissa durante lo scorrimento');
            }
            if (process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR) {
                await page.screenshot({ path: path.join(process.env.ANDAMENTO_FILTER_SCREENSHOT_DIR, `obbligazioni-${width}.png`) });
            }
            await page.emulateMedia({ media: 'print' });
            assert.equal(await page.locator('#andamentoTable .sticky-col').first().evaluate((element) => getComputedStyle(element).position), 'static', 'colonna data non bloccata in stampa');
            assert(!(await quickFilters.isVisible()), 'selettori esclusi dalla stampa');
            await page.emulateMedia({ media: 'screen' });
            await Promise.all([
                page.waitForURL('**/andamento.php?asset_type=AZIONE&year=2026'),
                quickFilters.getByRole('link', { name: /^Azioni/ }).click(),
            ]);
            assert.equal(await page.locator('#andamentoAssetType').inputValue(), 'AZIONE');
            await page.goto(base + '/andamento.php');
            assert.equal(await page.locator('#andamentoAssetType').inputValue(), 'all');
            await page.close();
        }
        const fallback = await browser.newPage({ javaScriptEnabled: false });
        await fallback.goto(base + '/andamento.php');
        await fallback.locator('#andamentoAssetType').selectOption('BTP');
        await fallback.locator('input[name="include_former"]').check();
        await Promise.all([
            fallback.waitForURL('**/andamento.php?asset_type=BTP&include_former=1&year=2026'),
            fallback.getByRole('button', { name: 'Applica' }).click(),
        ]);
        assert((await fallback.locator('.andamento-extremes-table tbody').textContent()).includes('BTP storico'));
        await Promise.all([
            fallback.waitForURL('**/andamento.php?asset_type=ETF&include_former=1&year=2026'),
            fallback.getByRole('navigation', { name: 'Filtri rapidi per strumento' }).getByRole('link', { name: /^ETF/ }).click(),
        ]);
        assert.equal(await fallback.locator('#andamentoAssetType').inputValue(), 'ETF');
        await fallback.close();
        console.log('OK: filtro titoli detenuti/storici, selettori per categoria, desktop/mobile, data fissa e uso senza JavaScript.');
    } finally {
        await browser.close();
        await new Promise((resolve) => server.close(resolve));
    }
})().catch((error) => { console.error(error); server.close(); process.exitCode = 1; });
