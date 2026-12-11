// Browser check: attendance dashboard, take attendance (draft/submit/duplicate), history, reports, education dashboard integration. THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const OUT = process.env.OUT || '.';
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } }); const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const call = (method, url, body) => page.evaluate(async ([m, u, b]) => {
    const x = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const r = await fetch('/api/v1' + u, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': x }, body: b ? JSON.stringify(b) : undefined, credentials: 'same-origin' });
    return r.json();
  }, [method, url, body]);
  const o = (await call('GET', '/education/options')).data.companies[0];
  const cat = o.categories[0].id; const branch = o.branches[0].id;
  const course = (await call('POST', '/education/courses', { company: o.id, category_id: cat, name: 'MS Office', fee: '4000', all_branches: true })).data.id;
  const d0 = new Date(Date.now() - 20 * 864e5).toISOString().slice(0, 10), d1 = new Date(Date.now() + 60 * 864e5).toISOString().slice(0, 10);
  const batch = (await call('POST', '/education/batches', { company: o.id, branch, course, code: 'MO-1', name: 'Morning', start_date: d0, expected_end_date: d1, class_days: ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'], class_time_start: '10:00', class_time_end: '12:00', capacity: '30', status: 'running' })).data.id;
  const today = new Date().toISOString().slice(0, 10);
  for (const [i, n] of ['Rahim Uddin', 'Karim Mia', 'Salma Begum', 'Jamal Hossain'].entries()) await call('POST', '/education/students', { company: o.id, branch, course, batch, name: n, mobile: '0171111000' + i, admission_date: today, fee: '1000', paid: '0' });

  await page.goto(B + '/education'); await page.waitForSelector('[data-testid=edu-dashboard]'); await page.waitForTimeout(1200);
  ok('education dashboard keeps its sections and shows attendance', (await page.$('[data-testid=edu-attendance]')) !== null && (await page.$('[data-testid=edu-months]')) !== null && (await page.$('[data-testid=edu-branches]')) !== null);
  ok('Take Attendance quick action works', (await page.$('[data-testid=qa-attendance]')) !== null);
  await page.screenshot({ path: OUT + '/edu-dashboard.png', fullPage: true });
  await page.click('[data-testid=qa-attendance]'); await page.waitForSelector('[data-testid=att-page]');
  ok('sidebar item is live (not Planned)', !((await page.textContent('aside, nav')) || '').toLowerCase().includes('attendance planned'));
  await page.goto(B + '/education/attendance'); await page.waitForSelector('[data-testid=att-tiles]'); await page.waitForTimeout(800);
  ok('dashboard shows 1 class today and 1 pending', (await page.textContent('[data-testid=att-classes]')) === '1' && (await page.textContent('[data-testid=att-pending]')) === '1');
  await page.screenshot({ path: OUT + '/att-dashboard.png', fullPage: true });
  await page.click('[data-testid=att-take-MO-1]'); await page.waitForSelector('[data-testid=att-roster]'); await page.waitForTimeout(600);
  ok('roster lists exactly the 4 enrolled students', (await page.$$('[data-testid=att-roster] tbody tr')).length === 4);
  await page.click('[data-testid=att-submit]'); await page.waitForTimeout(600);
  ok('submit blocked while students are unmarked', (await page.textContent('[data-testid=att-error]')).includes('Mark every student'));
  await page.click('[data-testid=att-all-present]'); await page.click('[data-testid=att-LSITMS-0002-absent]'); await page.click('[data-testid=att-LSITMS-0003-late]'); await page.click('[data-testid=att-LSITMS-0004-leave]');
  await page.screenshot({ path: OUT + '/att-take.png', fullPage: true });
  await page.click('[data-testid=att-draft]'); await page.waitForTimeout(700);
  await page.reload(); await page.waitForSelector('[data-testid=att-roster]'); await page.waitForTimeout(800);
  ok('draft restores the marks', (await page.getAttribute('[data-testid=att-LSITMS-0002-absent]', 'aria-pressed')) === 'true');
  await page.click('[data-testid=att-submit]'); await page.waitForTimeout(900);
  ok('submitted and locked', (await page.$('[data-testid=att-locked]')) !== null);
  await page.goto(B + '/education/attendance'); await page.waitForSelector('[data-testid=att-tiles]'); await page.waitForTimeout(800);
  ok('counts: 1 present, 1 absent, 1 late, 1 leave, rate 66.7%', (await page.textContent('[data-testid=att-present]')) === '1' && (await page.textContent('[data-testid=att-absent]')) === '1' && (await page.textContent('[data-testid=att-late]')) === '1' && (await page.textContent('[data-testid=att-leave]')) === '1' && (await page.textContent('[data-testid=att-rate]')) === '66.7%');
  ok('pending drops to 0', (await page.textContent('[data-testid=att-pending]')) === '0');
  await page.screenshot({ path: OUT + '/att-dashboard-after.png', fullPage: true });
  await page.click('[data-testid=att-tab-history]'); await page.waitForSelector('[data-testid=att-history]'); await page.click('[data-testid=att-history] tbody tr'); await page.waitForSelector('[data-testid=att-detail]');
  await page.screenshot({ path: OUT + '/att-history.png', fullPage: true });
  await page.keyboard.press('Escape'); await page.goto(B + '/education/attendance?tab=reports'); await page.waitForSelector('[data-testid=att-report]'); await page.waitForTimeout(500);
  ok('daily report shows the day', (await page.textContent('[data-testid=att-report]')).includes('66.7'));
  await page.selectOption('[data-testid=att-report-type]', 'batches'); await page.waitForTimeout(700);
  ok('batch-wise report lists the batch', (await page.textContent('[data-testid=att-report]')).includes('Morning'));
  await page.screenshot({ path: OUT + '/att-reports.png', fullPage: true });
  await page.goto(B + '/ceo'); await page.waitForTimeout(1500);
  ok('CEO page still opens', (await page.textContent('body')).length > 200);
  ok('no page errors', errors.length === 0); if (errors.length) console.log(errors.join('\n'));
  await browser.close(); process.exit(failed ? 1 : 0);
})();
