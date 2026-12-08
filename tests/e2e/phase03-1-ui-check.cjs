// Phase 03.1 UI check: screenshots + layout assertions across widths, themes and languages.
// Needs the same throw-away CEO user as phase03-check.cjs. Env: E2E_PASSWORD, BASE_URL, SHOTS.
const { chromium } = require('playwright');
const fs = require('fs');
const B = process.env.BASE_URL || 'http://127.0.0.1:8099';
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD'); process.exit(2); }
const SHOTS = process.env.SHOTS || '.'; fs.mkdirSync(SHOTS, { recursive: true });
let failed = 0;
const ok = (n, p, note = '') => { if (!p) failed++; console.log((p ? 'PASS' : 'FAIL') + ' - ' + n + (note ? ' (' + note + ')' : '')); };
const widths = [1920, 1440, 1366, 1024, 768, 390];

async function login(page) {
  await page.goto(B + '/login'); await page.waitForLoadState('networkidle'); await page.waitForSelector('#login');
  for (let i = 0; i < 3; i++) { await page.fill('#login', 'ceo.e2e@example.test'); await page.fill('#password', PW);
    if ((await page.inputValue('#login')) && (await page.inputValue('#password')) === PW) break; }
  await page.click('button[type=submit]'); await page.waitForURL('**/ceo'); await page.waitForSelector('[data-testid=people-cards]');
}
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
  await login(page);

  // preferences are saved per user, so normalise them first
  const setTheme = async (want) => {
    const isDark = await page.evaluate(() => document.documentElement.getAttribute('data-theme') === 'dark');
    if ((want === 'dark') !== isDark) await page.locator('[data-testid=theme-toggle]').click();
    await page.waitForTimeout(150);
  };
  const setLang = async (want) => {
    const isBn = await page.evaluate(() => document.documentElement.lang === 'bn');
    if ((want === 'bn') !== isBn) await page.locator('[data-testid=lang-toggle]').click();
    await page.waitForTimeout(200);
  };
  await setTheme('light'); await setLang('en');
  // sidebar widths
  await page.setViewportSize({ width: 1440, height: 900 });
  const w1 = await page.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().width);
  ok('sidebar is 248px expanded', Math.round(w1) === 248, 'w=' + w1);
  await page.locator('button[aria-label*="ollapse"]').click(); await page.waitForTimeout(400);
  const w2 = await page.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().width);
  ok('sidebar is 72px collapsed', Math.round(w2) === 72, 'w=' + w2);
  await page.hover('nav a[data-tip="Companies"]'); await page.waitForTimeout(200);
  await page.screenshot({ path: `${SHOTS}/collapsed-tooltip-1440.png` });
  const tip = await page.evaluate(() => getComputedStyle(document.querySelector('nav a[data-tip="Companies"]'), '::after').content);
  ok('collapsed mode shows a tooltip with the label', /Companies/.test(tip), tip);
  await page.click('button[aria-label*="xpand"]'); await page.waitForTimeout(300);

  // widths x light/dark x en/bn on the dashboard
  for (const w of widths) {
    await page.setViewportSize({ width: w, height: 900 });
    await setTheme('light'); await setLang('en'); await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=people-cards]'); await page.waitForTimeout(250);
    const o = await overflow(page);
    ok(`no horizontal page overflow at ${w}px`, o <= 1, 'over=' + o);
    await page.screenshot({ path: `${SHOTS}/dashboard-light-en-${w}.png`, fullPage: true });
  }
  for (const [theme, lang, w] of [['dark', 'en', 1440], ['light', 'bn', 1440], ['dark', 'bn', 1440], ['dark', 'en', 390], ['light', 'bn', 390]]) {
    await page.setViewportSize({ width: w, height: 900 });
    await setTheme(theme); await setLang(lang); await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=people-cards]'); await page.waitForTimeout(250);
    ok(`no overflow ${theme}/${lang}/${w}`, (await overflow(page)) <= 1);
    await page.screenshot({ path: `${SHOTS}/dashboard-${theme}-${lang}-${w}.png`, fullPage: true });
  }
  await setTheme('light'); await setLang('en');

  // list + form + dialog pages at desktop and mobile
  for (const [name, url] of [['users', '/users'], ['companies', '/companies'], ['roles', '/roles'], ['user-new', '/users/new']]) {
    for (const w of [1440, 390]) {
      await page.setViewportSize({ width: w, height: 900 });
      await page.goto(B + url); await page.waitForLoadState('networkidle'); await page.waitForTimeout(300);
      ok(`${name} no overflow at ${w}`, (await overflow(page)) <= 1, 'over=' + (await overflow(page)));
      await page.screenshot({ path: `${SHOTS}/${name}-${w}.png`, fullPage: true });
    }
  }
  // mobile drawer
  await page.setViewportSize({ width: 390, height: 800 }); await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=people-cards]');
  await page.locator('button[aria-controls=sidebar]').click(); await page.waitForTimeout(350);
  await page.screenshot({ path: `${SHOTS}/mobile-drawer-390.png` });
  const drawerVisible = await page.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().left >= 0);
  ok('mobile drawer opens', drawerVisible);
  await page.keyboard.press('Tab');
  // keyboard focus visible
  await page.setViewportSize({ width: 1440, height: 900 }); await page.goto(B + '/ceo'); await page.waitForSelector('[data-testid=people-cards]');
  for (let i = 0; i < 6; i++) await page.keyboard.press('Tab');
  const focusOutline = await page.evaluate(() => { const e = document.activeElement; const s = getComputedStyle(e); return s.outlineStyle + ' ' + s.outlineWidth; });
  ok('keyboard focus shows a visible outline', /solid 2px/.test(focusOutline), focusOutline);
  await page.screenshot({ path: `${SHOTS}/focus-1440.png` });

  const real = errors.filter((e) => !/favicon|net::ERR|status of 401/.test(e));
  ok('no console or page errors', real.length === 0, real.slice(0, 3).join(' | '));
  await browser.close();
  console.log(failed ? `FAILED ${failed}` : 'ALL PASS'); process.exit(failed ? 1 : 0);
})();
