/*
 * Going back, and seeing that something is loading, in a real Chrome.
 *
 * Signs in to a training copy and uses the desktop workspace as a person
 * would: menus, links, tabs, the browser's Back, slow answers, lost answers,
 * downloads. Slow and lost answers are made here, in the browser; nothing is
 * saved on the server.
 *
 * Needs playwright-core (not part of the project) and Chrome:
 *   npm i playwright-core     (in any folder; then NODE_PATH=<that folder>/node_modules)
 *   BASE=https://testbed.paxhi.org EMAIL=... PASSWORD_FILE=... node scripts/navigation_e2e.cjs
 * The account must be able to see students, courses, the audit log and data migration.
 */
const { chromium } = require('playwright-core');
const fs = require('fs');

const BASE = process.env.BASE || 'https://testbed.paxhi.org';
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const SHOTS = process.env.SHOTS || '';
const sleep = ms => new Promise(r => setTimeout(r, ms));
let passed = 0, failed = 0;
const check = (label, ok, detail) => { ok ? passed++ : failed++; console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${label}${detail !== undefined && !ok ? '  ' + JSON.stringify(detail) : ''}`); };

(async () => {
    const browser = await chromium.launch({ executablePath: CHROME });
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const p = await ctx.newPage();
    const errors = [];
    p.on('pageerror', e => errors.push(e.message));
    p.on('dialog', d => d.accept());

    await p.goto(BASE + '/admin/login');
    await p.fill('#email', process.env.EMAIL);
    await p.fill('#password', fs.readFileSync(process.env.PASSWORD_FILE, 'utf8').trim());
    await Promise.all([p.waitForNavigation(), p.click('#sl-form [type=submit]')]);
    await sleep(2000);

    const fr = () => p.frameLocator('#ws-frames iframe.on');
    const look = () => p.evaluate(() => {
        const vis = d => !!d.querySelector('#app-loading.is-visible');
        const slowOf = d => {    // what the card says, once it says more than "One moment"
            const s = d.querySelector('#app-loading.is-visible'); if (!s || (!s.querySelector('.app-loading__more').textContent && s.querySelector('.app-loading__slow').hidden)) return '';
            return [...s.querySelectorAll('.app-loading__word, .app-loading__more, .app-loading__slow:not([hidden]) button:not([hidden])')].map(x => x.textContent.trim()).join(' ');
        };
        const box = document.querySelector('#app-loading').getBoundingClientRect(), area = document.querySelector('#ws-frames').getBoundingClientRect();
        const f = document.querySelector('#ws-frames iframe.on');
        let d = null; try { d = f.contentDocument; } catch (e) { /* none */ }
        return {
            same: window.__same === 1, addr: location.pathname + location.search,
            tabs: [...document.querySelectorAll('#ws-tabs .ws-tab')].map(a => a.textContent.replace('×', '').trim()),
            on: (document.querySelector('#ws-tabs .ws-tab.active') || {}).textContent.replace('×', '').trim(),
            tabBusy: !!document.querySelector('#ws-tabs .ws-tab.active.loading'),
            urls: [...document.querySelectorAll('#ws-frames iframe')].map(x => { try { return x.contentWindow.location.pathname; } catch (e) { return '?'; } }),
            here: d ? f.contentWindow.location.pathname + f.contentWindow.location.search : '',
            loading: vis(document) || (d ? vis(d) : false),
            slow: slowOf(document) || (d ? slowOf(d) : ''),
            only: ['left', 'top', 'width', 'height'].every(k => Math.abs(box[k] - area[k]) < 2),     // it covers the tab, and nothing else
            bar: document.querySelector('#app-loading-bar').className.includes('is-go'),
            backOff: document.querySelector('[data-ws=back]').disabled,
        };
    });
    const until = async (test, ms = 15000) => { const end = Date.now() + ms; let s; do { try { s = await look(); if (test(s)) return s; } catch (e) { /* moving */ } await sleep(150); } while (Date.now() < end); return s; };
    const menu = async (top, item) => { await p.click(`#ws-titlebar .ws-top:has-text("${top}")`); await p.click(`#ws-titlebar .ws-link:text-is("${item}")`); };
    const back = async () => { await p.goBack({ timeout: 1500 }).catch(() => {}); };
    const tab = name => p.click(`#ws-tabs .ws-tab:has-text("${name}")`);
    const settle = path => until(s => !s.loading && !s.tabBusy && s.here.split('?')[0] === path);
    const LIST = '/admin/admission/student', COURSES = '/admin/academic/subject';
    const student = 'a[href*="/admin/admission/student/"]:not([href$="create"])';

    console.log('Going back');
    await p.evaluate(() => { window.__same = 1; });
    await menu('Students', 'Student List'); let s = await settle(LIST);
    check('a menu opens a tab', s.on === 'Student' && s.addr === LIST, s);
    await fr().locator(student).first().click();
    s = await until(s => /\/student\/\d+$/.test(s.here) && !s.loading && !s.tabBusy);
    const who = s.here;
    check('a link moves that tab on, and the address follows', /\/student\/\d+$/.test(who) && s.addr === who, s);
    await menu('Academic', 'Courses'); await settle(COURSES);
    await fr().locator('.pcoded-content a[href$="/admin/academic/subject/create"]').first().click();
    s = await settle(COURSES + '/create');
    check('a second tab moves on by itself', s.here === COURSES + '/create' && s.tabs.length === 3, s);
    await tab('Student'); await until(s => s.here === who);
    await back(); s = await settle(LIST);
    check('the browser\'s Back goes back on the tab on screen', s.here === LIST && s.on === 'Student', s);
    check('and leaves the hidden tab alone', s.urls.includes(COURSES + '/create'), s.urls);
    check('without reloading the window', s.same);
    await back(); s = await until(s => s.on !== 'Student');
    check('with nothing behind it, Back returns to the tab you came from', s.here === COURSES + '/create', s);
    await back(); s = await settle(COURSES);
    check('and goes on from there', s.here === COURSES, s);
    for (let i = 0; i < 6 && s.on !== 'Dashboard'; i++) { await back(); await sleep(1200); s = await until(s => !s.loading); }
    check('further Backs end on the Dashboard, still in the application', s.on === 'Dashboard' && s.same && s.addr.startsWith('/admin'), s);
    check('with both tabs still open', s.tabs.length === 3, s.tabs);

    await tab('Student'); await until(s => s.here === LIST);
    await fr().locator('body').evaluate(b => b.ownerDocument.defaultView.scrollTo(0, 300));
    const y = () => fr().locator('body').evaluate(b => b.ownerDocument.defaultView.scrollY);
    const left = await y();
    await fr().locator(student).first().evaluate(a => a.click()); await until(s => s.here === who && !s.loading);
    await p.click('[data-ws="back"]'); s = await settle(LIST);
    check('the toolbar\'s Back does the same', s.here === LIST, s);
    await sleep(800); const now = await y(); check('and the list is where it was left', left > 0 && Math.abs(now - left) < 5, { left, now });
    await p.click('[data-ws="forward"]'); s = await settle(who);
    check('and Forward', s.here === who, s);
    await fr().locator('body').press('Alt+ArrowLeft'); s = await settle(LIST);
    check('and Alt+←', s.here === LIST, s);
    await fr().locator(student).first().click(); await until(s => s.here === who && !s.loading);
    await p.mouse.move(700, 500);
    const cdp = await ctx.newCDPSession(p);
    for (const type of ['mousePressed', 'mouseReleased']) await cdp.send('Input.dispatchMouseEvent', { type, x: 700, y: 500, button: 'back', clickCount: 1 });
    await sleep(700); s = await settle(LIST);
    check('and the mouse\'s back button', s.here === LIST && s.same, s);

    await menu('Settings', 'My Profile').catch(() => {});
    await p.keyboard.press('Escape').catch(() => {});
    const warn = p.locator('dialog.ws-confirm .primary'); if (await warn.count()) await warn.click();
    await sleep(3000);

    console.log('A script that moves the page, and a filter');
    while (await p.locator('#ws-tabs .ws-x').count()) { await p.locator('#ws-tabs .ws-x').first().click(); await sleep(400); }
    check('closing the tabs leaves the Dashboard', (await look()).on === 'Dashboard' && (await look()).same);
    await menu('Reports', 'Audit Trails'); s = await until(s => /audit/.test(s.here) && !s.loading);
    const audit = s.here;
    const depth = await p.evaluate(() => history.length);
    await fr().locator('#auForm button.eq-btn-primary').first().evaluate(b => b.click());   // in a folded panel
    s = await until(s => s.here.startsWith(audit + '?') && !s.loading);
    check('a filter form answers in its tab', s.here.startsWith(audit + '?') && s.urls.filter(u => u.startsWith(audit)).length === 1, s);
    await fr().locator('body').evaluate((b, u) => { b.ownerDocument.defaultView.location.href = u + '?page=2'; }, audit);
    s = await until(s => s.here === audit + '?page=2' && !s.loading);
    check('a script can move it too', s.here === audit + '?page=2', s);
    await back(); s = await until(s => s.here !== audit + '?page=2' && !s.loading);
    check('Back undoes the script\'s move', s.here.startsWith(audit + '?') && s.on !== 'Dashboard', s);
    await back(); s = await until(s => s.here === audit && !s.loading);
    check('and the filter', s.here === audit, s);
    check('the window was never reloaded', s.same && depth > 0);

    console.log('A slow answer');
    let hold = 26000;
    await ctx.route(/\/admin\/academic\/subject(\?|$)/, async r => { await sleep(hold); r.continue().catch(() => {}); });
    let t0 = Date.now(); await menu('Academic', 'Courses');
    const at = async sec => { await sleep(Math.max(0, sec * 1000 - (Date.now() - t0))); return look(); };
    s = await at(2); check('the loading screen is up at once', s.loading && !s.slow, s);
    check('over that tab only, with a bar at the top', s.only && s.bar, s);
    await tab('Audit'); s = await until(s => !s.loading, 1500);
    check('another tab can be used meanwhile', /Audit/.test(s.on) && !s.loading && s.here === audit, s);
    await tab('Courses'); await sleep(300); s = await look();
    check('and the one that is loading says so when you return', /Courses|Loading|…/.test(s.on) && s.loading && s.tabBusy, s);
    await p.click('#ws-titlebar .ws-top:has-text("Students")'); await sleep(200);
    const onTop = await p.evaluate(() => { const l = document.querySelectorAll('#ws-titlebar .ws-mi.open .ws-link')[6], r = l.getBoundingClientRect(); return document.elementFromPoint(r.left + 9, r.top + 9) === l; });
    if (SHOTS) await p.screenshot({ path: SHOTS + '/menu-open.png' });
    await p.keyboard.press('Escape'); await sleep(200); s = await look();
    check('a menu opens over it, and Escape closes the menu, not the wait', onTop && s.loading && s.tabBusy && !(await p.locator('#ws-titlebar .ws-mi.open').count()), { onTop, s });
    s = await at(8); check('soon it says the page is on its way', /Nearly there/.test(s.slow) && !/Stop/.test(s.slow), s.slow);
    s = await at(16); check('after 12 seconds it offers to try again, or to stop', s.loading && /This takes long/.test(s.slow) && /Try again Stop waiting/.test(s.slow), s);
    if (SHOTS) await p.screenshot({ path: SHOTS + '/slow-page.png' });
    s = await at(18); check('it is still there after 15 seconds', s.loading && s.tabBusy, s);
    s = await at(23); check('and after 20', s.loading && s.tabBusy, s);
    s = await until(s => s.here === COURSES && !s.loading, 20000);
    check('until the screen arrives', s.here === COURSES && !s.loading && !s.tabBusy, s);

    await p.click('#ws-tabs .ws-tab.active .ws-x'); await sleep(400);
    await tab('Audit'); await sleep(300);
    t0 = Date.now(); await menu('Academic', 'Courses'); await at(13);
    await p.click('#app-loading .app-loading__stop'); s = await until(s => !s.loading, 3000);
    check('"Stop waiting" returns to the screen you were on', /Audit/.test(s.on) && s.here === audit && !s.loading, s);
    t0 = Date.now(); await menu('Academic', 'Courses'); await at(1.5); await back(); s = await until(s => !s.loading, 3000);
    check('so does Back while it loads', s.here === audit && !s.loading, s);
    await menu('Academic', 'Courses'); await sleep(900); await p.keyboard.press('Escape'); s = await until(s => !s.loading, 3000);
    check('and Escape, though the empty tab has the keys', s.here === audit && !s.loading, s);
    hold = 60000; t0 = Date.now(); await menu('Academic', 'Courses'); await at(13); hold = 0;
    await p.click('#app-loading .app-loading__again'); s = await until(s => s.here === COURSES && !s.loading, 12000);
    check('"Try again" asks for it once more', s.here === COURSES && !s.loading && !s.tabBusy && s.tabs.length === 3, s);
    await p.click('#ws-tabs .ws-tab.active .ws-x'); await sleep(400); await tab('Audit'); await sleep(300);

    let asks = 0; hold = 2500;
    await ctx.route(/\/admin\/navigation-test-page/, async r => { asks++; await sleep(hold); r.fulfill({ status: 200, contentType: 'text/html', body: '<title>Next | x</title><body><div class="pcoded-main-container">Next</div></body>' }).catch(() => {}); });
    await fr().locator('.pcoded-content').evaluate(el => el.insertAdjacentHTML('afterbegin', '<a id="nt-link" class="btn btn-info" href="/admin/navigation-test-page">Go</a><a id="nt-new" class="btn btn-info" target="_blank" href="/admin/navigation-test-page?new=1">New</a>'));
    const rings = id => fr().locator('#' + id).evaluate(a => [a.getAttribute('data-going'), a.textContent]);
    let windows = 0; ctx.on('page', n => { windows++; n.close().catch(() => {}); });
    for (let i = 0; i < 3; i++) await fr().locator('#nt-new').evaluate(a => a.click());
    await sleep(700); const ringed = (await rings('nt-new'))[0], covered = (await look()).loading;
    await sleep(4500);          // a window counts once its page has answered
    check('one press opens one window, and what was pressed has a ring', windows === 1 && ringed === 'ring' && !covered, { windows, ringed, covered });
    check('which goes away', (await rings('nt-new'))[0] === null);
    asks = 0;
    for (let i = 0; i < 3; i++) await fr().locator('#nt-link').evaluate(a => a.click());
    await sleep(500); s = await look(); const rung = await rings('nt-link');
    check('a link pressed three times asks once, with a ring beside its words', asks === 1 && s.loading && rung[0] === 'ring' && rung[1] === 'Go', { asks, rung, s });
    if (SHOTS) await p.screenshot({ path: SHOTS + '/moment.png' });
    s = await until(s => /navigation-test-page/.test(s.here) && !s.loading); check('and arrives', /navigation-test-page/.test(s.here), s);
    await back(); s = await until(s => s.here === audit && !s.loading);
    hold = 0;

    console.log('Something sent');
    let sent = 0, answer = 'hold';
    await ctx.route(/\/admin\/navigation-test-post/, async r => {
        sent++;
        if (answer === 'lost') return r.abort();
        if (answer === 'hold') await sleep(20000);
        r.fulfill({ status: 200, contentType: 'text/html', body: '<title>Answered | x</title><body><div class="pcoded-main-container">Answered: ' + r.request().postData() + '</div></body>' }).catch(() => {});
    });
    const putForm = () => fr().locator('.pcoded-content').evaluate(el => {
        const d = el.ownerDocument; const old = d.getElementById('nt-form'); if (old) old.remove();
        const f = d.createElement('form'); f.id = 'nt-form'; f.method = 'post'; f.action = '/admin/navigation-test-post';
        f.innerHTML = '<input id="nt-in" name="typed" value=""><button id="nt-go" type="submit" name="act" value="receive">Received</button>'; el.prepend(f);
    });
    const form = () => fr().locator('body').evaluate(b => { const g = i => b.ownerDocument.getElementById(i); const n = g('app-loading-note'); return { off: (g('nt-go') || {}).disabled, typed: (g('nt-in') || {}).value, note: n && !n.hidden ? n.textContent : '' }; });
    await putForm(); await fr().locator('#nt-in').fill('5000');
    t0 = Date.now(); await fr().locator('#nt-go').dblclick();
    s = await at(3); let f = await form();
    check('the screen is up and the button locked', s.loading && f.off === true, { s, f });
    s = await at(13); check('it says not to send again', /do not send it again/.test(s.slow), s.slow);
    if (SHOTS) await p.screenshot({ path: SHOTS + '/slow-form.png' });
    s = await at(17); f = await form();
    check('the button is still locked after 15 seconds', f.off === true && s.loading, f);
    await back(); await sleep(500); f = await form();
    check('Back does not disturb it', f.typed === '5000' && f.off === true, f);
    s = await until(s => /navigation-test-post/.test(s.here), 15000);
    const body = await fr().locator('body').innerText();
    check('the answer takes the screen\'s place', /typed=5000/.test(body), body);
    check('the pressed button\'s value was sent, and a double-click sent it once', /act=receive/.test(body) && sent === 1, { body, sent });
    await back(); s = await until(s => s.here === audit && !s.loading); check('Back returns to where it was sent from', s.here === audit, s);

    answer = 'lost'; await putForm(); await fr().locator('#nt-in').fill('7500'); await fr().locator('#nt-go').click();
    await sleep(2500); s = await look(); f = await form();
    check('no answer: what was typed is still there, and it says so', f.typed === '7500' && !f.off && !s.loading && /No answer came back/.test(f.note), { s, f });
    if (SHOTS) await p.screenshot({ path: SHOTS + '/lost-form.png' });
    answer = 'hold'; await putForm(); await fr().locator('#nt-in').fill('1'); t0 = Date.now(); await fr().locator('#nt-go').click(); await at(13);
    check('nothing offers to send it again', await fr().locator('.app-loading__again').isHidden());
    await fr().locator('.app-loading__stop').click(); await sleep(400); f = await form(); s = await look();
    check('stopping frees the button and warns', !f.off && !s.loading && /may already have been saved/.test(f.note), f);
    s = await until(s => /navigation-test-post/.test(s.here), 15000);
    check('and the answer is still let in when it comes', /navigation-test-post/.test(s.here), s);
    answer = 'now';

    console.log('Called off, and files');
    await back(); await until(s => s.here === audit && !s.loading);
    await fr().locator('.pcoded-content').evaluate(el => {
        const w = el.ownerDocument.defaultView;
        el.insertAdjacentHTML('afterbegin', '<a id="nt-no" href="/admin/dashboard" >No</a> <form id="nt-ajax" action="/admin/navigation-test-post" method="post"><button id="nt-ajax-go" type="submit">Ajax</button></form><button type="button" id="nt-busy" class="btn btn-primary">Fetch</button>');
        w.$('body').on('click', '#nt-no', e => e.preventDefault()).on('submit', '#nt-ajax', e => e.preventDefault());
        w.__n = 0; w.$('#nt-busy').on('click', () => { w.__n++; w.$.get('/admin/navigation-test-get'); });
    });
    await fr().locator('#nt-no').click(); await sleep(600); s = await look();
    check('a link a page calls off shows nothing', !s.loading && !s.tabBusy && s.here === audit, s);
    await fr().locator('#nt-ajax-go').click(); await sleep(600); s = await look();
    check('nor a form it handles itself', !s.loading && !s.tabBusy && s.here === audit, s);
    check('and that leaves nothing behind', (await p.locator('#ws-frames iframe').evaluateAll(a => a.filter(x => /ws-send/.test(x.name)).length)) === 0);

    console.log('Work done without leaving the page');
    await ctx.route(/navigation-test-get/, async r => { await sleep(3000); r.fulfill({ status: 200, body: '{}' }); });
    await fr().locator('#nt-busy').click(); await fr().locator('#nt-busy').click({ force: true }); await sleep(700);
    const busy = () => fr().locator('body').evaluate(b => { const d = b.ownerDocument; return { bar: !d.querySelector('.app-progress').hidden, held: d.getElementById('nt-busy') && d.getElementById('nt-busy').classList.contains('is-working'), n: d.defaultView.__n }; });
    let w = await busy(); check('a bar runs and the button has a ring, its words still there', w.bar && w.held && (await rings('nt-busy')).join() === 'ring,Fetch', w);
    check('a second press is not taken', w.n === 1, w);
    if (SHOTS) await p.screenshot({ path: SHOTS + '/progress.png' });
    await sleep(3200); w = await busy(); check('until the answer is in', !w.bar && !w.held, w);
    await fr().locator('#nt-busy').click(); await sleep(200); w = await busy(); check('then it can be pressed again', w.n === 2, w);
    await sleep(3200);

    await menu('Students', 'Data migration'); s = await until(s => /data-migration/.test(s.here) && !s.loading);
    const dm = s.here;
    await ctx.route(/data-migration\/template\/students/, async r => { await sleep(3000); r.continue().catch(() => {}); });
    const file = p.waitForEvent('download', { timeout: 30000 }).catch(() => null);
    await fr().locator('a[href*="template/students"]').first().click();
    await sleep(1200); s = await look(); check('a file says that it is being prepared', s.loading && /Preparing your file/.test(s.slow), s);
    const got = await file; await sleep(900); s = await look();
    check('the file arrives', !!got);
    check('and closes it, leaving the page where it was', !s.loading && !s.tabBusy && s.here === dm, s);

    console.log('Unsaved work');
    await fr().locator('body').evaluate(b => { b.ownerDocument.defaultView.addEventListener('beforeunload', e => { e.preventDefault(); e.returnValue = ''; }); });
    p.removeAllListeners('dialog'); let asked = 0; p.on('dialog', d => { asked++; d.dismiss(); });
    await p.keyboard.press('F5'); await sleep(1500); s = await look();
    check('a screen with unsaved work asks before it is left', asked === 1 && !s.loading && s.here === dm, { asked, s });
    p.removeAllListeners('dialog'); p.on('dialog', d => d.accept());

    console.log('Refresh');
    await p.reload(); await sleep(2500); s = await look();
    check('refreshing the window opens the screen that was on it', s.addr === dm && /migration/i.test(s.on), s);
    check('no errors in the pages', errors.length === 0, errors.slice(0, 5));

    console.log(`\n${passed} passed, ${failed} failed`);
    await browser.close();
    process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
