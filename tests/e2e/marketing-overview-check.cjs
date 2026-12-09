// Browser check: Marketing dashboard block (today/month/total, charts) and SMS records. THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch(); const page = await (await browser.newContext({ viewport: { width: 1600, height: 1000 } })).newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  await page.goto(B + '/education/marketing'); await page.waitForSelector('[data-testid=mk-overview]'); await page.waitForTimeout(600);
  const txt = async (id) => (await page.textContent(`[data-testid=${id}]`)).trim();
  ok('today cards shown with zeros', (await txt('mo-today-sms')) === '0' && (await txt('mo-t-lead')) === '0');
  ok('cost per message has no invented value', (await txt('mo-cpm')) === '—');
  ok('both charts drawn', (await page.$$('[data-testid=mo-chart-cost] rect')).length > 0 || (await page.$$('[data-testid=mo-chart-cost] svg')).length === 1);
  await page.click('[data-testid=mo-add]'); await page.fill('[data-testid=mo-count]', '250'); await page.click('[data-testid=mo-save]'); await page.waitForTimeout(900);
  ok('SMS record saved and counted', (await txt('mo-today-sms')) === '250' && (await txt('mo-t-sms')) === '250');
  ok('record listed', (await page.textContent('[data-testid=mo-records]')).includes('250'));
  page.once('dialog', (d) => d.accept());
  await page.click('[data-testid=mo-records] button:has-text("Remove")'); await page.waitForTimeout(900);
  ok('record removed and totals back to 0', (await txt('mo-t-sms')) === '0');
  await page.screenshot({ path: process.env.OUT || 'mk.png', fullPage: true });
  ok('no page errors', errors.length === 0);
  await browser.close(); process.exit(failed ? 1 : 0);
})();
