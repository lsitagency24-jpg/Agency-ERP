// Browser check: the CEO sidebar lists company workspaces; each opens in a new tab. THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch(); const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } }); const page = await ctx.newPage();
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(500);
  const links = await page.$$('[data-testid=ws-company]');
  ok('CEO sidebar lists company workspace links', links.length >= 1);
  ok('other companies listed as Planned', (await page.$$('[data-testid=ws-planned]')).length >= 1);
  ok('opens in a new tab', (await links[0].getAttribute('target')) === '_blank');
  const [tab] = await Promise.all([ctx.waitForEvent('page'), links[0].click()]);
  await tab.waitForSelector('[data-testid=edu-dashboard]'); await tab.waitForLoadState('networkidle');
  ok('new tab shows the workspace menu with Back to main menu', (await tab.textContent('body')).includes('Back to main menu'));
  await browser.close(); process.exit(failed ? 1 : 0);
})();
