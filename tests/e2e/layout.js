// Раскладка экранов MasterKasa по правилам wp-admin (стили ядра: wp-admin/css/forms.css, wp-includes/css/buttons.css):
// 1. Ничего не вылезает вправо: страница не прокручивается по горизонтали, ни один блок плагина не выходит
//    за правый край своей области (.wrap или метабокс) — на ширине 1280, 1024 и 800 px.
// 2. Кнопка и поле в одной строке — одной высоты и с одним верхним краем (ядро: обе 40 px, в .tablenav и
//    .button-compact — 32 px).
// 3. В строке таблицы первая строка каждой ячейки (текст, поле, кнопка, флажок) стоит на одной высоте:
//    центры первых строк (если все ячейки строки vertical-align: middle — центры содержимого) расходятся не больше допуска.
// 4. Кнопки одного ряда не разорваны: форма кнопки не вложена в <p> (браузер выносит её на новую строку).
// Эталон — страницы ядра (node tests/e2e/layout.js --reference): Настройки → Общие, Постоянные ссылки, Написание,
// Пользователи, WooCommerce → Настройки → Основные и Товары, Статус → Инструменты — на них проверка проходит.
// Строже ядра в одном: строки профиля с textarea/аватаром и флажки WooCommerce → Аккаунты/Письма расходятся
// на 24–44 px — у себя такого не допускаем.
// Модуль: audit(page, name) → список нарушений. Отдельный запуск: node tests/e2e/layout.js [--reference].
const WIDTHS = [1280, 1024, 800];
const ROW_TOLERANCE = 12; // px: подпись <th> и поле в .form-table ядра (Settings → General) расходятся на 10 px

function inPage(tolerance) {
  const scopes = Array.from(document.querySelectorAll('.wrap.masterkasa, #masterkasa-receipts, .masterkasa-metabox, #masterkasa_product_data, .masterkasa-product-fields'));
  const fallback = document.querySelector('#wpbody-content .wrap') || document.querySelector('#wpbody-content');
  const roots = scopes.length ? scopes : [fallback];
  const visible = (el) => {
    const r = el.getBoundingClientRect();
    const cs = getComputedStyle(el);
    // Содержимое закрытого <details> (кроме <summary>) Chrome отдаёт с размерами, но не рисует.
    const shut = el.closest('details:not([open])');
    if (shut && !el.closest('summary') && el !== shut) return false;
    return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && !el.closest('[hidden], .hidden, .screen-reader-text');
  };
  const label = (el) => {
    const t = (el.getAttribute('aria-label') || el.value || el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 40);
    const cls = typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
    return el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + cls + (t ? ' «' + t + '»' : '');
  };
  const clipped = (el, root) => {
    for (let p = el.parentElement; p && p !== root; p = p.parentElement) {
      if (getComputedStyle(p).overflowX !== 'visible') return true;
    }
    return false;
  };
  const out = [];
  const de = document.documentElement;
  if (de.scrollWidth > de.clientWidth + 1) out.push('страница прокручивается по горизонтали: ' + de.scrollWidth + ' > ' + de.clientWidth);

  for (const root of roots) {
    if (!root || !visible(root)) continue;
    const limit = Math.min(root.getBoundingClientRect().right, de.clientWidth);
    // 1. Выход за правый край: только внешний нарушитель (его потомки не перечисляются).
    const over = [];
    root.querySelectorAll('*').forEach((el) => {
      if (!visible(el) || clipped(el, root)) return;
      const r = el.getBoundingClientRect();
      if (r.right > limit + 1 && !over.some((o) => o.contains(el))) over.push(el);
    });
    over.slice(0, 5).forEach((el) => out.push('вылезает вправо на ' + Math.round(el.getBoundingClientRect().right - limit) + ' px: ' + label(el)));

    // 2. Поле и кнопка в одной строке.
    const ctl = Array.from(root.querySelectorAll('.button, button, input:not([type=hidden]):not([type=checkbox]):not([type=radio]), select'))
      .filter((el) => visible(el) && !el.closest('.masterkasa-tape, .wp-editor-wrap, .select2-container'));
    for (let i = 0; i < ctl.length; i++) {
      for (let j = 0; j < ctl.length; j++) {
        if (i === j) continue;
        const a = ctl[i].getBoundingClientRect();
        const b = ctl[j].getBoundingClientRect();
        const gap = b.left - a.right;
        const overlapY = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);
        if (gap < -1 || gap > 48 || overlapY <= 0) continue; // b — сосед справа в той же строке
        if (Math.abs(a.top - b.top) > 1 || Math.abs(a.height - b.height) > 1) {
          out.push('в одной строке разная высота или верх: ' + label(ctl[i]) + ' ' + Math.round(a.height) + 'px@' + Math.round(a.top) + ' и ' + label(ctl[j]) + ' ' + Math.round(b.height) + 'px@' + Math.round(b.top));
        }
      }
    }

    // 2а. Ряд кнопок разорван: <form> кнопки внутри <p> браузер выносит из абзаца, и кнопка встаёт на новую строку.
    root.querySelectorAll('form').forEach((f) => {
      const prev = f.previousElementSibling;
      if (!visible(f) || !prev || prev.tagName !== 'P' || !visible(prev)) return;
      const last = prev.lastElementChild;
      if (last && last.matches('.button, button, input[type=submit]') && !prev.textContent.replace(last.textContent, '').trim().length) {
        out.push('кнопки разорваны на строки (форма внутри <p>): ' + label(last) + ' и ' + label(f.querySelector('.button, button, input[type=submit]') || f));
      }
    });

    // 3. Ячейки строки таблицы: центр первой строки каждой ячейки.
    const firstLine = (cell, middle) => {
      const cands = [];
      cell.querySelectorAll('.button, button, input:not([type=hidden]), select, textarea, img, svg, .masterkasa-chip, .masterkasa-badge, mark').forEach((el) => {
        if (visible(el)) cands.push(el.getBoundingClientRect());
      });
      const walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
      for (let n = walker.nextNode(); n; n = walker.nextNode()) {
        if (!n.textContent.trim() || !n.parentElement || !visible(n.parentElement)) continue;
        if (n.parentElement.closest('.button, button, select, .masterkasa-chip, .masterkasa-badge, mark, .row-actions')) continue;
        const range = document.createRange();
        range.selectNodeContents(n);
        // Текст, спрятанный сдвигом за пределы своего элемента (иконка «Preview» WooCommerce), не виден.
        const box = n.parentElement.getBoundingClientRect();
        const rects = Array.from(range.getClientRects()).filter((r) => r.width > 0 && r.top >= box.top - 2 && r.bottom <= box.bottom + 2);
        if (rects.length) { if (middle) { cands.push(...rects); } else { cands.push(rects[0]); break; } }
      }
      if (!cands.length) return null;
      if (middle) {
        // Все ячейки строки по центру (списки WooCommerce): сравнивается центр содержимого.
        return (Math.min(...cands.map((r) => r.top)) + Math.max(...cands.map((r) => r.bottom))) / 2;
      }
      const top = Math.min(...cands.map((r) => r.top));
      // Элементы первой строки — те, что начинаются рядом с самым верхним; центр — по самому высокому из них.
      const line = cands.filter((r) => r.top < top + 8);
      const tallest = line.reduce((m, r) => (r.height > m.height ? r : m));
      return tallest.top + tallest.height / 2;
    };
    root.querySelectorAll('table').forEach((t) => {
      if (!visible(t) || t.closest('.masterkasa-tape')) return;
      t.querySelectorAll(':scope > tbody > tr, :scope > tr').forEach((tr) => {
        if (!visible(tr)) return;
        const cells = Array.from(tr.children).filter((c) => visible(c));
        if (cells.length < 2) return;
        const middle = cells.every((c) => getComputedStyle(c).verticalAlign === 'middle');
        const centers = cells.map((c) => firstLine(c, middle)).filter((c) => c !== null);
        if (centers.length < 2) return;
        const spread = Math.max(...centers) - Math.min(...centers);
        if (spread > tolerance) out.push('строка таблицы не выровнена (' + Math.round(spread) + ' px): ' + label(tr.querySelector('th, td')));
      });
    });
  }
  return [...new Set(out)];
}

async function audit(page, name) {
  const size = page.viewportSize();
  const found = [];
  for (const w of WIDTHS) {
    await page.setViewportSize({ width: w, height: size.height });
    await page.waitForTimeout(50);
    const issues = await page.evaluate(inPage, ROW_TOLERANCE);
    issues.forEach((i) => found.push(name + ' @' + w + ': ' + i));
  }
  await page.setViewportSize(size);
  return found;
}

module.exports = { audit };

if (require.main === module) {
  const { chromium } = require('playwright-core');
  const SITE = process.env.SITE || 'http://localhost:8888';
  const SHELL = process.env.CHROME_HEADLESS_SHELL || undefined;
  const reference = process.argv.includes('--reference');
  const pages = reference
    ? ['options-general.php', 'options-permalink.php', 'options-writing.php', 'users.php', 'admin.php?page=wc-settings', 'admin.php?page=wc-settings&tab=products', 'admin.php?page=wc-status&tab=tools']
    : ['overview', 'receipts', 'settings', 'registers', 'keys', 'connection', 'balance', 'help'].map((t) => 'admin.php?page=masterkasa&tab=' + t);
  (async () => {
    const browser = await chromium.launch({ executablePath: SHELL, args: ['--no-sandbox'] });
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
    await page.goto(SITE + '/wp-login.php');
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', 'password');
    await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
    let all = [];
    for (const p of pages) {
      await page.goto(SITE + '/wp-admin/' + p, { waitUntil: 'load' });
      all = all.concat(await audit(page, p));
    }
    await browser.close();
    all.forEach((l) => console.log('FAIL', l));
    console.log(all.length ? 'LAYOUT: ' + all.length + ' issues' : 'LAYOUT: passed');
    process.exit(all.length ? 1 : 0);
  })().catch((e) => { console.error(e); process.exit(2); });
}
