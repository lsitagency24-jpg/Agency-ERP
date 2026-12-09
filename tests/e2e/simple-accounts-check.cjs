// Simple accounts browser check. Run only against a THROW-AWAY database (it creates entries).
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
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(250); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  const txt = (id) => page.locator(`[data-testid=${id}]`).first().innerText();
  await setLang('en'); await setTheme('light');

  // sidebar
  const groups = await page.$$eval('#sidebar nav > div button[aria-controls]', (els) => els.map((e) => e.textContent.trim()));
  ok('sidebar order starts Dashboard, Accounting, Management Tracking', groups.slice(0, 3).join('|') === 'Dashboard|Accounting|Management Tracking', groups.join('|'));
  ok('old ledger pages are not in the sidebar', (await page.locator('#sidebar a[href$="/accounting/journals"]').count()) === 0);
  ok('simple pages are in the sidebar', (await page.locator('#sidebar a[href="/accounts"]').count()) === 1 && (await page.locator('#sidebar a[href="/accounts/entries"]').count()) === 1);

  // empty state
  await page.goto(B + '/accounts'); await page.waitForSelector('[data-testid=accounts-overview]'); await settle();
  ok('empty state shown before any entry', /Nothing recorded/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/accounts-empty.png` });

  // add income (partly received) and expense through the UI
  await page.goto(B + '/accounts/entries'); await page.waitForSelector('[data-testid=add-income]'); await settle();
  await page.click('[data-testid=add-income]');
  await page.selectOption('#f-company', { index: 1 });
  await page.fill('#f-cat', 'Visa processing'); await page.fill('#f-party', 'Test customer');
  await page.fill('[data-testid=f-amount]', '1000'); await page.fill('[data-testid=f-received]', '600');
  await page.click('[data-testid=f-save]'); await settle();
  ok('income saved and listed', /Visa processing/.test(await page.textContent('main')));
  await page.getByRole('button', { name: 'Add expense' }).first().click();
  await page.selectOption('#f-company', { index: 1 }); await page.fill('#f-cat', 'Office rent'); await page.fill('[data-testid=f-amount]', '200');
  await page.click('[data-testid=f-save]'); await settle();
  ok('expense saved and listed', /Office rent/.test(await page.textContent('main')));
  await page.click('[data-testid=f-save]', { timeout: 1500 }).catch(() => {}); // dialog is closed; nothing to do
  await page.screenshot({ path: `${SHOTS}/entries.png` });

  // validation shows a message, does not save
  await page.getByRole('button', { name: 'Add income' }).first().click();
  await page.selectOption('#f-company', { index: 1 }); await page.fill('[data-testid=f-amount]', '-5');
  await page.click('[data-testid=f-save]'); await page.waitForTimeout(500);
  ok('bad amount shows an error and keeps the form', (await page.locator('[role=alert]').count()) > 0);
  await page.locator('[role=dialog] button:has-text("Close")').click();

  // overview numbers
  await page.goto(B + '/accounts'); await page.waitForSelector('[data-testid=sa-income]'); await settle();
  const g = async () => ({ income: await txt('sa-income'), expense: await txt('sa-expense'), profit: await txt('sa-profit'), dues: await txt('sa-dues') });
  let v = await g();
  ok('income collected 600', /600\.00/.test(v.income), v.income.replace(/\n/g, ' '));
  ok('expenses 200', /200\.00/.test(v.expense));
  ok('profit 400', /400\.00/.test(v.profit));
  ok('dues 400', /400\.00/.test(v.dues));
  ok('work-type table lists categories', /Visa processing/.test(await page.textContent('main')) && /Office rent/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/accounts-overview-light-en.png`, fullPage: true });

  // sector chip click filters directly (no apply button)
  const chips = await page.locator('[data-testid=sector-chips] button').count();
  ok('sector chips for every company', chips >= 7, `${chips}`);
  await page.locator('[data-testid=sector-chips] button').nth(2).click(); await settle();
  ok('clicking another sector shows its own (empty) totals', /0\.00/.test(await txt('sa-income')));
  await page.locator('[data-testid=sector-chips] button').nth(0).click(); await settle();
  ok('all sectors restores the totals', /600\.00/.test(await txt('sa-income')));

  // receive the due payment
  await page.goto(B + '/accounts/entries'); await settle();
  await page.getByRole('button', { name: 'Receive payment' }).first().click();
  await page.getByRole('button', { name: 'Save payment' }).click(); await settle();
  await page.goto(B + '/accounts'); await page.waitForSelector('[data-testid=sa-dues]'); await settle();
  v = await g();
  ok('after receiving the due: income 1,000.00', /1,000\.00/.test(v.income), v.income.replace(/\n/g, ' '));
  ok('after receiving the due: dues 0.00', /0\.00/.test(v.dues));
  ok('after receiving the due: profit 800.00', /800\.00/.test(v.profit));

  // CEO dashboard shows the same figures and links to the sector
  await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=fin-section]'); await settle();
  ok('CEO dashboard income matches', /1,000\.00/.test(await txt('fin-income')));
  ok('CEO dashboard profit matches', /800\.00/.test(await txt('fin-profit')));
  await page.screenshot({ path: `${SHOTS}/ceo-with-figures.png`, fullPage: true });
  await page.locator('[data-testid=company-panels] article button').first().click(); await page.waitForURL('**/accounts'); await settle();
  ok('company panel opens that sector in the account overview', (await page.locator('[data-testid=sector-chips] .is-on').count()) === 1 && !/All sectors/.test(await page.locator('[data-testid=sector-chips] .is-on').innerText()));

  // cancel an entry
  await page.goto(B + '/accounts/entries'); await settle();
  await page.getByRole('button', { name: 'Cancel entry' }).first().click();
  await page.fill('#v-reason', 'Entered by mistake'); await page.getByRole('button', { name: 'Cancel this entry' }).click(); await settle();
  await page.goto(B + '/accounts'); await page.locator('[data-testid=sector-chips] button').nth(0).click(); await page.waitForSelector('[data-testid=sa-expense]'); await settle();

  // Bangla, dark, widths
  await setLang('bn'); await setTheme('dark');
  await page.screenshot({ path: `${SHOTS}/accounts-overview-dark-bn.png`, fullPage: true });
  ok('Bangla labels', /মোট আয়/.test(await page.textContent('main')) && /মোট বকেয়া/.test(await page.textContent('main')));
  for (const [w, h] of [[1024, 800], [390, 844]]) {
    await page.setViewportSize({ width: w, height: h }); await page.waitForTimeout(250);
    ok(`no horizontal overflow at ${w}`, (await overflow()) <= 1, `${await overflow()}px`);
    await page.screenshot({ path: `${SHOTS}/accounts-${w}-bn.png`, fullPage: true });
  }
  await page.goto(B + '/accounts/entries'); await settle();
  ok('entries page no overflow at 390', (await overflow()) <= 1, `${await overflow()}px`);
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  console.log(failed ? `\n${failed} FAILED` : '\nALL PASSED'); process.exit(failed ? 1 : 0);
})();
