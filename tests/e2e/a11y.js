// Доступность экранов MasterKasa (WordPress Accessibility Coding Standards, стадия 10): на каждой вкладке
// и в заказе — у полей есть подпись, у кнопок и ссылок — имя, у картинок — alt, контраст текста ≥ 4.5:1
// (≥ 3:1 для крупного), фокус с клавиатуры виден. Запуск: node tests/e2e/a11y.js (стенд запущен).
const { chromium } = require('playwright-core');

const SITE = process.env.SITE || 'http://localhost:8888';
const SHELL = process.env.CHROME_HEADLESS_SHELL || undefined;
const TABS = ['overview', 'receipts', 'settings', 'registers', 'keys', 'connection', 'balance', 'help'];

(async () => {
  const browser = await chromium.launch({ executablePath: SHELL, args: ['--no-sandbox'] });
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
  await page.goto(SITE + '/wp-login.php');
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', 'password');
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  const urls = TABS.map((t) => [t, SITE + '/wp-admin/admin.php?page=masterkasa&tab=' + t]);
  const order = process.env.ORDER_ID;
  if (order) urls.push(['order', SITE + '/wp-admin/admin.php?page=wc-orders&action=edit&id=' + order]);
  let problems = 0;
  for (const [name, url] of urls) {
    await page.goto(url, { waitUntil: 'load' });
    const found = await page.evaluate(() => {
      const own = document.querySelectorAll('.wrap.masterkasa, #masterkasa-receipts');
      const scope = own.length ? Array.from(own) : [document.querySelector('#wpbody-content')];
      const inScope = (el) => scope.some((s) => s && s.contains(el));
      const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none'; };
      const text = (el) => (el.getAttribute('aria-label') || el.getAttribute('title') || el.textContent || el.value || '').trim();
      const out = [];
      document.querySelectorAll('input, select, textarea').forEach((el) => {
        if (!inScope(el) || !visible(el) || ['hidden', 'submit', 'button', 'reset'].includes(el.type)) return;
        const named = el.getAttribute('aria-label') || el.getAttribute('aria-labelledby') || el.getAttribute('title') || el.closest('label') || (el.id && document.querySelector('label[for="' + CSS.escape(el.id) + '"]'));
        if (!named) out.push('поле без подписи: ' + el.outerHTML.slice(0, 140));
      });
      document.querySelectorAll('button, a[href], input[type=submit], input[type=button]').forEach((el) => {
        if (inScope(el) && visible(el) && !text(el) && !el.querySelector('img[alt]:not([alt=""])')) out.push('элемент без имени: ' + el.outerHTML.slice(0, 140));
      });
      document.querySelectorAll('img').forEach((el) => { if (inScope(el) && visible(el) && !el.hasAttribute('alt')) out.push('картинка без alt: ' + el.outerHTML.slice(0, 140)); });
      const rgb = (c) => { const m = c.match(/[\d.]+/g); return m ? m.map(Number) : [0, 0, 0, 1]; };
      const lum = ([r, g, b]) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b); };
      const bg = (el) => { for (let e = el; e; e = e.parentElement) { const c = rgb(getComputedStyle(e).backgroundColor); if ((c[3] === undefined ? 1 : c[3]) > 0.5) return c; } return [255, 255, 255]; };
      const seen = new Set();
      document.querySelectorAll('p, span, a, strong, li, td, th, label, h2, h3, button, .button, code, small, em, div').forEach((el) => {
        if (!inScope(el) || !visible(el)) return;
        // Неактивные элементы WCAG 1.4.3 из требований контраста исключает.
        if (el.closest('[disabled], [aria-disabled="true"]')) return;
        if (!Array.from(el.childNodes).some((n) => n.nodeType === 3 && n.textContent.trim())) return;
        const cs = getComputedStyle(el);
        const fg = rgb(cs.color); const b = bg(el);
        const l1 = lum(fg); const l2 = lum(b);
        const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
        const large = parseFloat(cs.fontSize) >= 24 || (parseFloat(cs.fontSize) >= 18.66 && Number(cs.fontWeight) >= 700);
        if (ratio < (large ? 3 : 4.5)) {
          const key = cs.color + '/' + b.join(',') + '/' + el.tagName;
          if (!seen.has(key)) { seen.add(key); out.push('контраст ' + ratio.toFixed(2) + ' (' + cs.color + ' на rgb(' + b.slice(0, 3).join(',') + ')): «' + el.textContent.trim().slice(0, 60) + '»'); }
        }
      });
      return out;
    });
    // Фокус с клавиатуры: первые 25 переходов по Tab внутри содержимого — видимый контур или тень.
    const focus = [];
    await page.focus('body');
    for (let i = 0; i < 25; i += 1) {
      await page.keyboard.press('Tab');
      const f = await page.evaluate(() => {
        const el = document.activeElement;
        if (!el || !el.closest('#wpbody-content')) return null;
        const cs = getComputedStyle(el);
        const shown = (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) || (cs.boxShadow && cs.boxShadow !== 'none');
        return shown ? null : el.outerHTML.slice(0, 140);
      });
      if (f) focus.push('фокус не виден: ' + f);
    }
    const all = found.concat(Array.from(new Set(focus)));
    problems += all.length;
    console.log((all.length ? 'FAIL ' : 'ok   ') + name + (all.length ? '' : ': подписи, имена, alt, контраст, фокус'));
    all.forEach((p) => console.log('     ' + p));
  }
  await browser.close();
  console.log(problems ? 'A11Y: проблем ' + problems : 'A11Y: passed');
  process.exit(problems ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
