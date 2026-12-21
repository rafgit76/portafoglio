const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '..');
const php = (...args) => execFileSync(process.env.PHP_BIN || 'php', args, {
    cwd: root, encoding: 'utf8', env: { ...process.env, PORTFOLIO_BASE_PATH: '/' }
});
// Use the shared header and a synthetic dashboard without opening the real database.
const header = php('-r', 'require "lib/helpers.php"; include "partials/header.php"; session_destroy();');
const dashboard = php('-d', 'extension=pdo_sqlite', 'tests/economic_patrimony_ui_fixture.php', 'dashboard');
const html = header + dashboard.slice(dashboard.indexOf('<main')).replace(/^<main[^>]*>/, '');
const history = header + php('-d', 'extension=pdo_sqlite', 'tests/andamento_route_fixture.php', 'main') + '</main></body></html>';
const assets = new Set(['/assets/style.css', '/assets/theme.js', '/assets/vendor/chart.umd.min.js', '/assets/economic-patrimony.js']);

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.BROWSER_BIN || undefined });
    try {
        const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
        await context.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== 'http://portfolio.test') return route.abort();
            if (assets.has(url.pathname)) return route.fulfill({ path: path.join(root, url.pathname) });
            return route.fulfill({ contentType: 'text/html', body: url.pathname === '/andamento.php' ? history : html });
        });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const button = page.getByRole('button', { name: 'Tema scuro' });
        const state = () => page.evaluate(() => {
            const chart = Chart.getChart('pne-dashboard-chart');
            return {
                background: getComputedStyle(document.body).backgroundColor,
                ticks: chart.options.scales.y.ticks.color,
                line: chart.data.datasets[0].borderColor,
                points: chart.data.datasets[0].data
            };
        });
        await page.goto('http://portfolio.test/dashboard.php');
        const light = await state();
        assert.equal(await button.getAttribute('aria-pressed'), 'false');
        await button.press('Space');
        assert.equal(await button.getAttribute('aria-pressed'), 'true');
        const dark = await state();
        assert.notEqual(dark.background, light.background);
        assert.notEqual(dark.ticks, light.ticks);
        assert.notEqual(dark.line, light.line);
        assert.deepEqual(dark.points, light.points);
        await page.reload();
        assert.deepEqual(await state(), dark);
        assert(await page.evaluate(() => {
            const badge = document.querySelector('.status-pill-success');
            return getComputedStyle(badge).color === getComputedStyle(document.querySelector('.pos')).color;
        }));
        await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
        assert.equal((await state()).line, light.line);
        await page.emulateMedia({ media: 'print' });
        assert.equal(await button.isVisible(), false);
        assert.equal(await page.evaluate(() => getComputedStyle(document.body).backgroundColor), 'rgb(255, 255, 255)');
        await page.emulateMedia({ media: 'screen' });
        await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
        assert.deepEqual(await state(), dark);
        for (const width of [1280, 390, 320]) {
            await page.setViewportSize({ width, height: 860 });
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Overflow at ' + width);
        }
        const other = await context.newPage();
        await other.goto('http://portfolio.test/andamento.php');
        const extremes = () => other.evaluate(() => ['max', 'min'].map(type => {
            const cell = document.querySelector('.cell-' + type + '-hit .cell-main-value');
            return getComputedStyle(cell).color;
        }));
        const [max, min] = await extremes();
        assert.notEqual(max, min);
        await button.click();
        assert.deepEqual(await state(), light);
        await other.waitForSelector('.theme-toggle[aria-pressed="false"]');
        assert.notDeepEqual(await extremes(), [max, min]);
        await other.close();
        await page.addInitScript(() => Object.defineProperty(window, 'localStorage', {
            get() { throw new DOMException('Blocked', 'SecurityError'); }
        }));
        await page.reload();
        await button.click();
        assert.deepEqual(await state(), dark);
        assert.deepEqual(errors, []);
        console.log('OK: cambio tema, tastiera, persistenza, grafici, stampa, tabelle, schede, mobile e storage bloccato.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
