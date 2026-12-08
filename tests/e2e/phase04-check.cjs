// Phase 04 accounting browser check. Run only against a THROW-AWAY database (it posts test journals).
// Env: E2E_PASSWORD, BASE_URL (default http://127.0.0.1:8098), SHOTS (screenshot folder).
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8098';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (n, p, note = '') => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n + (note ? ' (' + note + ')' : '')); };

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error' && !/the server responded with a status of (4\d\d)/.test(m.text())) errors.push(m.text()); });
  await page.goto(B + '/login'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW); if ((await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo');
  const call = (method, path, body) => page.evaluate(async ([m, p, b]) => {
    const x = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const r = await fetch('/api/v1' + p, { method: m, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': x, 'X-Requested-With': 'XMLHttpRequest' }, body: b ? JSON.stringify(b) : undefined });
    return { status: r.status, json: await r.json().catch(() => ({})) };
  }, [method, path, body]);
  const setTheme = async (want) => { const d = await page.evaluate(() => document.documentElement.getAttribute('data-theme') === 'dark'); if ((want === 'dark') !== d) await page.locator('[data-testid=theme-toggle]').click(); await page.waitForTimeout(150); };
  const setLang = async (want) => { const bn = await page.evaluate(() => document.documentElement.lang === 'bn'); if ((want === 'bn') !== bn) await page.locator('[data-testid=lang-toggle]').click(); await page.waitForTimeout(200); };
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  const open = async (path, sel = 'h1') => { await page.goto(B + path); await page.waitForSelector(sel); await page.waitForLoadState('networkidle'); await page.waitForTimeout(200); };
  await setTheme('light'); await setLang('en');

  // 1. empty state before any book exists
  await open('/accounting');
  ok('overview shows the empty-books state', /No accounting book/i.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/overview-empty.png` });
  ok('sidebar has the accounting pages', (await page.locator('nav a[href$="/accounting/journals"]').count()) > 0);

  // 2. set up books from the Books page
  await open('/accounting/books');
  await page.click('button:has-text("Set up all missing books")'); await page.waitForSelector('tbody tr');
  await page.waitForFunction(() => document.querySelectorAll('tbody tr').length >= 2);
  ok('books were created from the page', (await page.locator('tbody tr').count()) >= 2);
  const books = (await call('GET', '/accounting/books')).json.data;
  const lsit = books.find((b) => b.company && /LSIT Agency/.test(b.company.name)) || books[0];
  await page.screenshot({ path: `${SHOTS}/books.png` });

  // 3. fiscal year and opening balances (API, because the opening flow is covered by the PHPUnit suite)
  ok('fiscal year created', (await call('POST', '/accounting/fiscal-years', { book: lsit.uuid, name: 'FY2026', starts_on: '2026-01-01', ends_on: '2026-12-31' })).status === 201);
  const accs = (await call('GET', `/accounting/accounts?book=${lsit.uuid}`)).json.data;
  const byCode = (c) => accs.find((a) => a.code === c);
  const fa = await call('POST', '/accounting/financial-accounts', { book: lsit.uuid, type: 'bank', display_name: 'Main Bank', provider: 'Test Bank', masked_identifier: '****4821' });
  ok('bank account created (masked)', fa.status === 201, 'status=' + fa.status);
  const bad = await call('POST', '/accounting/financial-accounts', { book: lsit.uuid, type: 'bank', display_name: 'Bad', masked_identifier: '1234567890123456' });
  ok('a full account number is refused', bad.status === 422, 'status=' + bad.status);
  const cash = byCode('1110'), cap = byCode('3100');
  await call('PUT', '/accounting/opening-balances', { book: lsit.uuid, as_of_date: '2026-01-01', items: [{ account: cash.uuid, debit: '10000.00' }, { account: cap.uuid, credit: '10000.00' }] });

  // opening balance page: submit and post through the UI
  await open('/accounting/opening-balances', 'h1');
  await page.evaluate((u) => localStorage.setItem('lsit.acc.book', u), lsit.uuid); await page.reload(); await page.waitForSelector('h1'); await page.waitForLoadState('networkidle');
  await page.screenshot({ path: `${SHOTS}/opening-balances.png` });
  await page.click('button:has-text("Submit for verification")'); await page.waitForSelector('button:has-text("Verify and post")');
  await page.click('button:has-text("Verify and post"):visible'); await page.waitForSelector('dialog[open]');
  await page.click('dialog[open] button:has-text("Verify and post")');
  await page.waitForFunction(() => /Posted/.test(document.querySelector('main')?.textContent || ''));
  ok('opening balances posted through the UI', true);
  ok('book is initialized', (await call('GET', '/accounting/books')).json.data.find((b) => b.uuid === lsit.uuid).initialization_status === 'initialized');

  // 4. new journal: live difference, unbalanced entry cannot be posted, balanced one can
  const revenue = accs.find((a) => a.account_class === 'revenue' && a.allow_posting);
  await open('/accounting/journals/new');
  await page.selectOption('select[aria-label="Account 1"]', cash.uuid); await page.fill('input[aria-label="Debit 1"]', '500.00');
  await page.selectOption('select[aria-label="Account 2"]', revenue.uuid); await page.fill('input[aria-label="Credit 2"]', '400.00');
  ok('live check says not balanced', /Not balanced/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/journal-form-unbalanced.png` });
  await page.click('button:has-text("Save draft")'); await page.waitForURL(/journals\/[0-9A-Z]{26}$/);
  await page.click('button:has-text("Post entry"):visible'); await page.waitForSelector('dialog[open]');
  await page.click('dialog[open] button:has-text("Post entry")');
  await page.waitForTimeout(600);
  ok('server refuses to post an unbalanced entry', !/JE-/.test(await page.textContent('h1')));
  await page.keyboard.press('Escape');
  await page.click('a:has-text("Edit draft")'); await page.waitForSelector('input[aria-label="Credit 2"]');
  await page.fill('input[aria-label="Credit 2"]', '500.00');
  ok('live check says balanced', /Balanced/.test(await page.textContent('main')));
  await page.click('button:has-text("Save draft")'); await page.waitForURL(/journals\/[0-9A-Z]{26}$/);
  await page.click('button:has-text("Post entry"):visible'); await page.waitForSelector('dialog[open]');
  await page.click('dialog[open] button:has-text("Post entry")');
  await page.waitForFunction(() => /JE-/.test(document.querySelector('h1')?.textContent || ''));
  ok('balanced entry posted and numbered', true, await page.textContent('h1'));
  ok('posted entry has no Edit/Post action', (await page.locator('a:has-text("Edit draft"):visible, button:has-text("Post entry"):visible').count()) === 0);
  await page.screenshot({ path: `${SHOTS}/journal-detail.png` });
  // reverse
  await page.click('button:has-text("Reverse entry"):visible'); await page.waitForSelector('dialog[open]');
  ok('reverse button disabled until a reason is typed', await page.locator('dialog[open] button:has-text("Reverse entry")').isDisabled());
  await page.fill('dialog[open] textarea', 'Posted by mistake (test)');
  await page.click('dialog[open] button:has-text("Reverse entry")');
  await page.waitForFunction(() => /Reversed/.test(document.querySelector('main')?.textContent || ''));
  ok('entry shows Reversed with a link to its reversal', (await page.locator('main a[href*="/accounting/journals/"]').count()) > 0);

  // 5. pages render with real data; ledger running balance; trial balance balanced
  await open('/accounting/journals'); ok('journal list shows entries', (await page.locator('tbody tr').count()) >= 3);
  await page.screenshot({ path: `${SHOTS}/journals.png` });
  await open('/accounting/accounts'); ok('chart of accounts lists accounts', (await page.locator('tbody tr').count()) > 10);
  await page.screenshot({ path: `${SHOTS}/chart.png` });
  await open('/accounting/financial-accounts'); ok('cash/bank list shows the bank account, balance 0.00', /Main Bank/.test(await page.textContent('tbody')));
  await page.screenshot({ path: `${SHOTS}/cash-bank.png` });
  await open('/accounting/ledger');
  await page.selectOption('select[aria-label="Account"]', cash.uuid); await page.waitForSelector('tbody tr');
  ok('ledger shows running balance for cash', /10,000\.00/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/ledger.png` });
  await open('/accounting/trial-balance'); await page.waitForSelector('tbody tr');
  ok('trial balance says debits equal credits', /Debits equal credits/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/trial-balance.png` });
  await open('/accounting/periods'); await page.waitForSelector('tbody tr');
  ok('12 monthly periods listed', (await page.locator('tbody tr').count()) === 12);
  await page.screenshot({ path: `${SHOTS}/periods.png` });
  await open('/accounting/reports'); await page.waitForTimeout(400);
  await page.screenshot({ path: `${SHOTS}/reports-pl.png` });
  await page.click('[role=tab]:has-text("Balance sheet")'); await page.waitForTimeout(500);
  ok('balance sheet balances', /Assets equal liabilities/.test(await page.textContent('main')));
  await page.screenshot({ path: `${SHOTS}/reports-bs.png` });
  await open('/accounting'); await page.waitForTimeout(300);
  await page.screenshot({ path: `${SHOTS}/overview.png` });

  // 6. mobile: no horizontal overflow on the new pages; light/dark and Bangla screenshots
  await page.setViewportSize({ width: 390, height: 800 });
  for (const p of ['/accounting', '/accounting/journals', '/accounting/journals/new', '/accounting/trial-balance', '/accounting/accounts', '/accounting/reports', '/accounting/periods']) {
    await open(p); ok(`no horizontal overflow at 390px: ${p}`, (await overflow()) <= 1, 'x=' + (await overflow()));
  }
  await open('/accounting/journals'); await page.screenshot({ path: `${SHOTS}/journals-mobile.png`, fullPage: true });
  await setTheme('dark'); await open('/accounting'); await page.screenshot({ path: `${SHOTS}/overview-dark-mobile.png`, fullPage: true });
  await page.setViewportSize({ width: 1440, height: 900 });
  await open('/accounting/trial-balance'); await page.screenshot({ path: `${SHOTS}/trial-balance-dark.png` });
  await setTheme('light'); await setLang('bn');
  await open('/accounting/journals'); ok('Bangla journals page', /জার্নাল/.test(await page.textContent('h1')));
  await page.screenshot({ path: `${SHOTS}/journals-bn.png` });
  await open('/accounting/reports'); await page.screenshot({ path: `${SHOTS}/reports-bn.png` });
  await open('/accounting'); await page.screenshot({ path: `${SHOTS}/overview-bn.png` });
  await setLang('en');

  ok('no browser console errors or page exceptions', errors.length === 0, errors.slice(0, 3).join(' | '));
  await browser.close();
  console.log(failed ? `\n${failed} FAILED` : '\nALL PASSED');
  process.exit(failed ? 1 : 0);
})();
