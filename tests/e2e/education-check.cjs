// Phase 10A browser check. Run only against a THROW-AWAY database (it creates records).
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (n, p, note = '') => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n + (note ? ' (' + note + ')' : '')); };

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error' && !/status of (4\d\d)/.test(m.text())) errors.push(m.text()); });
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  const main = async () => (await page.textContent('main')) || '';
  const side = async () => (await page.textContent('#sidebar')) || '';
  await settle();

  // Global sidebar keeps its groups and gains one entry into the workspace.
  const links = await page.$$eval('#sidebar a', (els) => els.map((e) => e.getAttribute('href')));
  ok('global sidebar still has finance and companies', links.includes('/finance/parties') && links.includes('/companies'));
  ok('global sidebar links the education workspace', links.includes('/education'));
  await page.screenshot({ path: SHOTS + '/global-sidebar.png' });

  await page.click('#sidebar a[href="/education"]'); await page.waitForSelector('[data-testid=edu-dashboard]'); await settle();
  const sb = await side();
  for (const w of ['Dashboard', 'CRM and marketing', 'Students', 'Finance', 'Office', 'Planning', 'Reports and system', 'Admission', 'Courses', 'Class batches', 'Exams and results', 'Certificates', 'Class routine', 'IT plans and projects']) ok('workspace sidebar shows ' + w, sb.includes(w));
  const planned = await page.$$eval('#sidebar li[aria-disabled=true]', (e) => e.length);
  ok('planned items are disabled, not links', planned >= 8, planned + ' planned');
  ok('back to main menu link', (await page.$$('[data-testid=ws-back]')).length === 1);
  await page.screenshot({ path: SHOTS + '/workspace-dashboard.png', fullPage: true });
  const m = await main();
  ok('dashboard has the six summary cards', ['card-students', 'card-admissions', 'card-leads', 'card-leads-today', 'card-collection', 'card-due'].length === (await page.$$('[data-testid^=card-]')).length);
  ok('unbuilt modules say Planned, not zero', /Planned/.test(await page.textContent('[data-testid=card-students]')) && /Planned/.test(await page.textContent('[data-testid=card-leads]')));
  ok('12-month chart present', (await page.$$('[data-testid=edu-months] div[title]')).length === 24);
  ok('real zero for no batches', (await page.textContent('[data-testid=edu-batches-running]')).trim() === '0');
  ok('branch overview lists both branches', /Ramganj IT Center/.test(m) && /Chatkhil IT Center/.test(m));

  // Categories: four editable starters, add one.
  await page.click('#sidebar a[href="/education/categories"]'); await page.waitForSelector('[data-testid=add-category]'); await settle();
  let t = await main();
  ok('four starter categories', ['Microsoft Office', 'Graphics Design', 'Digital Marketing', 'Other Courses'].every((x) => t.includes(x)));
  await page.click('[data-testid=add-category]'); await page.fill('#c-n', 'Web Development'); await page.fill('#c-nb', 'ওয়েব ডেভেলপমেন্ট');
  await page.click('[data-testid=save-category]'); await settle();
  ok('category added', /Web Development/.test(await main()));
  await page.screenshot({ path: SHOTS + '/categories.png' });

  // Course.
  await page.click('#sidebar a[href="/education/courses"]'); await page.waitForSelector('[data-testid=add-course]'); await settle();
  await page.click('[data-testid=add-course]'); await page.fill('#k-n', 'MS Office Basic'); await page.fill('#k-c', 'MS-101');
  await page.fill('#k-d', '3'); await page.fill('#k-f', '4500.50');
  await page.click('[data-testid=save-course]'); await settle();
  t = await main(); ok('course saved with exact fee', /MS Office Basic/.test(t) && /4,500\.50/.test(t));
  await page.click('[data-testid=add-course]'); await page.fill('#k-n', 'Bad'); await page.fill('#k-c', 'MS-101'); await page.click('[data-testid=save-course]');
  await page.waitForSelector('[role=alert]'); ok('duplicate course code is refused', /already exists/.test(await page.textContent('[role=dialog]')));
  await page.keyboard.press('Escape'); await page.reload(); await settle();
  await page.screenshot({ path: SHOTS + '/courses.png' });

  // Batch.
  await page.click('#sidebar a[href="/education/batches"]'); await page.waitForSelector('[data-testid=add-batch]'); await settle();
  await page.click('[data-testid=add-batch]'); await page.fill('#b-n', 'Morning'); await page.fill('#b-c', 'RG-1'); await page.fill('#b-s', '2027-01-10');
  await page.selectOption('#b-st', 'running');
  await page.click('[data-testid=save-batch]'); await settle();
  ok('batch saved', /RG-1/.test(await main()));
  await page.screenshot({ path: SHOTS + '/batches.png' });
  await page.click('#sidebar a[href="/education"]'); await page.waitForSelector('[data-testid=edu-dashboard]'); await settle();
  ok('dashboard counts the new records', (await page.textContent('[data-testid=edu-courses-active]')).trim() === '1' && (await page.textContent('[data-testid=edu-batches-running]')).trim() === '1');

  // CEO dashboard shows the education figures automatically.
  await page.click('[data-testid=ws-back]'); await page.waitForURL('**/ceo'); await settle();
  ok('CEO dashboard shows education courses for the institute', (await page.$$('[data-testid^=edu-courses-]')).length >= 1);
  await page.screenshot({ path: SHOTS + '/ceo-after.png', fullPage: true });
  ok('CEO sidebar is the global one again', (await page.$$('#sidebar a[href="/companies"]')).length === 1 && (await page.$$('[data-testid=ws-back]')).length === 0);

  // Bangla, dark mode, mobile.
  await page.goto(B + '/education'); await page.waitForSelector('[data-testid=edu-dashboard]'); await settle();
  await page.click('[data-testid=lang-toggle]'); await settle();
  ok('Bangla labels', /শিক্ষা ড্যাশবোর্ড/.test(await main()) && /ভর্তি/.test(await side()));
  await page.screenshot({ path: SHOTS + '/dashboard-bn.png', fullPage: true });
  await page.click('[data-testid=theme-toggle]'); await settle();
  await page.screenshot({ path: SHOTS + '/dashboard-bn-dark.png', fullPage: true });
  await page.click('[data-testid=theme-toggle]'); await page.click('[data-testid=lang-toggle]'); await settle();
  for (const w of [390, 768]) {
    await page.setViewportSize({ width: w, height: 800 }); await page.goto(B + '/education'); await page.waitForSelector('[data-testid=edu-dashboard]'); await settle();
    ok('no horizontal overflow at ' + w, (await overflow()) <= 1, String(await overflow()));
    await page.screenshot({ path: SHOTS + '/dashboard-' + w + '.png', fullPage: true });
  }
  ok('no console or page errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  console.log(failed ? failed + ' FAILED' : 'ALL PASSED'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
