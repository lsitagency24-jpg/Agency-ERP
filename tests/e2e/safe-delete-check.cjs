// Safe delete browser check (Phase 03.2). Needs the throw-away CEO user. Env: E2E_PASSWORD, BASE_URL, SHOTS.
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8099';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (n, p, note = '') => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n + (note ? ' (' + note + ')' : '')); };

(async () => {
  const browser = await chromium.launch();
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  await page.goto(B + '/login'); await page.waitForLoadState('networkidle'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const call = (method, path, body) => page.evaluate(async ([m, p, b]) => {
    const x = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const r = await fetch('/api/v1' + p, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': x, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
    return { status: r.status, json: await r.json().catch(() => ({})) };
  }, [method, path, body]);
  const rowMenu = async (rowText) => { await page.locator('tbody tr', { hasText: rowText }).first().locator('button[aria-haspopup=menu]').click(); };

  // 1. a sector created by mistake can be deleted
  await call('POST', '/business-types', { name: 'Mistaken Sector' });
  await page.goto(B + '/business-types'); await page.waitForSelector('tbody tr');
  await rowMenu('Mistaken Sector');
  ok('row menu offers Delete', await page.isVisible('[role=menuitem]:has-text("Delete")'));
  await page.click('[role=menuitem]:has-text("Delete")'); await page.waitForSelector('dialog[open]');
  await page.screenshot({ path: `${SHOTS}/delete-confirm.png` });
  await page.click('dialog button:has-text("Delete permanently")');
  await page.waitForFunction(() => !document.body.textContent.includes('Mistaken Sector'));
  ok('mistaken sector is gone from the list after delete', true);

  // 2. a sector in use cannot be deleted; the dialog says why and nothing is removed
  await rowMenu('Digital Agency');
  await page.click('[role=menuitem]:has-text("Delete")'); await page.waitForSelector('dialog[open]');
  await page.click('dialog button:has-text("Delete permanently")');
  await page.waitForSelector('dialog[open] ul[aria-label="Used by"]');
  const txt = await page.textContent('dialog[open]');
  ok('in-use sector: dialog lists Companies and suggests Archive', /Companies/.test(txt) && /Archive/.test(txt));
  await page.screenshot({ path: `${SHOTS}/delete-blocked.png` });
  await page.click('dialog[open] button:has-text("Close")');
  await page.reload(); await page.waitForSelector('tbody tr');
  ok('in-use sector is still listed', (await page.textContent('tbody')).includes('Digital Agency'));

  // 3. a company created by mistake (no branches) can be deleted
  const bt = (await call('GET', '/business-types')).json.data[0].code;
  const made = await call('POST', '/companies', { name: 'ABC academy', business_type: bt });
  ok('test company created', made.status === 201, 'status=' + made.status);
  await page.goto(B + '/companies'); await page.waitForSelector('tbody tr');
  await rowMenu('ABC academy'); await page.click('[role=menuitem]:has-text("Delete")'); await page.waitForSelector('dialog[open]');
  await page.click('dialog button:has-text("Delete permanently")');
  await page.waitForFunction(() => !document.body.textContent.includes('ABC academy'));
  ok('mistaken company deleted', true);
  // a company that has branches is refused
  await rowMenu('LSIT Agency'); await page.click('[role=menuitem]:has-text("Delete")'); await page.waitForSelector('dialog[open]');
  await page.click('dialog button:has-text("Delete permanently")'); await page.waitForSelector('dialog[open] ul[aria-label="Used by"]');
  ok('company with branches is refused', /Branches/.test(await page.textContent('dialog[open]')));
  await page.click('dialog[open] button:has-text("Close")');

  // 4. user created by mistake can be deleted; the signed-in CEO has no Delete on their own row
  const co = (await call('GET', '/companies')).json.data.find((c) => c.name === 'LSIT Agency');
  const roles = (await call('GET', '/roles')).json.data;
  const emp = roles.find((r) => r.key === 'employee');
  const u = await call('POST', '/users', { name: 'Mistaken Person', phone: '01733445566', role_id: emp.id, scope: 'company', company_id: co.id });
  ok('test user created', u.status === 201, 'status=' + u.status);
  await page.goto(B + '/users'); await page.waitForSelector('tbody tr');
  await page.fill('input[placeholder*="Search"]', 'Mistaken'); await page.waitForTimeout(700);
  await rowMenu('Mistaken Person'); await page.click('[role=menuitem]:has-text("Delete")'); await page.waitForSelector('dialog[open]');
  await page.click('dialog button:has-text("Delete permanently")');
  await page.waitForFunction(() => !document.querySelector('tbody')?.textContent.includes('Mistaken Person'));
  ok('mistaken user deleted', true);
  await page.fill('input[placeholder*="Search"]', 'ceo'); await page.waitForTimeout(700);
  await rowMenu('E2E ceo');
  ok('own account row has no Delete', (await page.locator('[role=menuitem]:has-text("Delete")').count()) === 0);
  await page.keyboard.press('Escape');

  // 5. Bangla wording
  await page.locator('[data-testid=lang-toggle]').click(); await page.waitForTimeout(300);
  await page.goto(B + '/business-types'); await page.waitForSelector('tbody tr');
  await rowMenu('Digital Agency').catch(() => {}); await page.locator('tbody tr').first().locator('button[aria-haspopup=menu]').click();
  ok('Bangla delete menu item present', await page.isVisible('[role=menuitem]:has-text("মুছুন")'));
  await page.keyboard.press('Escape');
  await page.locator('[data-testid=lang-toggle]').click();
  await browser.close();
  console.log(failed ? `FAILED ${failed}` : 'ALL PASS'); process.exit(failed ? 1 : 0);
})();
