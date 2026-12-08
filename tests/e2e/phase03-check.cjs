// Phase 03 browser check. Needs a running app with two throw-away users:
//   ceo.e2e@example.test (group CEO) and mgr.e2e@example.test (company manager of LSIT-AGENCY).
// Env: E2E_PASSWORD, BASE_URL (default http://127.0.0.1:8099), SHOTS (output folder).
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8099';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (name, pass, note = '') => { if (!pass) failed++; console.log((pass ? 'PASS' : 'FAIL') + ' - ' + name + (note ? ' (' + note + ')' : '')); };

async function login(page, who, pw) {
  await page.goto(B + '/login'); await page.waitForLoadState('networkidle'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) {   // React may re-render once after load; make sure both values stuck
    await page.fill('#login', who); await page.fill('#password', pw);
    if ((await page.inputValue('#login')) === who && (await page.inputValue('#password')) === pw) break;
  }
  await page.click('button[type=submit]');
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 800 }, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
  const shot = (n, p = page) => p.screenshot({ path: `${SHOTS}/${n}.png`, fullPage: true });

  await login(page, 'ceo.e2e@example.test', PW); await page.waitForURL('**/ceo');
  // dashboard cards + nav
  await page.waitForSelector('[data-testid=people-cards]');
  ok('CEO dashboard shows people cards', true);
  const nav = await page.textContent('nav');
  ok('navigation lists Managers, Employees, Departments, Designations, User Management, Roles, Active Sessions',
    ['Managers', 'Employees', 'Departments', 'Designations', 'User Management', 'Roles and Permissions', 'Active Sessions'].every((x) => nav.includes(x)));
  await shot('30-ceo-dashboard');

  // users list
  await page.goto(B + '/users'); await page.waitForSelector('table');
  await page.waitForFunction(() => /\d/.test(document.querySelector('[data-testid=card-total]')?.textContent || ''));
  ok('user cards show real counts', true);
  await shot('31-users-list');

  // create user
  await page.click('a:has-text("Add user")'); await page.waitForSelector('#u-name');
  await page.click('button:has-text("Create account")');
  ok('required validation blocks submit', (await page.locator('[role=alert]:has-text("required")').count()) >= 2);
  await page.fill('#u-name', 'Rahim Uddin'); await page.fill('#u-phone', '+880 1711-222333');
  await page.selectOption('#u-role', { label: 'Employee' });
  await page.selectOption('#u-company', { label: 'LSIT Agency' });
  await shot('32-user-form');
  const posts = [];
  page.on('request', (r) => { if (r.method() === 'POST' && r.url().endsWith('/api/v1/users')) posts.push(1); });
  await page.dblclick('button:has-text("Create account")');
  await page.waitForSelector('[data-testid=initial-password]');
  ok('double-click sends exactly one create request', posts.length === 1, 'sent=' + posts.length);
  await page.click('button:has-text("Show password")');
  const temp = (await page.textContent('[data-testid=initial-password]')).trim();
  ok('one-time password is shown', temp.length >= 12 && !temp.includes('•'));
  await shot('33-password-once');
  await page.click('button:has-text("I have saved it")');
  await page.waitForURL(/\/users\/[0-9A-Z]{26}$/);
  await page.waitForSelector('h1 + p:has-text("@")'); const username = (await page.textContent('h1 + p')).replace('@', '').trim();
  errors.length = 0;
  ok('redirected to the new profile', true);
  for (const tab of ['Employment', 'Roles and Permissions', 'Company and Branch Access', 'Security', 'Login History', 'Activity History']) {
    await page.click(`[role=tab]:has-text("${tab}")`); await page.waitForTimeout(400);
  }
  await page.click('[role=tab]:has-text("Roles and Permissions")'); await page.waitForTimeout(300);
  await shot('34-profile-access');
  await page.click('[role=tab]:has-text("Security")'); await page.waitForTimeout(300);
  await shot('35-profile-security');
  ok('no console/page errors while browsing profile tabs', errors.length === 0, errors.join(' | ').slice(0, 200));

  // the new user must change the password before anything else
  const ctx2 = await browser.newContext({ viewport: { width: 1366, height: 800 } });
  const p2 = await ctx2.newPage();
  await login(p2, username, temp);
  await p2.waitForSelector('#fp-cur', { timeout: 8000 }).catch(async () => { await p2.screenshot({ path: '/tmp/p2-fail.png' }); console.log('DEBUG user=', JSON.stringify(username), 'pwlen=', temp.length, 'p2 url', p2.url(), (await p2.textContent('body')).slice(0, 300)); throw new Error('force-password page not shown'); });
  ok('first login is forced to change the password', await p2.isVisible('text=Choose a new password'));
  await shot('36-force-password', p2);
  await p2.fill('#fp-cur', temp); await p2.fill('#fp-new', 'Brand-New-Passw0rd-77'); await p2.fill('#fp-new2', 'Brand-New-Passw0rd-77');
  await p2.click('button:has-text("Save and continue")');
  await p2.waitForSelector('nav');
  ok('after changing it the app opens', !(await p2.isVisible('#fp-cur')));
  const nav2 = await p2.textContent('nav');
  ok('an employee does not see admin pages in navigation', !nav2.includes('User Management') && !nav2.includes('Roles and Permissions'));
  await p2.goto(B + '/users'); await p2.waitForTimeout(500);
  ok('employee opening /users does not get the user list', !(await p2.locator('h1:has-text("User Management")').count()));
  await ctx2.close();

  // suspend from the list
  await page.goto(B + '/users'); await page.waitForSelector('table');
  await page.fill('input[placeholder^="Search name, username"]', 'Rahim');
  await page.waitForFunction(() => document.querySelectorAll('tbody tr').length === 1, null, { timeout: 8000 }).catch(async () => { await page.screenshot({ path: '/tmp/susp-fail.png' }); console.log('rows', await page.locator('tbody tr').allTextContents()); throw new Error('search rows'); });
  await page.click('tbody tr button[aria-label^="Actions"], tbody tr button[aria-haspopup]');
  await page.click('[role=menuitem]:has-text("Suspend")');
  await page.click('dialog[open] button:has-text("Suspend")');
  await page.waitForSelector('text=Suspended');
  ok('suspend works from the list', true);
  await shot('37-suspended');

  // roles
  await page.goto(B + '/roles'); await page.waitForSelector('table');
  ok('seven built-in roles are listed', (await page.locator('tbody tr').count()) >= 7);
  await page.click('button:has-text("Add custom role")'); await page.waitForSelector('#r-name');
  await page.fill('#r-name', 'Front Desk');
  await page.fill('input[placeholder="Search permissions"]', 'accounting');
  ok('planned permissions are disabled', (await page.locator('dialog[open] input[type=checkbox]:not([disabled])').count()) === 0);
  await shot('38-role-matrix');
  await page.fill('input[placeholder="Search permissions"]', '');
  await page.click('dialog[open] button:has-text("Close")');

  // managers, employees, departments
  await page.goto(B + '/managers'); await page.waitForSelector('table, [role=status]');
  await shot('39-managers');
  await page.goto(B + '/employees'); await page.waitForSelector('table');
  await shot('40-employees');
  await page.goto(B + '/departments'); await page.waitForTimeout(500); await shot('41-departments');
  await page.goto(B + '/sessions'); await page.waitForTimeout(500); await shot('42-sessions');

  // bangla + dark
  await page.goto(B + '/account');
  await page.click('button:has-text("বাংলা")'); await page.click('button:has-text("Dark"), button:has-text("ডার্ক")').catch(() => {});
  await page.goto(B + '/users'); await page.waitForSelector('table');
  ok('Bangla UI on users page', (await page.textContent('h1')).includes('ইউজার'));
  await shot('43-users-bn-dark');

  // mobile
  const m = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true });
  const mp = await m.newPage();
  await login(mp, 'ceo.e2e@example.test', PW); await mp.waitForURL('**/ceo');
  await mp.goto(B + '/users'); await mp.waitForSelector('table');
  await shot('44-users-mobile', mp);
  const overflow = await mp.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
  ok('no page-level horizontal overflow on mobile', !overflow);
  await mp.goto(B + '/users/new'); await mp.waitForSelector('#u-name'); await shot('45-userform-mobile', mp);
  await m.close();

  // manager (scoped) sees only own company
  const c3 = await browser.newContext({ viewport: { width: 1366, height: 800 } });
  const p3 = await c3.newPage();
  await login(p3, 'mgr.e2e@example.test', PW); await p3.waitForURL('**/manager');
  await p3.goto(B + '/users'); await p3.waitForSelector('table');
  const rows = await p3.locator('tbody tr').allTextContents();
  ok('company manager does not see the CEO account', !rows.join(' ').includes('E2E ceo'));
  ok('company manager has no Add user button', !(await p3.isVisible('a:has-text("Add user")')));
  await c3.close();

  await browser.close();
  console.log(failed ? `\n${failed} check(s) FAILED` : '\nAll browser checks passed');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
