// Browser check: exams and results (create, marks entry, workflow, publish, marksheet, dashboard, profile). THROW-AWAY database only.
const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const OUT = process.env.OUT || '.';
let failed = 0; const ok = (n, p) => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n); };
async function login(browser, email) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } }); const page = await ctx.newPage();
  page.errors = []; page.on('pageerror', (e) => page.errors.push(String(e)));
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', email); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL((u) => !u.pathname.includes('/login'));
  page.call = (method, url, body) => page.evaluate(async ([m, u, b]) => {
    const x = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const r = await fetch('/api/v1' + u, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': x }, body: b ? JSON.stringify(b) : undefined, credentials: 'same-origin' });
    return r.json();
  }, [method, url, body]);
  return page;
}
(async () => {
  const browser = await chromium.launch();
  const page = await login(browser, 'ceo.e2e@example.test');
  const call = page.call;
  const o = (await call('GET', '/education/options')).data.companies[0];
  const cat = o.categories[0].id; const branch = o.branches[0].id;
  const course = (await call('POST', '/education/courses', { company: o.id, category_id: cat, name: 'MS Office', fee: '4000', all_branches: true })).data.id;
  const d0 = new Date(Date.now() - 20 * 864e5).toISOString().slice(0, 10), d1 = new Date(Date.now() + 60 * 864e5).toISOString().slice(0, 10);
  const batch = (await call('POST', '/education/batches', { company: o.id, branch, course, code: 'MO-1', name: 'Morning', start_date: d0, expected_end_date: d1, class_days: ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'], class_time_start: '10:00', class_time_end: '12:00', capacity: '30', status: 'running' })).data.id;
  const today = new Date().toISOString().slice(0, 10);
  const stu = [];
  for (const [i, n] of ['Rahim Uddin', 'Karim Mia', 'Salma Begum'].entries()) stu.push((await call('POST', '/education/students', { company: o.id, branch, course, batch, name: n, mobile: '0171111000' + i, admission_date: today, fee: '1000', paid: '0' })).data.id);

  await page.goto(B + '/education/exams'); await page.waitForSelector('[data-testid=ex-page]'); await page.waitForSelector('[data-testid=ex-cards]');
  ok('overview shows 16 cards', (await page.$$('[data-testid=ex-cards] > *')).length === 16);
  await page.screenshot({ path: OUT + '/ex-overview.png', fullPage: true });

  await page.click('[data-testid=ex-create]'); await page.waitForSelector('[data-testid=ex-form]');
  await page.selectOption('[data-testid=ex-f-branch]', branch); await page.selectOption('[data-testid=ex-f-batch]', batch);
  await page.fill('[data-testid=ex-f-name]', 'Midterm Exam'); await page.fill('[data-testid=ex-f-date]', today);
  await page.fill('[data-testid=ex-c-name]', 'Theory'); await page.fill('[data-testid=ex-c-max]', '30');
  await page.click('[data-testid=ex-add-comp]'); await page.click('[data-testid=ex-add-comp]');
  const names = await page.$$('[data-testid=ex-c-name]'), maxes = await page.$$('[data-testid=ex-c-max]');
  await names[1].fill('Practical'); await maxes[1].fill('50'); await names[2].fill('Viva'); await maxes[2].fill('20');
  ok('component total shows 100', (await page.textContent('[data-testid=ex-total]')) === '100');
  await page.screenshot({ path: OUT + '/ex-form.png' });
  await page.click('[data-testid=ex-save]'); await page.waitForSelector('[data-testid=ex-detail]');
  const examUrl = page.url(); const examId = examUrl.split('/').pop();
  ok('exam created and scheduled', (await page.textContent('[data-testid=ex-detail]')).includes('Midterm Exam'));
  await page.click('[data-testid=ex-act-start]'); await page.waitForSelector('[data-testid=ex-act-marks]');
  await page.click('[data-testid=ex-act-marks]'); await page.waitForSelector('[data-testid=ex-marks-grid]');
  ok('marks grid lists the 3 students', (await page.$$('[data-testid=ex-m-row]')).length === 3);
  const cells = await page.$$('[data-testid=ex-m-cell]');
  for (const [i, v] of ['25', '45', '15', '5', '55', '5'].entries()) await cells[i].fill(v);
  const att = await page.$$('[data-testid=ex-m-att]'); await att[2].selectOption('absent');
  ok('unsaved warning shows', (await page.$('[data-testid=ex-dirty]')) !== null);
  await page.click('[data-testid=ex-m-draft]'); await page.waitForTimeout(700);
  ok('55 in a 50-mark component is rejected with a message', ((await page.textContent('[data-testid=ex-error]')) || '').length > 5);
  await page.screenshot({ path: OUT + '/ex-marks-error.png', fullPage: true });
  const c2 = await page.$$('[data-testid=ex-m-cell]'); await c2[4].fill('35');
  await page.click('[data-testid=ex-m-draft]'); await page.waitForTimeout(800);
  ok('draft saved, unsaved note gone', (await page.$('[data-testid=ex-dirty]')) === null);
  await page.click('[data-testid=ex-m-submit]'); await page.waitForTimeout(800);
  await page.goto(examUrl); await page.waitForSelector('[data-testid=ex-detail]');
  ok('marks submitted (no approve for the submitter)', (await page.$('[data-testid=ex-act-approve]')) === null && (await page.textContent('[data-testid=ex-detail]')).includes('Submitted'));

  const mgr = await login(browser, 'apr.e2e@example.test');
  await mgr.goto(examUrl); await mgr.waitForSelector('[data-testid=ex-act-approve]');
  await mgr.click('[data-testid=ex-act-approve]'); await mgr.waitForSelector('[data-testid=ex-act-publish]');
  await mgr.click('[data-testid=ex-act-publish]'); await mgr.waitForSelector('[data-testid=ex-results]');
  const t = await mgr.textContent('[data-testid=ex-results]');
  ok('results published: 85/100 shown, absent kept as absent', t.includes('85.00') && /Absent/.test(t));
  await mgr.screenshot({ path: OUT + '/ex-results.png', fullPage: true });
  await mgr.goto(B + `/education/exams/${examId}/marksheet/${stu[0]}`); await mgr.waitForSelector('[data-testid=ex-marksheet]');
  ok('marksheet has a reference and no draft label', (await mgr.$('[data-testid=ex-ref]')) !== null && (await mgr.$('[data-testid=ex-draft-label]')) === null);
  await mgr.screenshot({ path: OUT + '/ex-marksheet.png', fullPage: true });
  await mgr.goto(B + '/education/exams?tab=merit'); await mgr.waitForSelector('[data-testid=ex-merit-exam]');
  await mgr.selectOption('[data-testid=ex-merit-exam]', examId); await mgr.waitForSelector('[data-testid=ex-merit]');
  ok('merit list ranks position 1 first', (await mgr.textContent('[data-testid=ex-merit] tbody tr')).startsWith('1'));
  await mgr.goto(B + '/education/exams?tab=reports'); await mgr.waitForSelector('[data-testid=ex-report-type]'); await mgr.selectOption('[data-testid=ex-report-type]', 'published'); await mgr.waitForTimeout(800);
  ok('report renders rows', (await mgr.$$('[data-testid=ex-report] tbody tr')).length >= 1);
  await mgr.goto(B + '/education/exams?tab=settings'); await mgr.waitForSelector('[data-testid=ex-cat-name]'); await mgr.click('[data-testid=ex-pol-example]');
  ok('grading example loads 6 editable ranges', (await mgr.$$('[data-testid=ex-range]')).length === 6);
  await mgr.screenshot({ path: OUT + '/ex-settings.png', fullPage: true });
  await mgr.goto(B + '/education'); await mgr.waitForSelector('[data-testid=edu-dashboard]'); await mgr.waitForTimeout(1200);
  ok('education dashboard shows exams block, quick action and keeps other sections', (await mgr.$('[data-testid=edu-exams]')) !== null && (await mgr.$('[data-testid=qa-exam-results]')) !== null && (await mgr.$('[data-testid=edu-attendance]')) !== null);
  await mgr.screenshot({ path: OUT + '/ex-edu-dashboard.png', fullPage: true });
  await mgr.goto(B + '/education/students/' + stu[0]); await mgr.waitForSelector('[data-testid=stu-exams]');
  ok('student profile lists the published result', (await mgr.textContent('[data-testid=stu-exams]')).includes('Midterm Exam'));
  await page.goto(B + '/ceo'); await page.waitForTimeout(1500);
  ok('CEO dashboard still loads', page.url().endsWith('/ceo'));
  ok('no page errors', page.errors.length === 0 && mgr.errors.length === 0);
  if (page.errors.length || mgr.errors.length) console.log(page.errors, mgr.errors);
  await browser.close(); console.log(failed ? `${failed} FAILED` : 'ALL PASS'); process.exit(failed ? 1 : 0);
})();
