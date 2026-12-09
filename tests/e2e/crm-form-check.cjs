// Browser check: address on the lead form and adding a course from inside it. THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch(); const page = await (await browser.newContext({ viewport: { width: 1280, height: 900 } })).newPage();
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  await page.goto(B + '/education/crm?new=lead'); await page.waitForSelector('#l-n'); await page.waitForTimeout(500);
  ok('address field present', (await page.$$('[data-testid=crm-address]')).length === 1);
  await page.click('[data-testid=crm-new-course]');
  await page.fill('#nc-n', 'Graphic Design E2E'); await page.fill('#nc-f', '4500');
  await page.click('[data-testid=crm-new-course-save]'); await page.waitForTimeout(800);
  const sel = await page.$eval('#l-c', (el) => el.options[el.selectedIndex].textContent);
  ok('new course is selected in the lead form', sel.includes('Graphic Design E2E'));
  await page.fill('#l-n', 'Addr Test'); await page.fill('#l-p', '01755512345'); await page.fill('[data-testid=crm-address]', 'Ramganj Bazar');
  await page.selectOption('#l-s', { index: 1 });
  await page.click('button[type=submit]:has-text("Save")'); await page.waitForURL('**/leads/**'); await page.waitForLoadState('networkidle');
  await page.waitForTimeout(800); const body = await page.textContent('body'); ok('lead page shows the address', body.includes('Ramganj Bazar')); await page.click('button:has-text("Course")').catch(() => {}); await page.waitForTimeout(500); ok('lead page shows the course', (await page.textContent('body')).includes('Graphic Design E2E'));
  await browser.close(); process.exit(failed ? 1 : 0);
})();
