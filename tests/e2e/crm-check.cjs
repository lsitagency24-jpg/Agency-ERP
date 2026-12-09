// Phase 10B CRM browser check. Run only against a THROW-AWAY database (it creates records).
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
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await page.goto(B + '/education/crm'); await page.waitForSelector('[data-testid=crm-tabs]'); await settle();
  ok('crm page opens', (await page.$$('[data-testid=crm-tabs]')).length === 1);
  ok('add buttons visible for CEO', (await page.$$('[data-testid=add-lead]')).length === 1);
  await page.click('[data-testid=tab-sources]'); await settle();
  ok('sources tab lists defaults', ((await page.textContent('main')) || '').includes('Facebook'));
  await page.click('[data-testid=add-lead]');
  await page.waitForSelector('[role=dialog]');
  const dlg = await page.textContent('[role=dialog]');
  ok('lead form opens', /Phone|ফোন/.test(dlg || ''));
  await page.screenshot({ path: SHOTS + '/crm-form.png' });
  await page.click('[role=dialog] button:has-text("Cancel")');
  for (const t of ['leads', 'visitors', 'followups', 'pipeline', 'overview']) { await page.click(`[data-testid=tab-${t}]`); await settle(); ok('tab ' + t + ' renders', ((await page.textContent('main')) || '').length > 20); }
  for (const w of [390, 768]) { await page.setViewportSize({ width: w, height: 800 }); await settle(); ok('no horizontal overflow at ' + w, (await overflow()) <= 1, String(await overflow())); }
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  process.exit(failed ? 1 : 0);
})();
