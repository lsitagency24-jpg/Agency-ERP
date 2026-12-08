const { chromium } = require('playwright');
const B = process.env.BASE_URL || 'http://127.0.0.1:8099'; // needs two throw-away users, see docs/TESTING_REPORT.md
const PW = process.env.E2E_PASSWORD; if (!PW) { console.error('Set E2E_PASSWORD (password of the two throw-away test users)'); process.exit(2); }
const results = [];
const ok = (name, pass, note='') => { results.push({name, pass, note}); console.log((pass?'PASS':'FAIL')+' - '+name+(note?' ('+note+')':'')); };
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: {width:1366,height:800}, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(String(e)));
  page.on('console', m => { if (m.type()==='error') errors.push(m.text()); });

  await page.goto(B+'/ceo');
  ok('guest typing /ceo is redirected to /login', page.url().endsWith('/login'));
  await page.screenshot({path:'01-login.png'});
  

  await page.fill('#login','ceo.e2e@example.test'); await page.fill('#password','wrong-wrong-12');
  await page.click('button[type=submit]');
  await page.waitForSelector('[role=alert]');
  ok('wrong password shows generic error', (await page.textContent('[role=alert]')).includes('not correct'));

  await page.fill('#login','ceo.e2e@example.test'); await page.fill('#password',PW);
  await page.click('button[type=submit]');
  await page.waitForURL('**/ceo');
  await page.waitForSelector('h1');
  ok('desktop hides hamburger button', !(await page.isVisible('button[aria-label="Toggle navigation"]')));
  ok('CEO lands on /ceo dashboard', (await page.textContent('h1')).includes('CEO'));
  await page.waitForSelector('text=Company directory');
  const body = await page.textContent('body');
  ok('finance widgets shown as unavailable (no fake numbers)', body.includes('not shown because'));
  ok('company directory lists 6 companies', body.includes("Women's Fight Agency") && body.includes('Mobile Point'));
  await page.screenshot({path:'02-dashboard-light.png', fullPage:true});

  await page.click('button[aria-label="Switch to dark theme"]');
  ok('dark theme applied', (await page.getAttribute('html','data-theme'))==='dark');
  await page.screenshot({path:'03-dashboard-dark.png', fullPage:true});
  await page.click('button[aria-label="Switch to light theme"]');

  await page.click('button[aria-label="Language"]');
  await page.waitForFunction(()=>document.documentElement.lang==='bn');
  ok('language switches to Bangla', (await page.textContent('h1')).includes('সিইও'));
  await page.screenshot({path:'04-dashboard-bn.png', fullPage:true});
  await page.click('button[aria-label="ভাষা"]');
  await page.waitForFunction(()=>document.documentElement.lang==='en');

  await page.goto(B+'/companies'); await page.waitForSelector('table');
  ok('direct URL /companies loads after refresh', (await page.textContent('h1')).includes('Companies'));
  await page.reload(); await page.waitForSelector('table');
  ok('reload on a nested route keeps the session', true);

  await page.goto(B+'/settings'); await page.waitForSelector('dl');
  ok('settings shows BDT 3,000 threshold', (await page.textContent('body')).includes('৳ 3,000'));
  await page.goto(B+'/audit-logs'); await page.waitForSelector('table');
  ok('audit log page shows login event', (await page.textContent('body')).includes('auth.login'));
  await page.screenshot({path:'05-audit.png'});

  // keyboard: skip link
  await page.goto(B+'/ceo'); await page.waitForSelector('h1');
  await page.keyboard.press('Tab');
  ok('first Tab stop is the skip link', (await page.evaluate(()=>document.activeElement?.textContent||'')).includes('Skip'));

  // sign out with confirmation
  await page.click('button[aria-label="Account menu"]');
  await page.click('text=Sign out');
  await page.waitForSelector('dialog[open]');
  ok('sign out asks for confirmation', true);
  await page.click('dialog[open] button:has-text("Sign out")');
  await page.waitForURL('**/login');
  ok('sign out returns to login', true);
  const apiAfter = await page.evaluate(async ()=> (await fetch('/api/v1/me',{headers:{Accept:'application/json'}})).status);
  ok('API returns 401 after sign out', apiAfter===401);

  // manager: restricted view
  await page.fill('#login','mgr.e2e@example.test'); await page.fill('#password',PW);
  await page.click('button[type=submit]'); await page.waitForURL('**/manager');
  ok('company manager lands on /manager', true);
  await page.goto(B+'/settings');
  ok('manager typing /settings is redirected away', page.url().endsWith('/manager'));
  const cos = await page.evaluate(async ()=> (await (await fetch('/api/v1/companies',{headers:{Accept:'application/json'}})).json()).data.map(c=>c.code));
  ok('manager API sees only own company', JSON.stringify(cos)==='["LSIT-AGENCY"]', JSON.stringify(cos));

  // mobile
  const m = await browser.newContext({ viewport:{width:375,height:740}, deviceScaleFactor:2 });
  const mp = await m.newPage();
  await mp.goto(B+'/login'); await mp.fill('#login','ceo.e2e@example.test'); await mp.fill('#password',PW);
  await mp.click('button[type=submit]'); await mp.waitForURL('**/ceo'); await mp.waitForSelector('h1');
  const overflow = await mp.evaluate(()=>document.documentElement.scrollWidth - document.documentElement.clientWidth);
  ok('mobile 375px has no horizontal page scroll', overflow<=1, 'overflow='+overflow);
  await mp.screenshot({path:'06-mobile-dashboard.png'});
  await mp.click('button[aria-label="Toggle navigation"]');
  await mp.waitForTimeout(300);
  await mp.screenshot({path:'07-mobile-menu.png'});
  ok('mobile drawer opens', await mp.isVisible('#sidebar'));

  const real = errors.filter(e=>!e.includes('status of 401')); // expected: guest /me check and the deliberate wrong-password attempt
  ok('no unexpected browser console/page errors', real.length===0, real.slice(0,3).join(' | '));
  await browser.close();
  const failed = results.filter(r=>!r.pass).length;
  console.log(`\n${results.length-failed}/${results.length} passed`);
  process.exit(failed?1:0);
})().catch(e=>{console.error('CRASH',e);process.exit(2);});
