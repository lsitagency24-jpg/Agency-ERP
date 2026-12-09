// Phase 10B step 4b browser check: reports, CSV, notifications, manager review. THROW-AWAY database only.
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (n, p, note = '') => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n + (note ? ' (' + note + ')' : '')); };
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, acceptDownloads: true });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error' && !/status of (4\d\d)/.test(m.text())) errors.push(m.text()); });
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(400); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await page.goto(B + '/education/crm?new=lead'); await page.waitForSelector('[role=dialog]');
  await page.fill('#l-n', '=HYPERLINK("http://x.test","click")'); await page.fill('#l-p', '01712345678'); await page.selectOption('#l-s', { index: 1 });
  await page.click('[role=dialog] button[type=submit]'); await page.waitForSelector('[data-testid=lead-head]'); await settle();
  // review: submit then approve (CEO can do both)
  await page.click('[data-testid=ptab-history]'); await page.waitForSelector('[data-testid=lead-review]');
  await page.click('[data-testid=rv-submit]'); await settle();
  ok('lead waits for review', ((await page.textContent('[data-testid=lead-review]')) || '').includes('Waiting for review'));
  await page.click('[data-testid=rv-approve]'); await settle();
  ok('lead approved with history', ((await page.textContent('[data-testid=rv-history]')) || '').includes('Approved'));
  // notifications: unassigned lead announces itself to the manager
  await page.goto(B + '/education/crm'); await page.waitForSelector('[data-testid=crm-bell]'); await settle();
  await page.click('[data-testid=crm-bell]'); await page.waitForSelector('[data-testid=crm-notes]');
  ok('notification for unassigned lead', ((await page.textContent('[data-testid=crm-notes]')) || '').includes('waiting for an owner'));
  await page.click('[data-testid=crm-readall]'); await settle();
  await page.click('[role=dialog] button:has-text("Cancel")');
  // reports
  await page.click('[data-testid=tab-reports]'); await page.waitForSelector('[data-testid=crm-reports]'); await settle();
  ok('source report shows the lead', ((await page.textContent('[data-testid=crm-reports]')) || '').includes('Conversion'));
  await page.selectOption('[data-testid=rep-key]', 'leads'); await settle();
  ok('lead report lists the lead', ((await page.textContent('[data-testid=crm-reports]')) || '').includes('HYPERLINK'));
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('[data-testid=rep-csv]')]);
  const p = await dl.path(); const csv = fs.readFileSync(p, 'utf8');
  ok('CSV downloaded', csv.includes('lead_no'));
  ok('CSV neutralises the formula', csv.includes("'=HYPERLINK") && !/(^|,|\n)"?=HYPERLINK/.test(csv));
  await page.screenshot({ path: SHOTS + '/reports.png', fullPage: true });
  for (const w of [390, 768]) { await page.setViewportSize({ width: w, height: 800 }); await settle(); ok('no horizontal overflow at ' + w, (await overflow()) <= 1, String(await overflow())); }
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  process.exit(failed ? 1 : 0);
})();
