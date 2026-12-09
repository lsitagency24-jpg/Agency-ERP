// Browser check: period filter and serial lead list on the CRM overview. THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch(); const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const add = async (name, phone) => { await page.goto(B + '/education/crm?new=lead'); await page.waitForSelector('#l-n'); await page.fill('#l-n', name); await page.fill('#l-p', phone); await page.selectOption('#l-s', { index: 1 }); await page.click('button[type=submit]:has-text("Save")'); await page.waitForURL('**/leads/**'); };
  await add('First Entry', '01711000001'); await add('Second Entry', '01711000002');
  await page.goto(B + '/education/crm'); await page.waitForSelector('[data-testid=crm-entries]'); await page.waitForTimeout(800);
  const names = async () => (await page.$$eval('[data-testid=crm-entries] tbody tr td:nth-child(2)', (e) => e.map((x) => x.textContent.trim())));
  let n = await names(); ok('entries listed serially (oldest first)', n[0] === 'First Entry' && n[1] === 'Second Entry');
  await page.check('[data-testid=entries-newest]'); await page.waitForTimeout(800); n = await names(); ok('newest first toggle', n[0] === 'Second Entry');
  for (const p of ['today', 'week', 'month', 'year', 'all']) { await page.click(`[data-testid=period-${p}]`); await page.waitForTimeout(600); ok(`period ${p} shows 2 leads`, (await page.textContent('[data-testid=kpi-total]')).trim() === '2'); }
  ok('removed cards are gone', (await page.$$('[data-testid=kpi-rate],[data-testid=kpi-unassigned],[data-testid=kpi-enrolled]')).length === 0);
  ok('unknown source card hidden at 0', !(await page.textContent('[data-testid=crm-sources-chart]')).includes('Unknown'));
  await page.screenshot({ path: process.env.OUT || 'ov.png', fullPage: true });
  await browser.close(); process.exit(failed ? 1 : 0);
})();
