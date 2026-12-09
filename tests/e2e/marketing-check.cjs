// Phase 10B step 3 browser check. Run only against a THROW-AWAY database (it creates records).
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
  const main = async () => (await page.textContent('main')) || '';
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await page.goto(B + '/education/marketing'); await page.waitForSelector('[data-testid=camp-new]'); await settle();
  ok('marketing page opens', (await main()).includes('Marketing campaigns'));
  ok('no cost per lead before any data', (await page.textContent('[data-testid=mk-cpl]')).trim() === '—');
  await page.click('[data-testid=camp-new]'); await page.waitForSelector('[role=dialog]');
  await page.fill('#m-n', 'Admission Boost'); await page.fill('#m-st', '2026-01-01'); await page.fill('#m-bu', '10000');
  await page.click('[data-testid=camp-save]'); await page.waitForSelector('[data-testid=camp-kpis]'); await settle();
  ok('campaign created and opened', (await main()).includes('Admission Boost') && (await main()).includes('CMP-00001'));
  await page.click('[data-testid=camp-active]'); await settle();
  ok('campaign started', (await main()).includes('Running'));
  await page.click('[data-testid=exp-add]'); await page.waitForSelector('[role=dialog]');
  await page.fill('#x-a', '1200');
  await page.selectOption('#x-ac', { index: 1 });
  await page.click('[data-testid=exp-save]'); await settle();
  ok('expense recorded and spent updated', (await page.textContent('[data-testid=c-spent]')).includes('1,200.00'));
  ok('expense listed with Accounts number', /TXN|EXP|-\d/.test(await main()));
  await page.screenshot({ path: SHOTS + '/campaign.png', fullPage: true });
  // Lead attached to the campaign
  await page.goto(B + '/education/crm'); await page.waitForSelector('[data-testid=add-lead]'); await settle();
  await page.click('[data-testid=add-lead]'); await page.waitForSelector('[role=dialog]');
  await page.fill('#l-n', 'Karim Hossain'); await page.fill('#l-p', '01811223344');
  await page.selectOption('#l-s', { index: 1 }); await page.selectOption('#l-cp', { index: 1 });
  await page.click('[role=dialog] button[type=submit]'); await page.waitForSelector('[data-testid=lead-head]'); await settle();
  await page.click('[data-testid=ptab-attribution]');
  ok('lead shows its campaign', (await main()).includes('CMP-00001'));
  await page.goto(B + '/education/marketing'); await page.waitForSelector('[data-testid=mk-kpis]'); await settle();
  ok('cost per lead appears with data', (await page.textContent('[data-testid=mk-cpl]')).includes('1,200.00'));
  ok('lead counted for the campaign', (await page.textContent('[data-testid=mk-leads]')).trim() === '1');
  await page.screenshot({ path: SHOTS + '/marketing.png', fullPage: true });
  for (const w of [390, 768]) { await page.setViewportSize({ width: w, height: 800 }); await settle(); ok('no horizontal overflow at ' + w, (await overflow()) <= 1, String(await overflow())); }
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  process.exit(failed ? 1 : 0);
})();
