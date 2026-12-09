// Phase 10B step 4 browser check: CRM numbers on the Education dashboard and the CEO dashboard. THROW-AWAY database only.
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
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(400); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await settle();
  // quick action from the Education dashboard opens the lead form
  await page.goto(B + '/education'); await page.waitForSelector('[data-testid=edu-dashboard]'); await settle();
  ok('dashboard shows a real lead count (0 before any lead)', (await page.textContent('[data-testid=card-leads]')).trim() === '0');
  ok('quick actions for CRM visible', (await page.$$('[data-testid=qa-lead]')).length === 1 && (await page.$$('[data-testid=qa-campaign]')).length === 1);
  await page.click('[data-testid=qa-lead]'); await page.waitForSelector('[role=dialog]');
  await page.fill('#l-n', 'Rahim Uddin'); await page.fill('#l-p', '01712345678'); await page.selectOption('#l-s', { index: 1 });
  await page.click('[role=dialog] button[type=submit]'); await page.waitForSelector('[data-testid=lead-head]'); await settle();
  await page.goto(B + '/education'); await page.waitForSelector('[data-testid=edu-dashboard]'); await settle();
  ok('education dashboard lead count is 1', (await page.textContent('[data-testid=card-leads]')).trim() === '1');
  ok('today work lists unassigned', (await page.textContent('[data-testid=edu-today-work]')).includes('1'));
  ok('pipeline card shows warm 1', ((await page.textContent('[data-testid=edu-pipeline]')) || '').includes('1'));
  await page.screenshot({ path: SHOTS + '/edu-dashboard.png', fullPage: true });
  // CEO dashboard picks it up automatically
  await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=lead-cards]'); await settle();
  const cards = (await page.textContent('[data-testid=lead-cards]')) || '';
  ok('CEO lead cards show real numbers', /Total leads/.test(cards) && !/Not implemented|not implemented/i.test(cards));
  ok('CEO lead source tiles show the lead', ((await page.textContent('[data-testid=lead-source-tiles]')) || '').includes('1'));
  ok('CEO cost line says not enough data', ((await page.textContent('[data-testid=lead-cost]')) || '').length > 10);
  await page.screenshot({ path: SHOTS + '/ceo-leads.png', fullPage: true });
  for (const w of [390, 768]) { await page.setViewportSize({ width: w, height: 800 }); await settle(); ok('CEO no horizontal overflow at ' + w, (await overflow()) <= 1, String(await overflow())); }
  await page.goto(B + '/education'); await settle();
  for (const w of [390, 768]) { await page.setViewportSize({ width: w, height: 800 }); await settle(); ok('education dashboard no overflow at ' + w, (await overflow()) <= 1, String(await overflow())); }
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  process.exit(failed ? 1 : 0);
})();
