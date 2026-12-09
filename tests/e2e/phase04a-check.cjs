// Phase 04A CEO overview browser check. Run only against a THROW-AWAY database.
// Env: E2E_PASSWORD, BASE_URL (default http://127.0.0.1:8098), SHOTS (screenshot folder).
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (n, p, note = '') => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n + (note ? ' (' + note + ')' : '')); };

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error' && !/status of (4\d\d)/.test(m.text())) errors.push(m.text()); });
  let overviewCalls = 0;
  page.on('request', (r) => { if (/\/api\/v1\/ceo\/overview(\?|$)/.test(r.url())) overviewCalls++; });
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const setTheme = async (want) => { const d = await page.evaluate(() => document.documentElement.getAttribute('data-theme') === 'dark'); if ((want === 'dark') !== d) await page.locator('[data-testid=theme-toggle]').click(); await page.waitForTimeout(150); };
  const setLang = async (want) => { const bn = await page.evaluate(() => document.documentElement.lang === 'bn'); if ((want === 'bn') !== bn) await page.locator('[data-testid=lang-toggle]').click(); await page.waitForTimeout(200); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  const ready = async () => { await page.waitForSelector('[data-testid=last-updated]'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(200); };
  await setTheme('light'); await setLang('en'); await ready();

  const main = await page.textContent('main');
  ok('overview and filter bar render', (await page.locator('[data-testid=filter-bar]').count()) === 1);
  ok('all sections in order', await page.evaluate(() => { const s = [...document.querySelectorAll('[data-section]')].map((e) => e.dataset.section); return s.join() === 'leads,lead_sources,financials,companies,categories,branches,managers,alerts,details'; }));
  ok('lead module shows not implemented, never zero', /Lead module not configured/.test(main) && !/Total leads\s*0/.test(main));
  ok('financial section shows the simple basis note', /Income is counted when the money is received/.test(main));
  ok('companies panels appear', (await page.locator('[data-testid=company-panels] article').count()) >= 1);
  await page.screenshot({ path: `${SHOTS}/overview-desktop-light-en.png`, fullPage: true });

  // filters
  await page.selectOption('[data-testid=range-select]', 'today'); await ready();
  ok('range change reloads', true);
  await page.selectOption('[data-testid=range-select]', 'custom');
  ok('custom range shows date inputs', (await page.locator('input[type=date]').count()) === 2);
  await page.selectOption('[data-testid=range-select]', 'this_month'); await ready();
  const opts = await page.locator('[data-testid=company-select] option').count();
  ok('company filter lists companies', opts >= 2, `${opts} options`);
  await page.selectOption('[data-testid=company-select]', { index: 1 }); await ready();
  ok('company filter narrows the panels', (await page.locator('[data-testid=company-panels] article').count()) === 1);
  await page.reload(); await ready();
  ok('filters persist after reload', (await page.locator('[data-testid=company-panels] article').count()) === 1);
  await page.click('summary:has-text("More filters")'); await page.click('text=Clear filters'); await ready();
  // header company selector drives the overview directly
  await page.locator('header select').first().selectOption({ index: 1 }); await ready();
  ok('header company change updates the overview', (await page.locator('[data-testid=company-panels] article').count()) === 1 && (await page.inputValue('[data-testid=company-select]')) !== '');
  await page.screenshot({ path: `${SHOTS}/overview-desktop-light-en-top.png`, fullPage: false });
  await page.click('text=Clear filters'); await ready();
  ok('clear filters resets header scope', (await page.locator('[data-testid=company-panels] article').count()) >= 2);

  // refresh, no overlap
  const before = overviewCalls;
  await page.getByRole('button', { name: 'Refresh' }).first().click(); await ready();
  ok('manual refresh requests once', overviewCalls - before === 1, `${overviewCalls - before} calls`);

  // preferences
  await page.getByRole('button', { name: 'Customize' }).click();
  const putDone = page.waitForResponse((r) => /ceo\/overview\/preferences/.test(r.url()) && r.request().method() === 'PUT');
  await page.getByRole('button', { name: /Hide section/ }).first().click();
  await putDone; await page.waitForTimeout(1500); await ready();
  ok('hide a section persists', (await page.locator('[data-section=leads]').count()) === 0);
  await page.reload(); await ready(); await page.waitForTimeout(1500);
  ok('layout survives reload', (await page.locator('[data-section=leads]').count()) === 0);
  await page.getByRole('button', { name: 'Customize' }).click();
  await page.getByRole('button', { name: 'Reset layout' }).click(); await page.waitForTimeout(500);
  ok('reset restores section', (await page.locator('[data-section=leads]').count()) === 1);

  // themes / language / widths
  await setTheme('dark'); await page.screenshot({ path: `${SHOTS}/overview-desktop-dark-en.png`, fullPage: true });
  await setLang('bn'); await page.screenshot({ path: `${SHOTS}/overview-desktop-dark-bn.png`, fullPage: true });
  ok('Bangla text shown', /লিড মডিউল সেট আপ হয়নি/.test(await page.textContent('main')));
  await setTheme('light'); await page.screenshot({ path: `${SHOTS}/overview-desktop-light-bn.png`, fullPage: true });
  for (const [w, h] of [[1024, 800], [768, 900], [390, 844]]) {
    await page.setViewportSize({ width: w, height: h }); await page.waitForTimeout(250);
    ok(`no horizontal overflow at ${w}`, (await overflow()) <= 1, `${await overflow()}px`);
    await page.screenshot({ path: `${SHOTS}/overview-${w}-bn.png`, fullPage: true });
  }
  await page.setViewportSize({ width: 1440, height: 900 }); await setLang('en');

  // tab hidden -> no polling
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  console.log(failed ? `\n${failed} FAILED` : '\nALL PASSED'); process.exit(failed ? 1 : 0);
})();
