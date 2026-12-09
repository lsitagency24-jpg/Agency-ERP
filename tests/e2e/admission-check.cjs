// Browser check: course auto code, admission form (camera photo, fee/due, source), student profile and list. THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch({ args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] });
  const ctx = await browser.newContext({ viewport: { width: 1400, height: 1100 } }); await ctx.grantPermissions(['camera'], { origin: B }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  // course with automatic code and inline category
  await page.goto(B + '/education/courses'); await page.waitForSelector('[data-testid=add-course]'); await page.click('[data-testid=add-course]');
  ok('no code field on a new course', (await page.$('#k-c')) === null && (await page.$('[data-testid=auto-code]')) !== null);
  await page.fill('#k-n', 'MS Office Course'); await page.fill('#k-f', '4000'); await page.click('[data-testid=save-course]'); await page.waitForTimeout(900);
  ok('course saved with serial code', (await page.textContent('body')).includes('0001'));
  // admission
  await page.goto(B + '/education/admission'); await page.waitForSelector('[data-testid=adm-form]'); await page.waitForTimeout(600);
  await page.fill('[data-testid=adm-name]', 'Rahim Uddin'); await page.fill('[data-testid=adm-mobile]', '01711112222');
  await page.selectOption('[data-testid=adm-course]', { index: 1 }); await page.waitForTimeout(300);
  ok('fee fills from the course', (await page.inputValue('[data-testid=adm-fee]')) === '4000.00' || (await page.inputValue('[data-testid=adm-fee]')) === '4000');
  await page.fill('[data-testid=adm-paid]', '1000');
  ok('due is calculated', (await page.inputValue('[data-testid=adm-due]')) === '3000.00');
  await page.selectOption('[data-testid=adm-account]', { index: 1 });
  await page.selectOption('[data-testid=adm-source]', { index: 1 });
  await page.click('[data-testid=photo-camera]'); await page.waitForSelector('[data-testid=photo-video]'); await page.waitForTimeout(1200); await page.click('[data-testid=photo-snap]'); await page.waitForTimeout(500);
  ok('camera photo previewed', (await page.$('[data-testid=photo-preview]')) !== null);
  await page.click('[data-testid=adm-save]'); await page.waitForURL('**/education/students/*'); await page.waitForSelector('[data-testid=student-profile]'); await page.waitForTimeout(800);
  ok('profile shows name, serial id and money', (await page.textContent('[data-testid=stu-name]')).includes('Rahim') && (await page.textContent('[data-testid=stu-code]')) === 'LSITMS-0001'
    && (await page.textContent('[data-testid=stu-fee]')).includes('4,000') && (await page.textContent('[data-testid=stu-due]')).includes('3,000'));
  ok('photo shown on profile', (await page.$('[data-testid=stu-photo]')) !== null);
  await page.click('[data-testid=stu-collect]'); await page.fill('[data-testid=pay-amount]', '3000'); await page.selectOption('[data-testid=pay-account]', { index: 1 }); await page.click('[data-testid=pay-save]'); await page.waitForTimeout(1000);
  ok('due cleared after the next payment', (await page.textContent('[data-testid=stu-due]')).includes('0'));
  await page.screenshot({ path: process.env.OUT || 'adm.png', fullPage: true });
  await page.goto(B + '/education/students'); await page.waitForTimeout(800);
  ok('student listed', (await page.textContent('body')).includes('LSITMS-0001'));
  await page.goto(B + '/education/crm'); await page.waitForTimeout(1200);
  ok('CRM overview counts the admission source', (await page.textContent('body')).includes('Facebook'));
  ok('no page errors', errors.length === 0); if (errors.length) console.log(errors.join('\n'));
  await browser.close(); process.exit(failed ? 1 : 0);
})();
