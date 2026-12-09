// Phase 06 step 1 browser check. Run only against a THROW-AWAY database (it creates records).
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
  const settle = async () => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(300); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  const main = async () => (await page.textContent('main')) || '';

  await settle();
  const links = await page.$$eval('#sidebar a', (els) => els.map((e) => e.getAttribute('href')));
  for (const p of ['/finance/parties', '/finance/invoices', '/finance/payments', '/finance/receivables']) ok('sidebar link ' + p, links.includes(p));

  // Prime default accounts/categories through the finance options call, then add a customer.
  await page.goto(B + '/finance/income'); await settle();
  await page.goto(B + '/finance/parties'); await page.waitForSelector('[data-testid=add-party]'); await settle();
  await page.click('[data-testid=add-party]');
  await page.selectOption('#p-co', { label: 'LSIT Agency' });
  await page.fill('#p-name', 'Rahim Traders'); await page.fill('#p-ph', '01711000111');
  await page.click('[data-testid=save-party]'); await settle();
  ok('customer saved and listed', /Rahim Traders/.test(await main()));
  await page.click('[data-testid=add-party]'); await page.selectOption('#p-co', { label: 'LSIT Agency' });
  await page.fill('#p-name', 'Rahim Traders'); await page.click('[data-testid=save-party]');
  await page.waitForSelector('[data-testid=dup-warning]');
  ok('duplicate customer is warned', true);
  await page.keyboard.press('Escape'); await page.reload(); await settle();

  // Invoice: two lines, preview total, draft, issue
  await page.goto(B + '/finance/invoices'); await page.waitForSelector('[data-testid=new-invoice]'); await settle();
  await page.click('[data-testid=new-invoice]');
  await page.selectOption('#i-party', { index: 1 });
  const row = () => page.locator('[data-testid=line]').nth(0);
  await row().locator('input').nth(0).fill('Website design'); await row().locator('input').nth(1).fill('2'); await row().locator('input').nth(2).fill('1500');
  await page.click('[data-testid=add-line]');
  const r2 = page.locator('[data-testid=line]').nth(1);
  await r2.locator('input').nth(0).fill('Hosting'); await r2.locator('input').nth(1).fill('1.5'); await r2.locator('input').nth(2).fill('1000.50');
  const tot = await page.textContent('[data-testid=totals]');
  ok('total preview exact (3,000 + 1,500.75)', /4,500\.75/.test(tot || ''), tot || '');
  await page.screenshot({ path: `${SHOTS}/invoice-form.png` });
  await page.click('[data-testid=save-draft]'); await settle();
  ok('draft listed as Draft', /Draft/.test(await main()));
  await page.getByRole('button', { name: 'Draft' }).first().click(); await page.waitForSelector('[data-testid=invoice-detail]');
  await page.click('[data-testid=issue-invoice]'); await page.click('[data-testid=confirm-issue]'); await settle();
  await page.waitForSelector('[data-testid=invoice-detail]');
  ok('issued with outstanding 4,500.75', /4,500\.75/.test((await page.textContent('[data-testid=detail-outstanding]')) || ''));
  await page.screenshot({ path: `${SHOTS}/invoice-detail.png` });

  // Partial payment with allocation
  await page.click('[data-testid=receive-for-invoice]'); await page.waitForSelector('[data-testid=receive-form]');
  await page.selectOption('#r-acc', { index: 1 });
  await page.fill('#r-amt', '1000');
  await page.locator('[data-testid=receive-form] button:has-text("Fill")').first().click();
  ok('allocation fills 1,000 with no remainder', /Left over[^0-9]*0\.00/.test((await page.textContent('[data-testid=alloc-summary]')) || ''), (await page.textContent('[data-testid=alloc-summary]')) || '');
  await page.click('[data-testid=save-payment]'); await settle();
  await page.goto(B + '/finance/receivables'); await page.waitForSelector('[data-testid=receivables]'); await settle();
  ok('receivable now 3,500.75', /3,500\.75/.test((await page.textContent('[data-testid=rec-total]')) || ''));
  await page.screenshot({ path: `${SHOTS}/receivables.png` });

  // Advance: 600 against the same customer, kept as advance
  await page.goto(B + '/finance/payments'); await page.waitForSelector('[data-testid=receive-payment]'); await settle();
  await page.click('[data-testid=receive-payment]');
  await page.selectOption('#r-party', { index: 1 }); await page.selectOption('#r-acc', { index: 1 }); await page.fill('#r-amt', '600');
  ok('save blocked until advance is confirmed', await page.locator('[data-testid=save-payment]').isDisabled());
  await page.check('[data-testid=keep-advance]'); await page.click('[data-testid=save-payment]'); await settle();
  ok('advance payment listed', /600\.00/.test(await main()));
  await page.screenshot({ path: `${SHOTS}/payments.png` });

  // Print documents
  await page.goto(B + '/finance/invoices'); await settle();
  await page.getByRole('button', { name: /^INV-/ }).first().click(); await page.waitForSelector('[data-testid=invoice-detail]');
  await page.getByRole('link', { name: 'Print' }).click(); await page.waitForSelector('[data-testid=invoice-doc]'); await settle();
  ok('invoice document shows number and total', /INV-/.test(await main()) && /4,500\.75/.test(await main()));
  await page.screenshot({ path: `${SHOTS}/invoice-print.png` });

  // CEO overview
  await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=fin-income]'); await settle();
  ok('CEO shows receivables and advances', (await page.locator('[data-testid=fin-receivables]').count()) === 1 && (await page.locator('[data-testid=fin-advances]').count()) === 1);
  await page.screenshot({ path: `${SHOTS}/ceo.png` });

  for (const p of ['/finance/parties', '/finance/invoices', '/finance/payments', '/finance/receivables']) { await page.goto(B + p); await settle(); ok('no horizontal overflow ' + p, (await overflow()) <= 1); }
  await page.setViewportSize({ width: 390, height: 800 });
  for (const p of ['/finance/invoices', '/finance/receivables']) { await page.goto(B + p); await settle(); ok('mobile no overflow ' + p, (await overflow()) <= 1); }
  ok('no console errors', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  console.log(failed ? `${failed} FAILED` : 'ALL PASSED'); process.exit(failed ? 1 : 0);
})();
