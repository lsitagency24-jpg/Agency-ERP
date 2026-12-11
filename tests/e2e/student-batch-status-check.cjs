// Browser check: batch dropdown on admission and "course completed" button on the profile. THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch(); const page = await (await browser.newContext({ viewport: { width: 1300, height: 1000 } })).newPage();
  const errs = []; page.on('pageerror', (e) => errs.push(String(e))); page.on('dialog', (d) => d.accept());
  await page.goto(B + '/login'); await page.waitForSelector('#login'); await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); await page.click('button[type=submit]'); await page.waitForURL((u) => !u.pathname.includes('/login'));
  const call = (m, u, b) => page.evaluate(async ([m, u, b]) => { const x = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || ''); const r = await fetch('/api/v1' + u, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': x }, body: b ? JSON.stringify(b) : undefined, credentials: 'same-origin' }); return r.json(); }, [m, u, b]);
  const o = (await call('GET', '/education/options')).data.companies[0]; const branch = o.branches[0].id;
  const course = (await call('POST', '/education/courses', { company: o.id, category_id: o.categories[0].id, name: 'Office', fee: '4000', all_branches: true })).data.id;
  const today = new Date().toISOString().slice(0, 10);
  await call('POST', '/education/batches', { company: o.id, branch, course, code: 'B-1', name: 'Evening', start_date: today, expected_end_date: today, class_days: ['sat', 'sun'], class_time_start: '10:00', class_time_end: '12:00', capacity: '15', status: 'running' });
  await page.goto(B + '/education/admission'); await page.waitForSelector('[data-testid=adm-form]'); await page.waitForTimeout(600);
  await page.selectOption('[data-testid=adm-course]', { index: 1 }); await page.waitForTimeout(300);
  const n = await page.$$eval('[data-testid=adm-batch] option', (x) => x.length); ok('batch listed after choosing course', n >= 2);
  await page.selectOption('[data-testid=adm-batch]', { index: 1 }); await page.waitForTimeout(200);
  ok('class start date and days shown, no crash', (await page.inputValue('[data-testid=adm-class-start]')) === today && (await page.textContent('[data-testid=adm-class-info]')).length > 5);
  const sid = (await call('POST', '/education/students', { company: o.id, branch, course, name: 'Rahim', mobile: '01711110001', admission_date: today, fee: '1000', paid: '0' })).data.id;
  await page.goto(B + '/education/students/' + sid); await page.waitForSelector('[data-testid=stu-complete]');
  await page.click('[data-testid=stu-complete]'); await page.waitForSelector('[data-testid=stu-reopen]'); ok('course completed button works', true);
  ok('no page errors', errs.length === 0); if (errs.length) console.log(errs);
  await browser.close(); process.exit(failed ? 1 : 0);
})();
