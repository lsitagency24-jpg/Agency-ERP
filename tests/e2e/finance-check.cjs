// Phase 05 browser check. Run only against a THROW-AWAY database (it creates records).
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (n, p, note = '') => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n + (note ? ' (' + note + ')' : '')); };

(async () => {
  const browser = await chromium.launch();
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error' && !/status of (4\d\d)/.test(m.text())) errors.push(m.text()); });
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const setLang = async (want) => { const bn = await page.evaluate(() => document.documentElement.lang === 'bn'); if ((want === 'bn') !== bn) await page.locator('[data-testid=lang-toggle]').click(); await page.waitForTimeout(200); };
  const setTheme = async (want) => { const d = await page.evaluate(() => document.documentElement.getAttribute('data-theme') === 'dark'); if ((want === 'dark') !== d) await page.locator('[data-testid=theme-toggle]').click(); await page.waitForTimeout(150); };
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await setLang('en'); await setTheme('light');

  const links = await page.$$eval('#sidebar a', (els) => els.map((e) => e.getAttribute('href')));
  for (const p of ['/finance/income', '/finance/expenses', '/finance/transactions', '/finance/categories/income', '/finance/categories/expense', '/finance/accounts', '/finance/recurring', '/finance/reports']) ok('sidebar has ' + p, links.includes(p));

  const fill = async (kind, company, category, amount, extra = {}) => {
    await page.goto(B + '/finance/' + (kind === 'income' ? 'income' : 'expenses')); await page.waitForSelector(`[data-testid=add-${kind}]`); await settle();
    await page.click(`[data-testid=add-${kind}]`);
    await page.selectOption('#f-company', { label: company });
    if (extra.branch) await page.selectOption('#f-branch', { label: extra.branch });
    await page.selectOption('#f-cat', { label: category });
    await page.selectOption('#f-account', { index: 1 });
    await page.fill('[data-testid=f-amount]', amount);
    if (extra.nature) await page.selectOption('#f-nature', extra.nature);
    if (extra.received) await page.fill('[data-testid=f-received]', extra.received);
    await page.click('[data-testid=f-save]'); await settle();
  };

  // Scenario A: earned course fees at an IT centre
  await fill('income', 'Life Support IT Institute', 'Course Fees', '5000', { branch: 'Ramganj IT Center' });
  ok('A: income recorded and listed', /Course Fees/.test(await page.textContent('main')) && /Recorded/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/income-list.png` });
  // Scenario B: small expense is recorded
  await fill('expense', 'LSIT Agency', 'Office Supplies', '2500');
  ok('B: 2,500 expense recorded', /Recorded/.test(await page.textContent('main')));
  // Scenario C: 8,000 goes to pending
  await fill('expense', 'LSIT Agency', 'Office Supplies', '8000');
  ok('C: 8,000 expense is pending approval', (await page.getByRole('button', { name: 'Approve' }).count()) === 1);
  // Scenario D: government fees are not revenue
  await fill('income', 'Ramganj Land Consultancy', 'Namjari Services', '20000', { nature: 'government_fees' });
  await page.goto(B + '/accounts'); await page.waitForSelector('[data-testid=finance-panel]'); await settle();
  ok('manager panel shows pending request', /1/.test(await page.locator('[data-testid=fin-pending]').innerText()));
  await page.screenshot({ path: `${SHOTS}/accounts-panel.png` });
  await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=fin-section]'); await settle();
  const inc = await page.locator('[data-testid=fin-income]').innerText();
  ok('CEO income excludes the held government fees', /5,000\.00/.test(inc) && !/25,000/.test(inc), inc.replace(/\s+/g, ' '));
  ok('CEO shows pending request and held funds', /1/.test(await page.locator('[data-testid=fin-pending]').innerText()) && /20,000\.00/.test(await page.locator('[data-testid=fin-held]').innerText()));
  await page.screenshot({ path: `${SHOTS}/ceo-finance.png` });

  // approve the pending request
  await page.goto(B + '/finance/expenses'); await settle();
  await page.getByRole('button', { name: 'Approve' }).first().click();
  await page.waitForTimeout(400); await page.locator('[role=dialog] button:has-text("Confirm")').click(); await page.waitForTimeout(1200); await settle();
  ok('approval records the expense', (await page.getByRole('button', { name: 'Approve' }).count()) === 0);

  // transactions + detail + document
  await page.goto(B + '/finance/transactions'); await settle();
  await page.getByRole('button', { name: /^EXP-/ }).first().click();
  await page.waitForSelector('[data-testid=tx-detail]');
  ok('detail dialog shows history', /History/.test(await page.textContent('[data-testid=tx-detail]')));
  await page.screenshot({ path: `${SHOTS}/tx-detail.png` });
  await page.locator('[role=dialog] a:has-text("Print receipt"), [role=dialog] [href*="/finance/document/"]').first().click();
  await page.waitForSelector('[data-testid=document]'); await settle();
  ok('voucher opens without a warning banner for a recorded expense', (await page.locator('[data-testid=doc-banner]').count()) === 0);
  await page.screenshot({ path: `${SHOTS}/voucher.png` });

  // draft document banner
  await page.goto(B + '/finance/income'); await page.waitForSelector('[data-testid=add-income]'); await settle();
  await page.click('[data-testid=add-income]');
  await page.selectOption('#f-company', { label: 'LSIT Agency' }); await page.selectOption('#f-cat', { label: 'Graphic Design' }); await page.selectOption('#f-account', { index: 1 });
  await page.fill('[data-testid=f-amount]', '700'); await page.click('[data-testid=f-draft]'); await settle();
  ok('draft saved', /Draft/.test(await page.textContent('main')));
  await page.getByRole('button', { name: /^INC-/ }).first().click(); await page.waitForSelector('[data-testid=tx-detail]');
  await page.locator('[role=dialog] [href*="/finance/document/"]').first().click(); await page.waitForSelector('[data-testid=document]');
  ok('draft receipt shows a not-proof banner', /not proof of payment/.test(await page.locator('[data-testid=doc-banner]').innerText()));

  // categories, accounts, recurring, reports
  await page.goto(B + '/finance/categories/income'); await page.waitForSelector('[data-testid=add-category]'); await settle();
  await page.click('[data-testid=add-category]'); await page.selectOption('#c-co', { label: 'Driving Academy' }); await page.fill('#c-name', 'Bike Training'); await page.waitForTimeout(400); await page.locator('[role=dialog] button:has-text("Confirm")').click(); await page.waitForTimeout(1200); await settle();
  ok('new category appears in the list', /Bike Training/.test(await page.textContent('main')));
  await page.goto(B + '/finance/accounts'); await page.waitForSelector('[data-testid=add-account]'); await settle();
  ok('accounts page lists balances', /5,000\.00/.test(await page.textContent('main')));
  await page.goto(B + '/finance/recurring'); await page.waitForSelector('[data-testid=add-recurring]'); await settle();
  await page.click('[data-testid=add-recurring]'); await page.selectOption('#r-co', { label: 'LSIT Agency' }); await page.fill('#r-title', 'Office rent'); await page.selectOption('#r-cat', { label: 'Office Rent' }); await page.selectOption('#r-acc', { index: 1 }); await page.fill('#r-amt', '15000'); await page.waitForTimeout(400); await page.locator('[role=dialog] button:has-text("Confirm")').click(); await page.waitForTimeout(1200); await settle();
  ok('recurring template listed', /Office rent/.test(await page.textContent('main')));
  await page.goto(B + '/finance/reports'); await page.waitForSelector('[data-testid=rep-group]'); await settle();
  ok('report shows category totals', /Course Fees/.test(await page.textContent('main')) || /Office Supplies/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/reports.png` });

  // themes, language, widths
  for (const route of ['/finance/transactions', '/finance/income']) {
    await page.goto(B + route); await settle();
    await setTheme('dark'); await page.screenshot({ path: `${SHOTS}${route.replace(/\//g, '-')}-dark.png` });
    await setLang('bn'); await settle(); await page.screenshot({ path: `${SHOTS}${route.replace(/\//g, '-')}-dark-bn.png` });
    ok('Bangla labels on ' + route, /লেনদেন|আয়/.test(await page.textContent('main')));
    await setTheme('light'); await setLang('en');
  }
  for (const [w, h] of [[1024, 800], [768, 900], [390, 844]]) {
    await page.setViewportSize({ width: w, height: h }); await page.goto(B + '/finance/transactions'); await settle();
    ok(`no horizontal page overflow at ${w}`, (await overflow()) <= 1, `${await overflow()}px`);
    if (w === 390) await page.screenshot({ path: `${SHOTS}/transactions-390.png` });
  }
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  console.log(failed ? `${failed} FAILED` : 'ALL PASSED');
  process.exit(failed ? 1 : 0);
})();
