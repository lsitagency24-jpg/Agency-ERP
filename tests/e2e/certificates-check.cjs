// Browser check: certificates (generate, issue, download, public verify, revoke, dashboard, profile). THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const OUT = process.env.OUT || '.';
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, acceptDownloads: true }); const page = await ctx.newPage();
  const errs = []; page.on('pageerror', (e) => errs.push(String(e)));
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL((u) => !u.pathname.includes('/login'));
  const call = (m, u, b) => page.evaluate(async ([m, u, b]) => { const x = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || ''); const r = await fetch('/api/v1' + u, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': x }, body: b ? JSON.stringify(b) : undefined, credentials: 'same-origin' }); return r.json(); }, [m, u, b]);
  const o = (await call('GET', '/education/options')).data.companies[0];
  const branch = o.branches[0].id;
  const course = (await call('POST', '/education/courses', { company: o.id, category_id: o.categories[0].id, name: 'Microsoft Office', fee: '4000', all_branches: true, duration_value: '3', duration_unit: 'months' })).data.id;
  const today = new Date().toISOString().slice(0, 10);
  const batch = (await call('POST', '/education/batches', { company: o.id, branch, course, code: 'MO-1', name: 'Morning', start_date: today, expected_end_date: today, class_days: ['sat'], class_time_start: '10:00', class_time_end: '12:00', capacity: '30', status: 'running' })).data.id;
  const sid = (await call('POST', '/education/students', { company: o.id, branch, course, batch, name: 'Rahim Uddin', mobile: '01711110001', admission_date: today, fee: '1000', paid: '0', father_name: 'Karim Uddin', mother_name: 'Salma Begum', date_of_birth: '2001-05-17' })).data.id;

  await page.goto(B + '/education/certificates'); await page.waitForSelector('[data-testid=cert-page]'); await page.waitForSelector('[data-testid=cert-card-issued]');
  ok('overview has 8 cards', (await page.$$('[data-testid^=cert-card-]')).length === 8);
  await page.screenshot({ path: OUT + '/cert-overview.png', fullPage: true });
  await page.click('[data-testid=cert-tab-generate]'); await page.waitForSelector('[data-testid^=cert-pick-]');
  const eligible = await page.textContent('body'); ok('student listed', eligible.includes('Rahim Uddin'));
  await page.click('[data-testid^=cert-pick-]'); await page.check('[data-testid=cert-confirm]'); await page.fill('input[placeholder^="Reason"]', 'Course finished per instructor'); await page.click('[data-testid=cert-generate]'); await page.waitForSelector('[data-testid=cert-preview]');
  await page.screenshot({ path: OUT + '/cert-preview.png', fullPage: true });
  await page.click('[data-testid=cert-issue]'); await page.waitForSelector('[data-testid=cert-code]');
  const code = await page.textContent('[data-testid=cert-code]'); ok('number assigned', /^LSIT\d{6}$/.test(code));
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('[data-testid=cert-download]')]);
  await dl.saveAs(OUT + '/cert-downloaded.pdf'); ok('pdf downloaded', true);
  const list = await call('GET', '/education/certificates?company=' + o.id);
  const id = list.data[0].id; const url = (await call('GET', '/education/certificates/' + id)).data.verify_url;
  const pub = await ctx.newPage(); await pub.goto(url); const html = await pub.content();
  ok('public page valid', html.includes('Valid certificate') && html.includes('Rahim Uddin') && !html.includes('Karim Uddin') && !html.includes('2001'));
  await pub.screenshot({ path: OUT + '/cert-public.png' });
  await page.goto(B + '/education'); await page.waitForSelector('[data-testid=edu-certs]'); ok('dashboard block', true);
  await page.goto(B + '/education/students/' + sid); await page.waitForSelector('[data-testid=stu-certs]'); ok('profile tab lists certificate', (await page.textContent('[data-testid=stu-certs]')).includes(code));
  await page.goto(B + '/education/certificates?tab=history'); await page.waitForSelector('[data-testid=cert-history]'); await page.click('[data-testid=cert-history] button');
  await page.fill('[data-testid=cert-detail] input[placeholder^="Reason"] >> nth=-1', 'Issued by mistake'); await page.click('[data-testid=cert-revoke]'); await page.waitForTimeout(800);
  await pub.reload(); ok('public page revoked', (await pub.content()).includes('Revoked'));
  ok('no page errors', errs.length === 0); if (errs.length) console.log(errs);
  await browser.close(); process.exit(failed ? 1 : 0);
})();
