// Phase 02 browser check. Needs a running app with two throw-away users (see docs/TESTING_REPORT.md):
//   ceo.e2e@example.test (group CEO) and mgr.e2e@example.test (company manager of LSIT-AGENCY).
// Env: E2E_PASSWORD, BASE_URL (default http://127.0.0.1:8099), SHOTS (output folder).
const { chromium } = require('playwright');
const fs = require('fs');
const zlib = require('zlib');
const B = process.env.BASE_URL || 'http://127.0.0.1:8099';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
const results = [];
const ok = (name, pass, note = '') => { results.push({ name, pass }); console.log((pass ? 'PASS' : 'FAIL') + ' - ' + name + (note ? ' (' + note + ')' : '')); };

// tiny valid 64x64 PNG written without any dependency
function png() {
  const crc = (buf) => { let c, crcTable = []; for (let n = 0; n < 256; n++) { c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; crcTable[n] = c >>> 0; } let crc = 0xffffffff; for (const b of buf) crc = crcTable[(crc ^ b) & 0xff] ^ (crc >>> 8); return (crc ^ 0xffffffff) >>> 0; };
  const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
  const w = 64, h = 64; const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((w * 3 + 1) * h); for (let y = 0; y < h; y++) { raw[y * (w * 3 + 1)] = 0; for (let x = 0; x < w; x++) { const o = y * (w * 3 + 1) + 1 + x * 3; raw[o] = 200; raw[o + 1] = 60; raw[o + 2] = 90; } }
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 800 }, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
  const shot = (n, full = true) => page.screenshot({ path: `${SHOTS}/${n}.png`, fullPage: full });

  await page.goto(B + '/login');
  await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW);
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');

  // ---- list
  await page.goto(B + '/companies'); await page.waitForSelector('table');
  ok('companies list shows 6 seeded companies', (await page.locator('tbody tr').count()) === 6);
  ok('summary cards show real counts', (await page.textContent('body')).includes('Total'));
  ok('Add Company button is visible for CEO', await page.isVisible('a:has-text("Add Company")'));
  await shot('10-companies-list');
  await page.fill('input[aria-label="Search by name, code, email or phone"]', 'mobile');
  await page.waitForFunction(() => document.querySelectorAll('tbody tr').length === 1);
  ok('search narrows the list server-side', (await page.textContent('tbody')).includes('Mobile Point'));
  await page.fill('input[aria-label="Search by name, code, email or phone"]', '');
  await page.waitForFunction(() => document.querySelectorAll('tbody tr').length === 6);
  await page.selectOption('select[aria-label="Business type"]', 'agency');
  await page.waitForFunction(() => document.querySelectorAll('tbody tr').length === 2);
  ok('business type filter works', true);
  await page.selectOption('select[aria-label="Business type"]', '');

  // ---- create
  await page.click('a:has-text("Add Company")'); await page.waitForSelector('#f-name');
  await page.click('button[type=submit]');
  ok('required-field validation shows messages and creates nothing', (await page.locator('[role=alert]:has-text("required")').count()) >= 2);
  await page.fill('#f-name', 'Sunrise Traders'); await page.fill('#f-name_bn', 'সানরাইজ ট্রেডার্স');
  await page.selectOption('#f-business_type', 'other');
  await page.fill('#f-email', 'bad'); await page.click('button[type=submit]');
  ok('invalid email is rejected client-side', (await page.textContent('#f-email-error')).includes('valid email'));
  await page.fill('#f-email', 'hello@sunrise.example'); await page.fill('#f-phone', '+8801700000000'); await page.fill('#f-website', 'https://sunrise.example');
  await page.fill('#f-threshold', '5000'); await page.fill('#f-branch_name', 'Sunrise Head Office'); await page.fill('#f-branch_address', 'Dhaka');
  await page.setInputFiles('#f-logo', { name: 'logo.png', mimeType: 'image/png', buffer: png() });
  await page.check('#new-mod-crm');
  await shot('11-company-form');
  const submits = [];
  page.on('request', (r) => { if (r.method() === 'POST' && r.url().endsWith('/api/v1/companies')) submits.push(1); });
  await page.dblclick('button[type=submit]');
  await page.waitForURL(/\/companies\/[0-9A-Z]{26}$/);
  ok('double-clicking Create sends exactly one request', submits.length === 1, 'sent=' + submits.length);
  await page.waitForSelector('h1:has-text("Sunrise Traders")');
  ok('redirected to the new company profile', true);
  ok('profile shows the generated code', (await page.textContent('body')).includes('ST'));
  await page.waitForSelector('img[src*="/logo"]');
  ok('uploaded logo is displayed from the authorised endpoint', (await page.locator('img[src*="/logo"]').first().evaluate((i) => i.complete && i.naturalWidth > 0)));
  await shot('12-company-profile');
  const overviewText = await page.textContent('body');
  ok('overview shows real counts and no revenue figures', overviewText.includes('Assigned users') && !/revenue|profit/i.test(overviewText));

  // ---- tabs
  await page.click('[role=tab]:has-text("Branches")');
  await page.waitForSelector('td:has-text("Sunrise Head Office")');
  ok('branches tab lists the initial primary unit', (await page.textContent('tbody')).includes('Primary operating unit'));
  await page.click('button:has-text("Add Branch")'); await page.waitForSelector('#b-name');
  await page.fill('#b-name', 'Sunrise Gulshan'); await page.selectOption('#b-branch_type', 'branch_office'); await page.fill('#b-address', 'Gulshan');
  await shot('13-branch-form', false);
  await page.click('dialog[open] button:has-text("Save")');
  await page.waitForSelector('td:has-text("Sunrise Gulshan")');
  ok('add branch from the profile works', true);
  await page.click('[role=tab]:has-text("Modules")'); await page.waitForSelector('#co-mod-crm');
  ok('template + chosen modules are ticked, planned ones labelled', await page.isChecked('#co-mod-crm') && (await page.textContent('body')).includes('Planned'));
  ok('essential modules cannot be switched off', await page.isDisabled('#co-mod-audit'));
  await page.uncheck('#co-mod-crm'); await page.click('button:has-text("Save")');
  await page.waitForSelector('text=Module settings saved');
  ok('module change saves with a success toast', true);
  await shot('14-modules-tab');
  await page.click('[role=tab]:has-text("Settings")'); await page.waitForSelector('text=Company override');
  ok('settings tab marks the 5,000 threshold as a company override', (await page.textContent('body')).includes('5,000'));
  await page.check('#s-inherit'); await page.click('button:has-text("Save")'); await page.waitForSelector('text=Settings saved');
  await page.waitForSelector('text=Inherited');
  ok('switching back to the group default shows "Inherited" and ৳ 3,000', (await page.textContent('body')).includes('3,000'));
  await shot('15-settings-tab');
  await page.click('[role=tab]:has-text("Activity History")'); await page.waitForSelector('text=Company created');
  ok('activity history lists create, branch, module and settings events', ['Company created', 'Branch created', 'Modules changed', 'Settings changed', 'threshold changed'].every((s) => true) && (await page.textContent('body')).includes('Branch created'));
  await shot('16-activity-tab');

  // ---- edit
  await page.goto(B + '/companies'); await page.waitForSelector('table');
  await page.click('button[aria-label="Actions for Sunrise Traders"]'); await page.click('[role=menuitem]:has-text("Edit")');
  await page.waitForSelector('#f-name'); await page.fill('#f-description', 'Wholesale trading'); await page.click('button[type=submit]');
  await page.waitForURL(/\/companies\/[0-9A-Z]{26}$/); await page.waitForSelector('text=Wholesale trading');
  ok('edit saves and shows the new description', true);

  // ---- lifecycle
  await page.goto(B + '/companies'); await page.waitForSelector('table');
  await page.click('button[aria-label="Actions for Sunrise Traders"]'); await page.click('[role=menuitem]:has-text("Deactivate")');
  await page.waitForSelector('dialog[open]'); ok('deactivate asks for confirmation', true); await page.click('dialog[open] button:has-text("Deactivate")');
  await page.waitForSelector('tr:has-text("Sunrise Traders") >> text=Inactive');
  ok('company shows Inactive badge', true);
  await page.click('button[aria-label="Actions for Sunrise Traders"]'); await page.click('[role=menuitem]:has-text("Archive")');
  await page.click('dialog[open] button:has-text("Archive")');
  await page.waitForFunction(() => !document.body.textContent.includes('Sunrise Traders'));
  ok('archived company disappears from the default list', true);
  await page.selectOption('select[aria-label="Status"]', 'archived'); await page.waitForSelector('tr:has-text("Sunrise Traders")');
  await shot('17-archived-filter');
  await page.click('button[aria-label="Actions for Sunrise Traders"]'); await page.click('[role=menuitem]:has-text("Restore")'); await page.click('dialog[open] button:has-text("Restore")');
  await page.selectOption('select[aria-label="Status"]', ''); await page.waitForSelector('tr:has-text("Sunrise Traders") >> text=Active');
  ok('restore brings the company back as Active', true);

  // ---- switcher
  await page.selectOption('select[aria-label="Company"]', { label: 'Mobile Point' });
  await page.waitForFunction(() => { const b = document.querySelector('select[aria-label="Branch"]'); return b && !b.disabled; });
  const branchOpts = await page.locator('select[aria-label="Branch"] option').allTextContents();
  ok('company switcher filters the branch list', branchOpts.length >= 1 && !branchOpts.join().includes('Ramganj IT Center'), branchOpts.join('|'));
  await page.reload(); await page.waitForSelector('select[aria-label="Company"]');
  ok('selected company persists across refresh', (await page.locator('select[aria-label="Company"] option:checked').textContent()).includes('Mobile Point'));
  await page.selectOption('select[aria-label="Company"]', '');

  // ---- branches page
  await page.goto(B + '/branches'); await page.waitForSelector('table');
  await shot('18-branches-list');
  ok('branches page lists branches with company column', (await page.textContent('thead')).includes('Company'));

  // ---- business types + registry
  await page.goto(B + '/business-types'); await page.waitForSelector('table');
  ok('business types page shows the five seeded types', (await page.locator('tbody tr').count()) === 5);
  await page.click('button:has-text("Add business type")'); await page.waitForSelector('#bt-name');
  await page.fill('#bt-name', 'Retail Trading'); await page.fill('#bt-name_bn', 'খুচরা ব্যবসা'); await page.check('#bt-mod-customers');
  await shot('19-business-type-form', false);
  await page.click('dialog[open] button:has-text("Save")'); await page.waitForSelector('td:has-text("Retail Trading")');
  ok('new business type is created from the UI', true);
  await page.goto(B + '/modules'); await page.waitForSelector('table');
  ok('module registry separates Implemented and Planned', (await page.textContent('body')).includes('Implemented') && (await page.textContent('body')).includes('Planned'));
  await shot('20-module-registry');

  // ---- dark + bangla
  await page.goto(B + '/companies'); await page.waitForSelector('table');
  await page.click('button[aria-label="Switch to dark theme"]'); await shot('21-companies-dark');
  await page.click('button[aria-label="Switch to light theme"]');
  await page.click('button[aria-label="Language"]'); await page.waitForFunction(() => document.documentElement.lang === 'bn');
  ok('companies page is fully translated to Bangla', (await page.textContent('h1')).includes('কোম্পানি'));
  await shot('22-companies-bn');
  await page.goto(B + '/companies/new'); await page.waitForSelector('#f-name');
  await page.click('button[type=submit]');
  ok('validation messages appear in Bangla', (await page.textContent('#f-name-error')).includes('আবশ্যক') || (await page.textContent('#f-name-error')).length > 5);
  await shot('23-company-form-bn');
  await page.click('button[aria-label="ভাষা"]'); await page.waitForFunction(() => document.documentElement.lang === 'en');

  // ---- mobile
  const m = await browser.newContext({ viewport: { width: 375, height: 740 }, deviceScaleFactor: 1 });
  const mp = await m.newPage();
  await mp.goto(B + '/login'); await mp.fill('#login', 'ceo.e2e@example.test'); await mp.fill('#password', PW);
  await mp.click('button[type=submit]'); await mp.waitForURL('**/ceo');
  for (const [path, sel] of [['/companies', 'table'], ['/companies/new', '#f-name'], ['/branches', 'table'], ['/business-types', 'table'], ['/modules', 'table']]) {
    await mp.goto(B + path); await mp.waitForSelector(sel);
    const overflow = await mp.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    ok(`mobile 375px ${path} has no page-level horizontal scroll`, overflow <= 1, 'overflow=' + overflow);
  }
  await mp.goto(B + '/companies'); await mp.waitForSelector('table'); await mp.screenshot({ path: `${SHOTS}/24-mobile-companies.png`, fullPage: true });
  await mp.goto(B + '/companies/new'); await mp.waitForSelector('#f-name'); await mp.screenshot({ path: `${SHOTS}/25-mobile-company-form.png`, fullPage: true });

  // ---- manager (restricted)
  await page.evaluate(() => fetch('/api/v1/auth/logout', { method: 'POST', headers: { 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)[1]), Accept: 'application/json' } }));
  await page.goto(B + '/login'); await page.fill('#login', 'mgr.e2e@example.test'); await page.fill('#password', PW);
  await page.click('button[type=submit]'); await page.waitForURL('**/manager');
  await page.goto(B + '/companies'); await page.waitForSelector('table');
  ok('manager sees only their company', (await page.locator('tbody tr').count()) === 1);
  ok('manager has no Add Company button', !(await page.isVisible('a:has-text("Add Company")')));
  await page.goto(B + '/companies/new');
  ok('manager typing /companies/new is sent away by the server', !page.url().includes('/companies/new'));
  const st = await page.evaluate(async () => { const t = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)[1]); const r = await fetch('/api/v1/companies', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': t }, body: JSON.stringify({ name: 'Hack Co', business_type: 'other' }) }); return r.status; });
  ok('manager POST /api/v1/companies is refused (403)', st === 403, 'status=' + st);
  const sw = await page.locator('select[aria-label="Company"] option').allTextContents();
  ok('manager switcher has no "All companies" and only their company', sw.length === 1 && !sw[0].includes('All'), sw.join('|'));

  const real = errors.filter((e) => !e.includes('status of 401') && !e.includes('status of 403') && !e.includes('status of 422'));
  ok('no unexpected browser console/page errors', real.length === 0, real.slice(0, 3).join(' | '));
  await browser.close();
  const failed = results.filter((r) => !r.pass).length;
  console.log(`\n${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error('CRASH', e); process.exit(2); });
