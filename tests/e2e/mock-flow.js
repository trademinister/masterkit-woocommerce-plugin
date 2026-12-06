// Сквозной сценарий стадии 3 браузером на стенде против мока Kasa (bin/e2e-mock.sh).
// Кнопки ищутся по действию формы, а не по надписи: сценарий одинаков для en и uk.
const { chromium } = require('playwright-core');
const { execSync } = require('child_process');
const { audit } = require('./layout');

const out = process.argv[2] || 'tests/e2e/screens/mock';
const LOCALE = process.env.E2E_LOCALE || 'en';
const SHELL = process.env.CHROME_HEADLESS_SHELL || undefined;
const MOCK_IP = process.env.MOCK_IP || '172.17.0.1';
const MOCK = 'http://' + MOCK_IP + ':' + (process.env.MOCK_PORT || '3990');
const SITE = 'http://localhost:8888';

const wp = (cmd) => execSync('npx wp-env run cli ' + cmd + ' 2>&1', { encoding: 'utf8' }).split('\n').filter((l) => !/^(ℹ|✔) |Container /.test(l)).join('\n').trim();
const queue = () => wp('wp action-scheduler run --group=masterkasa --batch-size=10');
const mock = async (path, body) => {
  const r = await fetch(MOCK + path, body === undefined ? {} : { method: 'POST', body: JSON.stringify(body), headers: { 'content-type': 'application/json' } });
  return path === '/mock/log' ? r.text() : r.json();
};
const state = () => {
  const raw = wp(`wp eval 'global $wpdb; echo wp_json_encode( $wpdb->get_row( "SELECT setup_status, setup_error, site_url, owner_confirmed FROM {$wpdb->prefix}masterkasa_connection WHERE id = 1" ) );'`);
  const m = raw.match(/\{"setup_status".*?\}/);
  return m ? JSON.parse(m[0]) : {};
};

(async () => {
  const browser = await chromium.launch({ executablePath: SHELL, args: ['--no-sandbox', '--host-resolver-rules=MAP host.docker.internal ' + MOCK_IP] });
  const page = await browser.newPage({ viewport: { width: 1280, height: 1100 }, reducedMotion: 'reduce' });
  // Пока WP_HOME подменён (шаг 3), ядро WordPress само ходит в REST по новому адресу без cookie
  // входа (403 /wp/v2/users/me), а проверка возврата на прежний адрес даёт 400 admin-post: это окно
  // считается отдельно, вне него консоль должна быть чистой.
  let homeChanged = false;
  const errs = [];
  const windowErrs = [];
  const push = (t) => (homeChanged ? windowErrs : errs).push(t);
  page.on('console', (m) => { if (m.type() === 'error') push(m.text()); });
  page.on('pageerror', (e) => push(e.message));
  const failed = [];
  page.on('response', (r) => { if (r.status() >= 400 && !homeChanged) failed.push(r.status() + ' ' + r.request().method() + ' ' + r.url().replace(/(nonce|_wpnonce)=[^&]+/, '$1=…').slice(0, 140)); });
  const dialogs = [];
  page.on('dialog', (d) => { dialogs.push(d.message()); d.accept(); });
  let n = 0;
  // Каждый снимок экрана wp-admin — ещё и проверка раскладки (tests/e2e/layout.js): нарушения копятся и валят прогон в конце.
  const layoutIssues = [];
  // E2E_WPORG=1: снимки каталога WordPress.org (docs/wporg-assets) — без панели администратора, меню и подвала.
  const WPORG = { 'overview-billing': 1, journal: 2, 'card-test': 3, 'settings-auto': 4, 'registers-active': 5, 'balance-period': 6 };
  const wporgShot = async (no) => {
    const size = page.viewportSize();
    await page.setViewportSize({ width: 1120, height: 600 });
    const css = await page.addStyleTag({ content: 'html.wp-toolbar{padding-top:0!important}#wpadminbar,#adminmenumain,#adminmenuback,#adminmenuwrap,#wpfooter,#screen-meta-links,.woocommerce-layout__header,.notice:not(.masterkasa-banner){display:none!important}#wpcontent{margin-left:0!important;padding-left:22px!important}#wpbody{margin-top:0!important;padding-top:0!important}#wpbody-content{padding-bottom:20px!important}.wrap{margin-top:10px!important}' });
    await page.waitForTimeout(200);
    const h = await page.evaluate(() => Math.ceil(document.querySelector('.wrap.masterkasa').getBoundingClientRect().bottom + window.scrollY) + 24);
    await page.setViewportSize({ width: 1120, height: h });
    await page.screenshot({ path: `docs/wporg-assets/screenshot-${no}.png` });
    await css.evaluate((el) => el.remove());
    await page.setViewportSize(size);
  };
  const shot = async (name) => {
    n += 1;
    await page.screenshot({ path: `${out}-${LOCALE}-${String(n).padStart(2, '0')}-${name}.png`, fullPage: true });
    if (process.env.E2E_WPORG && LOCALE === 'en' && WPORG[name]) await wporgShot(WPORG[name]);
    if (/\/wp-admin\//.test(page.url())) layoutIssues.push(...(await audit(page, name)));
  };
  const step = async (name, fn) => { await fn(); console.log('ok  ', name); };
  const must = (cond, what) => { if (!cond) throw new Error(what + ' @ ' + page.url()); };
  process.on('unhandledRejection', () => {});
  global.mkFail = () => page.screenshot({ path: `${out}-${LOCALE}-FAIL.png`, fullPage: true }).catch(() => {});
  const notice = async () => (await page.$$eval('.wrap > .notice p', (ps) => ps.map((p) => p.textContent.trim()))).join(' | ');
  const banner = async () => page.$eval('.masterkasa-banner', (b) => b.getAttribute('data-banner')).catch(() => null);
  // «Огляд» с опросом статуса сам перезагружается, когда настройка или очередь меняется в фоне
  // (queue() сценария). Перед переходом теста страница получает pagehide — как при уходе со страницы
  // в браузере: опрос останавливается и не перезагружает её поверх перехода.
  // Незавершённые запросы страницы — в сообщение об ошибке перехода (диагностика зависаний).
  const pending = new Map();
  page.on('request', (r) => pending.set(r, Date.now()));
  page.on('requestfinished', (r) => pending.delete(r));
  page.on('requestfailed', (r) => pending.delete(r));
  const tab = async (t) => {
    await page.evaluate(() => window.dispatchEvent(new Event('pagehide'))).catch(() => {});
    try {
      await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=' + t);
    } catch (e) {
      const open = [...pending.entries()].map(([r, at]) => `${Math.round((Date.now() - at) / 1000)}s ${r.method()} ${r.url().replace(SITE, '')}`);
      const log = (await mock('/mock/log')).trim().split('\n').slice(-8);
      throw new Error(e.message.split('\n')[0] + '\n  открытые запросы: ' + open.join(' | ') + '\n  мок: ' + log.join(' | '));
    }
  };


  const click = async (action) => {
    const sel = `form:has(input[name=action][value="${action}"]) input[type=submit]`;
    await page.waitForSelector(sel);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load', timeout: 90000 }), page.click(sel)]);
  };
  const has = async (action) => (await page.$(`form:has(input[name=action][value="${action}"])`)) !== null;
  const testReceipt = async () => { await tab('overview'); await click('masterkasa_test_receipt'); return notice(); };
  const receiptIssued = async (what) => { const t = await testReceipt(); must(await page.$('.wrap > .notice-success'), what + ': ' + t); };

  await page.goto(SITE + '/wp-login.php');
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', 'password');
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  await page.goto(SITE + '/wp-admin/');
  const href = await page.$eval('#toplevel_page_woocommerce a[href*="page=masterkasa"]', (a) => a.href);
  await page.goto(href);

  // 1. Подключение. Мок требует новую оферту с ограничением: тестовая касса получает 409 OFFER_ACCEPT_REQUIRED.
  await step('не подключено: кнопка подключения, восемь вкладок', async () => {
    must(await has('masterkasa_connect_start'), 'нет кнопки подключения');
    must((await page.$$('.nav-tab')).length === 8, 'вкладок не 8');
  });
  await shot('not-connected');
  // У новой организации Kasa баланс 0 при пороге 50.00 — банер низкого баланса виден сразу. Сценарий стадий 3–7
  // проверяет свои банеры, поэтому порог выключен; стадия 8 включает его сама.
  await mock('/mock/billing', { threshold: '0' });
  await mock('/mock/offer', { required: true, restricted: true });
  await click('masterkasa_connect_start');
  console.log('     сообщение:', await notice());
  await step('после обмена кода — настройка идёт в фоне', async () => { must((await banner()) === 'setup_running', 'банер ' + (await banner())); });
  await shot('setting-up');
  await step('пока касса настраивается — кнопки тестового чека нет, мастер ждёт сам', async () => {
    await tab('overview');
    must(!(await has('masterkasa_test_receipt')), '«Огляд»: кнопка тестового чека до готовности кассы');
    await page.goto(href);
    must(!(await has('masterkasa_test_receipt')), 'мастер: кнопка тестового чека до готовности кассы');
    must(await page.$('.masterkasa-wizard-setup [data-masterkasa-status][data-scope="overview"]'), 'мастер не опрашивает статус настройки');
  });
  queue();
  await tab('overview');
  await step('оферта не принята: ошибка настройки и кнопка оферты', async () => {
    must((await banner()) === 'setup_failed', 'банер ' + (await banner()));
    must(await has('masterkasa_offer_start'), 'нет кнопки оферты');
  });
  await shot('setup-failed');
  await tab('connection');
  await shot('connection-setup-failed');
  await tab('overview');
  await click('masterkasa_offer_start');
  console.log('     сообщение:', await notice());
  queue();
  await tab('overview');
  await step('оферта принята (?offer=accepted без code), настройка завершена; банер — новые способы оплаты', async () => {
    must((await banner()) === 'new_methods', 'банер ' + (await banner()));
    must(await page.$('[data-banner="new_methods"] a[href*="tab=settings"]'), 'нет ссылки на «Налаштування»');
    must(state().setup_status === 'READY', state().setup_status);
  });
  await shot('ready');
  await step('тестовый чек', async () => receiptIssued('чек 1'));
  await shot('receipt');
  // После печати открывается карточка тестового чека (order_id = 0): лента и публичная ссылка (POST public-link
  // без тела — мок, как Kasa, отвечает 415 на тип формы).
  await step('карточка тестового чека: лента и публичная ссылка', async () => {
    must(/[?&]receipt=\d+/.test(page.url()), 'не карточка: ' + page.url());
    must(await page.$('.masterkasa-tape-wrap svg'), 'нет ленты: ' + (await page.textContent('#wpbody-content')).slice(0, 200));
    must(await page.$('.masterkasa-card-tape a.button[target="_blank"]'), 'нет публичной ссылки');
  });
  // Стадия 7: первый запуск без вкладки — мастер; шаги connect и test выполнены.
  await page.goto(href);
  await step('мастер открывается сам: подключено и тестовый чек — выполнены, дальше ключ', async () => {
    must(await page.$('.masterkasa-wizard-setup'), 'мастер не открылся');
    must((await page.getAttribute('.masterkasa-wizard-step', 'data-step')) === 'key', 'шаг ' + (await page.getAttribute('.masterkasa-wizard-step', 'data-step')));
  });
  await shot('wizard-key');
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=overview&wizard=1&step=mode');
  await shot('wizard-mode');
  await Promise.all([page.waitForNavigation(), page.click('form:has(input[name=mode][value=MANUAL]) input[type=submit]')]);
  await step('мастер: режим выбран, переход к следующему невыполненному шагу', async () => {
    must(/step=key/.test(page.url()), page.url());
  });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=overview&wizard=1&step=test');
  await shot('wizard-test');
  await tab('overview');
  await step('«Огляд»: «Швидкий старт» 3 з 5, лента, активная касса', async () => {
    must(/3/.test(await page.textContent('.masterkasa-guide h2')), 'прогресс');
    must(await page.$('.masterkasa-feed'), 'нет ленты');
    must(await page.$('.masterkasa-active-register'), 'нет активной кассы');
  });
  await shot('overview-guide');
  await click('masterkasa_guide');
  await step('«Сховати» прячет «Швидкий старт», есть «Показати»', async () => {
    must(!(await page.$('.masterkasa-guide')), 'не спрятан');
    must(await page.$('form:has(input[name=do][value=show])'), 'нет «Показати»');
  });
  await click('masterkasa_guide');
  await tab('connection');
  await step('«Підключення»: почта владельца, без tenant_id', async () => {
    const t = await page.textContent('.wrap table');
    must(/owner@example\.com/.test(t), 'нет почты владельца');
    must(!/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}/.test(t), 'tenant_id показан мерчанту');
  });
  await shot('connection-ready');
  await tab('help');
  await shot('help');
  await page.goto(SITE + '/wp-admin/site-health.php');
  await step('Site Health: асинхронная проверка связи с Kasa — хорошо', async () => {
    await page.waitForFunction(() => /MasterKasa is connected to Kasa|MasterKasa підключено до Kasa/.test(document.body.textContent), null, { timeout: 60000 });
  });
  await page.goto(SITE + '/wp-admin/site-health.php?tab=debug');
  await step('Site Health → Інформація: раздел MasterKasa без секретов', async () => {
    const t = await page.textContent('body');
    must(/MASTERKASA_KEY/.test(t), 'нет раздела MasterKasa');
    must(!/frp_test_/.test(t), 'ключ в Site Health');
  });

  // Стадия 4. «Налаштування»: способы оплаты, налоговые группы, параметры чека, реквизиты товара, журнал.
  await tab('settings');
  await step('«Налаштування»: тексты разделов отрисованы (§1.4)', async () => {
    const html = await page.content();
    const en = ['Payment methods', 'Create a receipt', 'Payment kind on receipt', 'Money received', 'Tax groups', 'Groups of register', 'One group — every receipt line and shipping use it', 'Receipt options', 'Shipping line name', 'Product details on the receipt', 'SKU', 'Product code (variation ID)', 'Barcode', 'UKTZED code', 'Where the UKTZED code comes from', 'Bulk edit', 'Change log', 'New payment methods'];
    const uk = ['Способи оплати', 'Формувати чек', 'Вид оплати в чеку', 'Гроші отримано', 'Податкові групи', 'Групи каси', 'Одна група — усі рядки чека й доставка йдуть з нею', 'Параметри чека', 'Назва рядка доставки', 'Реквізити товару в чеку', 'Артикул (SKU)', 'Код товару (ID варіації)', 'Штрихкод', 'Код УКТЗЕД', 'Звідки береться код УКТЗЕД', 'Масове редагування', 'Журнал змін', 'Нові способи оплати'];
    const missing = (LOCALE === 'uk' ? uk : en).filter((t) => !html.includes(t.replace(/'/g, '&#039;')) && !html.includes(t));
    must(!missing.length, 'не отрисовано: ' + missing.join(' | '));
    must(!/Shopify/i.test(await page.textContent('.wrap')), 'на вкладке есть «Shopify»');
  });
  await shot('settings');
  await page.check('tr[data-masterkasa-method="cod"] input[type=checkbox]');
  await page.selectOption('tr[data-masterkasa-method="bacs"] select[data-masterkasa-means]', 'other_cashless');
  await step('смена средства показывает поле названия', async () => { must(await page.isVisible('tr[data-masterkasa-method="bacs"] [data-masterkasa-for="other_cashless"] input'), 'поле названия скрыто'); });
  await page.fill('tr[data-masterkasa-method="bacs"] [data-masterkasa-for="other_cashless"] input', 'переказ на рахунок');
  await click('masterkasa_settings_save');
  await step('сохранено: журнал показал изменения, банер новых способов ушёл', async () => {
    const t = await page.textContent('.masterkasa-journal');
    must(/cod:/.test(t) && /bacs:/.test(t) && /ПЕРЕКАЗ НА РАХУНОК/.test(t), 'журнал: ' + t);
    must((await page.$('[data-banner="new_methods"]')) === null, 'банер новых способов остался');
    must(await page.isChecked('tr[data-masterkasa-method="cod"] input[type=checkbox]'), 'cod не включён');
  });
  await shot('settings-saved');
  await step('коды УКТЗЕД: CSV скачивается кнопкой из «Налаштувань» и есть в списке товаров', async () => {
    const link = await page.$eval('a[href*="action=masterkasa_uktzed_export"]', (a) => a.href);
    const res = await page.request.get(link);
    const body = await res.text();
    must(res.status() === 200 && /text\/csv/.test(res.headers()['content-type'] || ''), 'не CSV: ' + res.status());
    must(/attachment; filename=masterkasa-uktzed-/.test(res.headers()['content-disposition'] || ''), 'не файл');
    const lines = body.replace(/^\uFEFF/, '').trim().split(/\r?\n/);
    must(lines[0].split(',').length === 6 && /UKTZED|УКТЗЕД/.test(lines[0]), 'заголовок: ' + lines[0]);
    must(lines.length >= 2 && /^\d+,/.test(lines[1]), 'нет строк товаров: ' + body.slice(0, 200));
    await page.goto(SITE + '/wp-admin/edit.php?post_type=product');
    must(await page.$('.tablenav.top a[href*="action=masterkasa_uktzed_export"]'), 'нет кнопки в списке товаров');
  });
  await tab('settings');

  // Реквизиты товара: вкладка «Чек (MasterKasa)», вариация наследует, быстрое редактирование.
  const ids = wp(`wp eval '$p = new WC_Product_Variable(); $p->set_name( "Пиво світле" ); $a = new WC_Product_Attribute(); $a->set_name( "volume" ); $a->set_options( array( "0.5" ) ); $a->set_visible( true ); $a->set_variation( true ); $p->set_attributes( array( $a ) ); $p->save(); $v = new WC_Product_Variation(); $v->set_parent_id( $p->get_id() ); $v->set_attributes( array( "volume" => "0.5" ) ); $v->set_regular_price( "10" ); $v->save(); $s = new WC_Product_Simple(); $s->set_name( "E2E Молоко" ); $s->set_regular_price( "5" ); $s->save(); echo "IDS:", $p->get_id(), ",", $v->get_id(), ",", $s->get_id(), "\n";'`).match(/IDS:(\d+),(\d+),(\d+)/);
  const [, pid, vid, sid] = ids;
  await page.goto(SITE + '/wp-admin/post.php?post=' + pid + '&action=edit');
  await page.click('.masterkasa_options a, li.masterkasa_tab a, a[href="#masterkasa_product_data"]');
  await page.fill('#_masterkasa_uktzed', '2203 00 01 00');
  await page.selectOption('#_masterkasa_excise_kind', 'alcohol');
  await shot('product-tab');
  await Promise.all([page.waitForNavigation(), page.click('#publish')]);
  await step('товар: код сохранён без пробелов, вариация наследует', async () => {
    must((await page.inputValue('#_masterkasa_uktzed')) === '2203000100', 'код: ' + (await page.inputValue('#_masterkasa_uktzed')));
    const item = wp(`wp eval 'echo wp_json_encode( MasterKasa\\Product\\Fields::for_item( wc_get_product( ${vid} ) ) ), "\n";'`);
    must(/"uktzed":"2203000100"/.test(item) && /"goods_type":"alcohol"/.test(item), 'вариация: ' + item);
  });
  await page.click('a[href="#variable_product_options"]');
  await page.waitForSelector('.woocommerce_variation h3');
  await page.click('.woocommerce_variation h3');
  await page.waitForSelector('.masterkasa-variation input', { state: 'visible' });
  await page.waitForTimeout(800); // Вариация раскрывается анимацией jQuery.
  await page.$eval('.masterkasa-variation', (el) => el.scrollIntoView());
  await shot('variation');
  await step('вариация: подсказка показывает значение товара', async () => {
    const ph = await page.getAttribute('.masterkasa-variation input[name^="_masterkasa_uktzed"]', 'placeholder');
    must(/2203000100/.test(ph || ''), 'placeholder: ' + ph);
  });
  await page.goto(SITE + '/wp-admin/edit.php?post_type=product');
  await page.hover('#post-' + sid);
  await page.click('#post-' + sid + ' .editinline');
  await page.fill('#edit-' + sid + ' input[name="_masterkasa_uktzed"]', '0401.10');
  await page.click('#edit-' + sid + ' .save');
  await page.waitForSelector('#edit-' + sid, { state: 'detached' });
  await step('быстрое редактирование сохранило код', async () => {
    const m = wp(`wp eval 'echo "M:", get_post_meta( ${sid}, "_masterkasa_uktzed", true ), "\n";'`);
    must(/M:040110/.test(m), m);
  });
  wp(`wp eval 'foreach ( array( ${vid}, ${pid}, ${sid} ) as $i ) { $x = wc_get_product( $i ); if ( $x ) { $x->delete( true ); } }'`);

  // 2. Переподключение: ключи касс перевыпущены, чек проходит.
  await tab('connection');
  await click('masterkasa_connect_start');
  queue();
  await step('переподключение: ключ кассы перевыпущен, чек выдан', async () => {
    const s = await mock('/mock/state');
    must(s.operatorKeys === 1 && s.adminKeys === 1, JSON.stringify(s));
    await receiptIssued('чек после переподключения');
  });

  // 3. Смена адреса: банер, чек не печатается; «Це той самий сайт» через /connect/confirm.
  wp('wp config set WP_HOME http://127.0.0.1:8888');
  homeChanged = true;
  await page.waitForTimeout(3000); // OPcache веб-контейнера перечитывает wp-config.php не сразу.
  await tab('overview');
  await step('адрес изменён: банер на «Огляді»', async () => { must((await banner()) === 'site_url_changed', String(await banner())); });
  await shot('site-url-changed');
  await step('чек не печатается, банер с кнопками остаётся', async () => {
    await testReceipt();
    must(await page.$('.wrap > .notice-error'), await notice());
    must((await banner()) === 'site_url_changed', 'банер скрыт ошибкой действия');
    console.log('     сообщение:', await notice());
  });
  await page.goto(SITE + '/wp-admin/edit.php');
  await step('банер на других страницах wp-admin', async () => { must((await banner()) === 'site_url_changed', 'нет глобального банера'); });
  await tab('overview');
  await click('masterkasa_change_site_start');
  console.log('     сообщение:', await notice());
  queue();
  await step('«Це той самий сайт»: новый адрес в Kasa и на сайте, чек выдан', async () => {
    must((await mock('/mock/state')).site === 'http://127.0.0.1:8888', 'адрес в моке');
    must(state().site_url === 'http://127.0.0.1:8888', 'site_url ' + state().site_url);
    await receiptIssued('чек после смены адреса');
  });
  // Обратный переезд: Kasa вернёт браузер на прежний адрес организации (127.0.0.1), где админ не вошёл.
  wp('wp config set WP_HOME ' + SITE);
  await page.waitForTimeout(3000);
  await tab('overview');
  await page.click('form:has(input[name=action][value="masterkasa_change_site_start"]) input[type=submit]');
  await page.waitForLoadState('load');
  const landed = page.url();
  console.log('     возврат после подтверждения при сменённом адресе:', landed.replace(/state=[^&]+/, 'state=…').slice(0, 160));
  must(landed.startsWith('http://127.0.0.1:8888/'), 'возврат не на прежний адрес: ' + landed);
  // Вернуть состояние для следующих шагов: адрес сайта и мока — localhost.
  wp(`wp eval 'global $wpdb; $wpdb->update( $wpdb->prefix . "masterkasa_connection", array( "site_url" => "${SITE}" ), array( "id" => 1 ) ); delete_transient( "masterkasa_connect_1" );'`);
  await mock('/mock/site', { site: SITE });
  homeChanged = false;
  await tab('overview');
  queue();

  // 4. Ротация ключа доступа: без закрепления — без подтверждения; с закреплением — два подтверждения КЕП.
  await tab('connection');
  await click('masterkasa_rotate_start');
  await step('ротация без закрепления: новый ключ, старый отозван (тело DELETE дошло)', async () => {
    must(await page.$('.wrap > .notice-success'), await notice());
    must((await mock('/mock/state')).adminKeys === 1, 'ключей администратора не 1');
    await receiptIssued('чек после ротации');
  });
  await mock('/mock/pin', { pinned: true });
  await tab('connection');
  await click('masterkasa_rotate_start');
  await step('ротация с закреплением: issue_api_key и revoke_api_key подписаны на странице Kasa', async () => {
    must(await page.$('.wrap > .notice-success'), await notice());
    const log = await mock('/mock/log');
    must((log.match(/GET \/connect\/confirm 302 signed/g) || []).length >= 2, 'нет двух подписей');
    must((await mock('/mock/state')).adminKeys === 1, 'ключей администратора не 1');
  });

  // Переподключение при закреплённом владельце: ключ кассы ждёт подтверждения.
  await click('masterkasa_connect_start');
  queue();
  await tab('overview');
  await step('закреплённый владелец: ключ кассы ждёт подтверждения', async () => { must((await banner()) === 'key_confirm', String(await banner())); });
  await shot('key-confirm');
  await tab('connection');
  await shot('connection-key-confirm');
  await click('masterkasa_register_key_start');
  await step('ключ кассы подписан на странице Kasa, чек выдан', async () => {
    must(await page.$('.wrap > .notice-success'), await notice());
    await receiptIssued('чек с подтверждённым ключом');
  });
  await mock('/mock/pin', { pinned: false });

  // 5. Оферта: новая версия → банер → принятие → банер ушёл.
  await mock('/mock/offer', { required: true, restricted: false });
  await tab('connection');
  await click('masterkasa_refresh');
  await tab('overview');
  await step('новая версия оферты: банер', async () => { must((await banner()) === 'offer_required', String(await banner())); });
  await shot('offer-required');
  await click('masterkasa_offer_start');
  await step('оферта принята: банер ушёл', async () => { must((await banner()) === null, String(await banner())); });

  // 6. Отзыв ключа в Kasa: «Доступ втрачено», задачи в мок не ходят.
  await mock('/mock/revoke-admin', {});
  await tab('connection');
  await click('masterkasa_refresh');
  await tab('overview');
  await step('доступ потерян: банер', async () => { must((await banner()) === 'access_lost', String(await banner())); });
  await shot('access-lost');
  const calls = (await mock('/mock/log')).trim().split('\n').length;
  wp("wp eval 'MasterKasa\\Jobs::schedule_setup( 0 ); MasterKasa\\Jobs::daily();'");
  queue();
  await step('после потери доступа задачи не ходят в Kasa', async () => {
    const after = (await mock('/mock/log')).trim().split('\n').length;
    must(after === calls, 'новых запросов: ' + (after - calls));
    must((await mock('/mock/state')).blocked === 0, 'адрес заблокирован');
  });
  await click('masterkasa_connect_start');
  queue();
  await step('подключено заново после потери доступа', async () => { must(state().setup_status === 'READY', state().setup_status); await receiptIssued('чек после переподключения'); });

  // Стадия 5. Чеки заказов: витрина, статусы, возвраты, ответы Kasa, марки, массовое действие.
  const php = (code) => wp(`wp eval '${code}'`);
  const orderUrl = (id) => SITE + '/wp-admin/admin.php?page=wc-orders&action=edit&id=' + id;
  const rows = (id) => JSON.parse(php(`global $wpdb; echo "ROWS:", wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT id, type, refund_id, status, skip_reason, last_error_code, fiscal_number FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = %d ORDER BY id", ${id} ) ) ), "\\n";`).match(/ROWS:(.*)/)[1]);
  const sale = (id) => rows(id).find((r) => r.type === 'SALE') || {};
  const drain = async (times = 3) => { for (let i = 0; i < times; i += 1) { queue(); await page.waitForTimeout(2500); } };
  const boxStatuses = async () => page.$$eval('#masterkasa-receipts .masterkasa-receipt', (els) => els.map((e) => e.getAttribute('data-status')));
  const shotBox = async (name) => { must(await page.$('#masterkasa-receipts'), 'нет метабокса'); await page.evaluate(() => window.scrollTo(0, 0)); await shot(name); };
  const newOrder = (gateway, status, productId, qty = 1) => php(`$o = wc_create_order(); $o->add_product( wc_get_product( ${productId} ), ${qty} ); $o->set_payment_method( "${gateway}" ); $o->set_payment_method_title( "${gateway}" ); $o->set_currency( "UAH" ); $o->set_billing_email( "buyer@example.com" ); $o->set_billing_first_name( "Олена" ); $o->calculate_totals(); $o->save(); $o->update_status( "${status}" ); echo "ORDER:", $o->get_id(), "\\n";`).match(/ORDER:(\d+)/)[1];
  const setStatus = async (status) => {
    await page.$eval('#order_status', (el, v) => { el.value = v; el.dispatchEvent(new Event('change', { bubbles: true })); }, 'wc-' + status);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('button.save_order')]);
  };
  const checkoutId = wp('wp option get woocommerce_checkout_page_id').split('\n').pop().trim();
  const checkout = async (productId, gateway) => {
    await page.goto(SITE + '/?add-to-cart=' + productId);
    await page.goto(SITE + '/?page_id=' + checkoutId);
    await page.waitForSelector('#radio-control-wc-payment-method-options-' + gateway, { timeout: 60000 });
    await page.check('#radio-control-wc-payment-method-options-' + gateway);
    await Promise.all([page.waitForURL(/order-received/, { timeout: 60000 }), page.click('.wc-block-components-checkout-place-order-button')]);
    return page.url().match(/order-received[=/](\d+)/)[1];
  };
  const product = (name, price, uktzed, kind) => php(`$p = new WC_Product_Simple(); $p->set_name( "${name}" ); $p->set_regular_price( "${price}" ); $p->update_meta_data( "_masterkasa_uktzed", "${uktzed}" ); ${kind ? `$p->update_meta_data( "_masterkasa_excise_kind", "${kind}" );` : ''} $p->save(); echo "P:", $p->get_id(), "\\n";`).match(/P:(\d+)/)[1];
  const tea = product('Чай зелений', '120', '0902300000');
  const beer = product('Пиво світле', '45', '2203000100', 'alcohol');

  await tab('settings');
  await page.check('input[name=mode][value=AUTO]');
  await page.check('input[name=auto_trigger][value=PAID]');
  await page.check('input[type=checkbox][name=send_receipt_email]');
  await page.check('tr[data-masterkasa-method="bacs"] input[type=checkbox]');
  await shot('settings-auto');
  await click('masterkasa_settings_save');
  await step('«Налаштування»: автоматический режим, тригер «оплачено», письмо покупателю', async () => {
    must(await page.isChecked('input[name=mode][value=AUTO]'), 'режим не AUTO');
    must(await page.isChecked('input[type=checkbox][name=send_receipt_email]'), 'письмо не включено');
  });

  // COD: «Обробляється» — деньги ещё у перевозчика, чек не создаётся; «Виконано» — чек.
  const cod = await checkout(tea, 'cod');
  await shot('storefront-order-received');
  await drain(1);
  await page.goto(orderUrl(cod));
  await step('COD с витрины, «Обробляється»: чек пропущен — не оплачено', async () => {
    must(sale(cod).skip_reason === 'NOT_PAID', JSON.stringify(rows(cod)));
    must((await boxStatuses()).join() === 'SKIPPED', 'метабокс: ' + (await boxStatuses()));
  });
  await shotBox('order-cod-not-paid');
  await setStatus('completed');
  await drain();
  await page.goto(orderUrl(cod));
  await step('COD «Виконано»: чек выдан, номер, ссылки, лента, заметка, письмо покупателю в теле', async () => {
    must(sale(cod).status === 'ISSUED', JSON.stringify(rows(cod)));
    must(await page.$('#masterkasa-receipts a[href*="cabinet.tax.gov.ua"]'), 'нет ссылки ДПС');
    must(await page.$('#masterkasa-receipts a[href*="/public/receipts/"]'), 'нет публичной ссылки');
    must(await page.$('#masterkasa-receipts details pre'), 'нет ленты');
    must(/TEST-\d+/.test(await page.textContent('ul.order_notes')), 'нет заметки с номером');
    must(/POST \/v1\/receipts \[operator\] 200/.test(await mock('/mock/log')), 'нет POST /v1/receipts');
    must(/"delivery":\{"email":"buyer@example.com","name":"Олена"\}/.test(php(`global $wpdb; echo $wpdb->get_var( "SELECT payload FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = ${cod} AND type = \\"SALE\\"" ), "\\n";`).replace(/\\u([0-9a-f]{4})/g, (m, h) => String.fromCharCode(parseInt(h, 16)))), 'нет delivery в теле');
  });
  await shotBox('order-cod-issued');
  const links = (await mock('/mock/state')).public_links;
  await drain(1);
  await step('публичная ссылка запрошена один раз', async () => { must(links >= 1 && (await mock('/mock/state')).public_links === links, 'public-link: ' + links); });

  // Возврат одной позиции — чек возврата.
  await page.click('button.refund-items');
  await page.fill('.refund_order_item_qty', '1');
  await page.$eval('.refund_order_item_qty', (el) => el.dispatchEvent(new Event('change', { bubbles: true })));
  await Promise.all([page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }), page.click('button.do-manual-refund')]);
  await drain();
  await page.goto(orderUrl(cod));
  await step('возврат по позиции: чек возврата выдан', async () => {
    const r = rows(cod).filter((x) => x.type === 'RETURN');
    must(r.length === 1 && r[0].status === 'ISSUED', JSON.stringify(r));
    must(/\/return \[operator\] 200/.test(await mock('/mock/log')), 'нет POST …/return');
  });
  await shotBox('order-return-issued');
  // Возврат суммой без позиций — на разбор; удаление возврата — пропуск.
  const cod2 = newOrder('cod', 'completed', tea, 2);
  await drain();
  must(sale(cod2).status === 'ISSUED', 'второй заказ: ' + JSON.stringify(rows(cod2)));
  await page.goto(orderUrl(cod2));
  await page.click('button.refund-items');
  await page.fill('#refund_amount', '30');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }), page.click('button.do-manual-refund')]);
  await drain(1);
  await page.goto(orderUrl(cod2));
  await step('возврат только суммой части: «Потребує перевірки» с объяснением', async () => {
    const r = rows(cod2).filter((x) => x.type === 'RETURN');
    must(r.length === 1 && r[0].status === 'NEEDS_REVIEW' && r[0].skip_reason === 'RETURN_UNMATCHED', JSON.stringify(r));
    must((await boxStatuses()).includes('NEEDS_REVIEW'), 'метабокс');
  });
  await shotBox('order-return-needs-review');
  await page.hover('tr.refund');
  await page.click('tr.refund a.delete_refund'); // AJAX и перерисовка позиций без перезагрузки страницы.
  await page.waitForSelector('tr.refund', { state: 'detached', timeout: 60000 });
  await step('возврат удалён: строка пропущена (CANCELLED)', async () => {
    const r = rows(cod2).filter((x) => x.type === 'RETURN');
    must(r.length === 1 && r[0].status === 'SKIPPED' && r[0].skip_reason === 'CANCELLED', JSON.stringify(r));
  });

  // Стадия 10. Классический checkout (шорткод) — тот же конвейер, что и блочный.
  const classicPage = php(`echo "PAGE:", wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_title" => "E2E classic checkout", "post_content" => "[woocommerce_checkout]" ) ), "\\n";`).match(/PAGE:(\d+)/)[1];
  wp(`wp option update woocommerce_checkout_page_id ${classicPage}`);
  let classic = null;
  try {
    await page.goto(SITE + '/?add-to-cart=' + tea);
    await page.goto(SITE + '/?page_id=' + classicPage);
    await page.waitForSelector('form.woocommerce-checkout', { timeout: 60000 });
    for (const [f, v] of [['billing_first_name', 'Олена'], ['billing_last_name', 'Коваль'], ['billing_address_1', 'вул. Хрещатик, 1'], ['billing_city', 'Київ'], ['billing_postcode', '01001'], ['billing_phone', '+380501234567'], ['billing_email', 'buyer@example.com']]) {
      if (await page.$('#' + f) && !(await page.inputValue('#' + f))) await page.fill('#' + f, v);
    }
    await page.waitForSelector('#payment_method_cod', { timeout: 60000 });
    await page.check('#payment_method_cod');
    // Баннер WooCommerce «coming soon» для администратора перекрывает кнопку внизу формы.
    await page.evaluate(() => { const b = document.getElementById('coming-soon-footer-banner'); if (b) b.remove(); });
    await Promise.all([page.waitForURL(/order-received/, { timeout: 60000 }), page.click('#place_order')]);
    classic = page.url().match(/order-received[=/](\d+)/)[1];
  } finally {
    wp(`wp option update woocommerce_checkout_page_id ${checkoutId}`);
    php(`wp_delete_post( ${classicPage}, true );`);
  }
  await drain(1);
  await step('классический checkout (шорткод), COD «Обробляється»: строка чека, пропуск «не оплачено»', async () => {
    must(classic && sale(classic).skip_reason === 'NOT_PAID', JSON.stringify(classic && rows(classic)));
  });
  php(`wc_get_order( ${classic} )->update_status( "completed" );`);
  await drain();
  await step('классический checkout, «Виконано»: чек выдан', async () => { must(sale(classic).status === 'ISSUED', JSON.stringify(rows(classic))); });

  // bacs с витрины, асинхронный ответ Kasa (202 → опрос операции).
  await mock('/mock/flags', { async: true });
  const bacs = await checkout(tea, 'bacs');
  await drain(1);
  await step('bacs «На утриманні»: чек не создан', async () => { must(sale(bacs).status !== 'ISSUED' && sale(bacs).status !== 'PENDING', JSON.stringify(rows(bacs))); });
  await page.goto(orderUrl(bacs));
  await setStatus('processing');
  await drain();
  // Шаг 202 → опрос проходит внутри одного запуска очереди: состояние «Підписується» видно по журналу мока.
  await step('bacs «Обробляється»: Kasa ответила 202, опрос операции, чек выдан', async () => {
    const log = await mock('/mock/log');
    must(/POST \/v1\/receipts \[operator\] 202/.test(log), 'нет 202');
    must(/GET \/v1\/operations\/op-[0-9a-f]+ \[operator\] 200/.test(log), 'нет опроса операции');
    must(sale(bacs).status === 'ISSUED', JSON.stringify(rows(bacs)));
  });
  await page.goto(orderUrl(bacs));
  await shotBox('order-bacs-issued');

  // Реквизиты: 422 RECEIPT_REQUISITES_MISSING — «Помилка» со списком, «Спробувати ще раз».
  await mock('/mock/flags', { requisites: true });
  const req = newOrder('bacs', 'processing', tea);
  await drain(1);
  await page.goto(orderUrl(req));
  await step('422 реквизиты: «Помилка» и что исправить', async () => {
    must(sale(req).status === 'FAILED' && sale(req).last_error_code === 'RECEIPT_REQUISITES_MISSING', JSON.stringify(rows(req)));
    must(/УКТЗЕД/.test(await page.textContent('#masterkasa-receipts')), 'нет текста issues');
  });
  await shotBox('order-failed-requisites');
  await mock('/mock/flags', {});
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#masterkasa-receipts a[href*="masterkasa_order_retry"]')]);
  await drain();
  await step('«Спробувати ще раз» после исправления: чек выдан', async () => { must(sale(req).status === 'ISSUED', JSON.stringify(rows(req))); });

  // 402: чек ждёт пополнения, банер на всех страницах wp-admin.
  await mock('/mock/flags', { funds: true });
  const funds = newOrder('bacs', 'processing', tea);
  await drain(1);
  await page.goto(SITE + '/wp-admin/admin.php?page=wc-orders');
  await step('402: «Очікує поповнення», банер с суммами', async () => {
    must(sale(funds).status === 'WAITING_FUNDS', JSON.stringify(rows(funds)));
    must((await banner()) === 'waiting_funds', String(await banner()));
    const t = await page.textContent('.masterkasa-banner');
    must(/0\.50/.test(t) && /1\.20/.test(t), 'нет сумм: ' + t);
  });
  await shot('orders-waiting-funds');
  await page.goto(orderUrl(funds));
  await shotBox('order-waiting-funds');
  await mock('/mock/flags', {});
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#masterkasa-receipts a[href*="masterkasa_order_retry"]')]);
  await drain();
  await tab('overview');
  await step('после пополнения: чек выдан, банер ушёл', async () => {
    must(sale(funds).status === 'ISSUED', JSON.stringify(rows(funds)));
    must((await banner()) !== 'waiting_funds', 'банер остался');
  });

  // Смена закрывалась: Kasa сохранила отказ под ключом — без автоповтора, текст о поддержке.
  await mock('/mock/flags', { shift: true });
  const shift = newOrder('bacs', 'processing', tea);
  await drain(1);
  await page.goto(orderUrl(shift));
  await step('409 SHIFT_CLOSING: «Помилка» без автоповтора', async () => {
    must(sale(shift).status === 'FAILED' && sale(shift).last_error_code === 'SHIFT_CLOSING', JSON.stringify(rows(shift)));
  });
  await shotBox('order-shift-failed');
  await mock('/mock/flags', {});

  // Марки акциза: алкоголь без марок — форма в метабоксе, сохранение — чек.
  const excise = newOrder('bacs', 'processing', beer, 2);
  await drain(1);
  await page.goto(orderUrl(excise));
  await step('алкоголь без марок: форма марок', async () => {
    must(sale(excise).skip_reason === 'EXCISE_LABELS_REQUIRED', JSON.stringify(rows(excise)));
    must(await page.$('.masterkasa-excise textarea[data-line]'), 'нет формы');
  });
  await shotBox('order-excise');
  await page.fill('.masterkasa-excise textarea[data-line]', 'AAAA000001\nAAAA000002');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('.masterkasa-excise [data-masterkasa-submit]')]);
  await drain();
  await step('марки сохранены: чек выдан с марками', async () => {
    must(sale(excise).status === 'ISSUED', JSON.stringify(rows(excise)));
    must(/AAAA000002/.test(php(`global $wpdb; echo $wpdb->get_var( "SELECT payload FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = ${excise} AND type = \\"SALE\\"" ), "\\n";`)), 'марок нет в теле');
  });

  // Ручной режим: заказы без чека, фильтр и массовое действие на три заказа.
  await tab('settings');
  await page.check('input[name=mode][value=MANUAL]');
  await click('masterkasa_settings_save');
  const bulk = [newOrder('bacs', 'processing', tea), newOrder('bacs', 'processing', tea), newOrder('bacs', 'processing', tea)];
  await drain(1);
  await step('ручной режим: строк нет (молчаливый пропуск)', async () => { must(bulk.every((id) => !rows(id).length), bulk.map((id) => JSON.stringify(rows(id))).join(' ')); });
  await page.goto(orderUrl(bulk[0]));
  await step('метабокс без чека: «Фіскалізувати»', async () => {
    must((await boxStatuses()).length === 0, 'строки: ' + (await boxStatuses()));
    must(await page.$('#masterkasa-receipts a[href*="masterkasa_order_fiscalize"]'), 'нет кнопки');
  });
  await shotBox('order-no-receipt');
  await mock('/mock/flags', { unavailable: true });
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#masterkasa-receipts a[href*="masterkasa_order_fiscalize"]')]);
  await mock('/mock/flags', {});
  await step('«Фіскалізувати» в заказе при 503 Kasa: «У черзі» с повтором', async () => {
    must(sale(bulk[0]).status === 'PENDING', JSON.stringify(rows(bulk[0])));
    must((await boxStatuses()).join() === 'PENDING', 'метабокс: ' + (await boxStatuses()));
    must(await page.$('.wrap .notice-warning'), 'уведомление не о повторе: ' + (await page.$$eval('.wrap .notice p', (ps) => ps.map((p) => p.textContent).join(' | '))));
  });
  await shotBox('order-pending');
  // Повтор по backoff — через минуту; не ждать: срок «сейчас», как у страховки masterkasa_receipt_queue.
  php(`$r = MasterKasa\\Receipts\\Repo::find( ${bulk[0]}, "SALE" ); MasterKasa\\Receipts\\Repo::update( (int) $r->id, array( "next_attempt_at" => gmdate( "Y-m-d H:i:s" ) ) ); MasterKasa\\Receipts\\Queue::schedule( MasterKasa\\Receipts\\Repo::get( (int) $r->id ) );`);
  await page.goto(SITE + '/wp-admin/admin.php?page=wc-orders&masterkasa_no_receipt=1');
  await step('фильтр «Без чека»: три новых заказа и заказ с отказом смены, без выданных', async () => {
    const ids = await page.$$eval('#the-list tr', (trs) => trs.map((tr) => (tr.id.match(/order-(\d+)/) || [])[1]).filter(Boolean));
    must(ids.sort().join() === [...bulk, shift].sort().join(), 'в фильтре: ' + ids.join());
  });
  await shot('orders-no-receipt');
  for (const id of bulk) { await page.check(`#the-list tr#order-${id} input[type=checkbox]`); }
  await page.selectOption('#bulk-action-selector-top', 'masterkasa_fiscalize');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#doaction')]);
  await step('массовое действие: три заказа в очереди', async () => { must(await page.$('.notice-success'), 'нет уведомления'); });
  await shot('orders-bulk-notice');
  await drain();
  await page.goto(SITE + '/wp-admin/admin.php?page=wc-orders');
  await step('массовое действие: три чека выданы, колонка в списке', async () => {
    must(bulk.every((id) => sale(id).status === 'ISSUED'), bulk.map((id) => JSON.stringify(rows(id))).join(' '));
    must((await page.$$('#the-list mark.masterkasa-status-issued')).length >= 3, 'колонка');
  });
  await shot('orders-list');
  php(`foreach ( array( ${tea}, ${beer} ) as $i ) { $x = wc_get_product( $i ); if ( $x ) { $x->delete( true ); } }`);

  // Стадия 6. Ключ DepositSign, кабинет ДПС, заявления, фискальная касса, смены, группы, доступ бухгалтера.
  const clickIn = async (scope, action) => {
    const sel = `${scope} form:has(input[name=action][value="${action}"]) input[type=submit]`;
    await page.waitForSelector(sel);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load', timeout: 90000 }), page.click(sel)]);
  };
  const pollForms = (times = 3) => {
    for (let i = 0; i < times; i += 1) {
      php('global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}masterkasa_dps_forms SET poll_after = UTC_TIMESTAMP() WHERE poll_after IS NOT NULL" ); MasterKasa\\Registers\\Wizard::poll();');
    }
  };
  const forms = async () => (await mock('/mock/state')).forms.join(' ');
  const noSecretFields = async (where) => {
    const n = await page.$$eval('input[type=password], input[name*="token" i], input[name*="password" i], input[name*="secret" i]', (els) => els.length);
    must(n === 0, 'поле токена или пароля на ' + where + ': ' + n);
  };

  await tab('keys');
  await step('«Ключі КЕП»: ключей нет, предупреждение о закреплении владельца, без полей токена', async () => {
    must(await page.$('.masterkasa-pin-warning'), 'нет предупреждения о закреплении');
    await noSecretFields('keys');
  });
  await shot('keys-empty');
  await mock('/mock/pin', { pinned: false });
  await mock('/mock/flags', { not_registered: true });
  await click('masterkasa_key_connect');
  await step('ключ подключён на странице Kasa: владелец закреплён, компания из кабинета, ключ не в реестре ДПС', async () => {
    const s = await mock('/mock/state');
    must(s.creds.length === 1 && s.creds[0].ref === 'main', 'имя ключа: ' + JSON.stringify(s.creds));
    must(s.pinned === true, 'владелец не закреплён');
    must(/ТРЕЙДМІНІСТР/.test(await page.textContent('.masterkasa-company')), 'нет компании');
    must((await page.getAttribute('.masterkasa-key-problem', 'data-problem')) === 'NOT_IN_REGISTRY', 'нет проблемы NOT_IN_REGISTRY');
    must(await page.$('.masterkasa-notice-form'), 'нет формы повідомлення');
  });
  await shot('keys-not-in-registry');
  await page.click('[data-masterkasa-open-help]');
  await step('справка КЕП открыта на разделе проблемы', async () => {
    must(await page.$eval('#masterkasa-kep-help', (d) => d.open), 'справка закрыта');
    must((await page.$eval('#masterkasa-kep-help [data-kep-help]', (d) => d.getAttribute('data-kep-help'))) === 'NOT_IN_REGISTRY', 'не первым');
  });
  await shot('keys-help');
  await page.fill('.masterkasa-notice-form input[name=phone]', '+380671234567');
  await page.fill('.masterkasa-notice-form input[name=taxId]', '1234567890');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('.masterkasa-notice-form input[type=submit]')]);
  await step('J1391105 подан (signWith), квитанция опросом → ключ в реестре', async () => {
    must(/notice:submitted/.test(await forms()), 'не подано: ' + (await forms()));
    pollForms();
    must(/notice:registered/.test(await forms()), 'нет квитанции: ' + (await forms()));
    must(/KEP_NOTICE.*registered/s.test(php('global $wpdb; echo wp_json_encode( $wpdb->get_results( "SELECT kind, status FROM {$wpdb->prefix}masterkasa_dps_forms" ) ), "\\n";')), 'строка dps_forms');
  });
  await mock('/mock/flags', {});
  await tab('keys');
  await clickIn('.masterkasa-company', 'masterkasa_key_verify');
  await step('«Перевірити ключ ще раз»: ключ зарегистрирован', async () => {
    must((await page.getAttribute('.masterkasa-company [data-registry]', 'data-registry')) === 'registered', 'реестр');
    must(!(await page.$('.masterkasa-key-problem')), 'проблема осталась');
  });
  await shot('keys-ready');

  // Второй ключ с тем же сертификатом — дубль (решение 4).
  await mock('/mock/flags', { twin: true });
  await click('masterkasa_key_connect');
  await step('дубль сертификата: предложение заменить токен у первого и удалить дубль', async () => {
    must(await page.$('.masterkasa-twin'), 'нет блока дубля');
    must((await mock('/mock/state')).creds[1].ref.startsWith('key-'), 'второе имя');
  });
  await shot('keys-twin');
  await clickIn('.masterkasa-twin', 'masterkasa_key_drop_twin');
  await step('дубль удалён без смены и без КЕП', async () => { must((await mock('/mock/state')).creds[1].status === 'deleted', 'дубль'); });
  await mock('/mock/flags', {});
  await clickIn('tr[data-masterkasa-key="main"]', 'masterkasa_key_freeze');
  await step('заморозить / разморозить', async () => {
    must((await mock('/mock/state')).creds[0].status === 'frozen', 'не заморожен');
  });
  await clickIn('tr[data-masterkasa-key="main"]', 'masterkasa_key_unfreeze');
  must((await mock('/mock/state')).creds[0].status === 'active', 'не разморожен');

  // Мастер: синхронизация кабинета, 20-ОПП, 1-ПРРО, 5-ПРРО.
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=manage');
  await shot('registers-manage-empty');
  await clickIn('.wrap', 'masterkasa_reg_sync');
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=manage');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form:has(input[name=view][value=new]) input[type=submit]')]);
  await step('«Створити касу»: мастер после синхронизации кабинета', async () => {
    must(/view=new/.test(page.url()), page.url());
    must(/objects\/sync/.test(await mock('/mock/log')), 'нет objects/sync');
  });
  await shot('wizard-notice');
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=new&step=point');
  await page.fill('input[name=name]', 'Інтернет-магазин');
  await page.type('[data-katottg-search]', 'Киї', { delay: 50 });
  await page.waitForSelector('[data-katottg-list] button[data-code="UA80000000000093317"]', { timeout: 15000 });
  await shot('wizard-point-katottg');
  await page.click('[data-katottg-list] button[data-code="UA80000000000093317"]');
  await step('КАТОТТГ: подсказка подставила код через REST плагина', async () => {
    must((await page.inputValue('[data-katottg-code]')) === 'UA80000000000093317', 'код');
    must((await mock('/mock/state')).katottg_calls >= 1, 'нет запроса к справочнику');
  });
  await page.fill('input[name=street]', 'вул. Хрещатик');
  await page.fill('input[name=building]', '1');
  await shot('wizard-point');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form.masterkasa-wizard input[type=submit]')]);
  await step('20-ОПП подано, переход на 1-ПРРО', async () => {
    must(/step=register/.test(page.url()) && (await page.$('.masterkasa-dps-sent')), page.url());
    pollForms();
    must(/point:registered/.test(await forms()), await forms());
  });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=new&step=register');
  await shot('wizard-register');
  await page.fill('input[name=registerName]', 'Каса сайту');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form.masterkasa-wizard input[type=submit]')]);
  pollForms();
  await step('1-ПРРО: каса зарегистрирована, появилась в «Створені в MasterKasa»', async () => {
    must(/registration:registered/.test(await forms()), await forms());
    must(/step=signer/.test(page.url()), page.url());
  });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=new&step=signer');
  await shot('wizard-signer');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form.masterkasa-wizard input[type=submit]')]);
  pollForms();
  await step('5-ПРРО подан и зарегистрирован, письма с результатами в очереди', async () => {
    must(/signer:registered/.test(await forms()), await forms());
    const mails = php('global $wpdb; echo "M:", $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}masterkasa_mail WHERE kind = \\"dps_form_result\\"" ), "\\n";');
    must(/M:[4-9]/.test(mails), 'писем: ' + mails);
  });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=manage');
  await shot('registers-manage');
  const fn = await page.$eval('table.masterkasa-registers tr[data-masterkasa-register]', (tr) => tr.getAttribute('data-masterkasa-register'));
  await page.click(`tr[data-masterkasa-register="${fn}"] details.masterkasa-connect summary`);
  await page.check(`tr[data-masterkasa-register="${fn}"] input[name=vat][value="1"]`);
  await shot('registers-connect');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load', timeout: 90000 }), page.click(`tr[data-masterkasa-register="${fn}"] details.masterkasa-connect input[type=submit]`)]);
  await step('касса подключена, ключ кассы подтверждён на странице Kasa (КЕП после закрепления)', async () => {
    must((await mock('/mock/state')).regs.map(String).includes(fn), 'нет кассы в Kasa');
    must(/POST \/v1\/registrars\/\d+\/keys .*201/.test(await mock('/mock/log')), 'нет выпуска ключа кассы');
    const key = php(`global $wpdb; echo "K:", $wpdb->get_var( "SELECT register_key_cipher IS NOT NULL FROM {$wpdb->prefix}masterkasa_registers WHERE fiscal_number = \\"${fn}\\"" ), "\\n";`);
    must(/K:1/.test(key), 'ключ кассы не сохранён');
  });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=manage');
  await clickIn(`tr[data-masterkasa-register="${fn}"]`, 'masterkasa_reg_activate');
  await step('фискальная касса активна', async () => {
    const id = php(`global $wpdb; echo "A:", (int) get_option( "masterkasa_settings" )["active_register_id"] === (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}masterkasa_registers WHERE fiscal_number = \\"${fn}\\"" ) ? 1 : 0, "\\n";`);
    must(/A:1/.test(id), 'не активна');
  });

  // Чек заказа на фискальной кассе — ключом кассы, mode async.
  const fiscal = newOrder('bacs', 'processing', product('Кава в зернах', '80', '0901210000'));
  await page.goto(orderUrl(fiscal));
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#masterkasa-receipts a[href*="masterkasa_order_fiscalize"]')]);
  await drain();
  await step('чек заказа выдан фискальной кассой', async () => {
    const env = php(`global $wpdb; echo "E:", $wpdb->get_var( "SELECT CONCAT(status, \\"/\\", register_env) FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = ${fiscal}" ), "\\n";`);
    must(/E:ISSUED\/PRODUCTION/.test(env), env);
  });
  await page.goto(orderUrl(fiscal));
  await shotBox('order-fiscal-issued');

  // Смены: состояние активной кассы из фона, X-звіт, закрыть смену (Z), журнал из REST.
  php('MasterKasa\\Jobs::registers_states();');
  await tab('registers');
  await step('смена открыта первым чеком', async () => { must((await page.getAttribute('.masterkasa-active [data-shift]', 'data-shift')) === 'open', 'смена'); });
  await shot('registers-active');
  await clickIn('.wrap', 'masterkasa_report');
  await step('X-звіт показан', async () => { must(/X-ЗВІТ/.test(await page.textContent('.masterkasa-report')), 'нет X'); });
  await shot('registers-x-report');
  await tab('registers');
  await clickIn('.masterkasa-active', 'masterkasa_shift_close');
  await step('смена закрыта (Z-звіт)', async () => { must((await page.getAttribute('.masterkasa-active [data-shift]', 'data-shift')) === 'closed', 'смена'); });
  await page.waitForSelector('.masterkasa-shifts table tr[data-shift="closed"]', { timeout: 30000 });
  await shot('registers-journal');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('.masterkasa-shifts tr[data-shift="closed"] button[type=submit]')]);
  await step('Z-звіт из журнала смен', async () => { must(/Z-ЗВІТ/.test(await page.textContent('.masterkasa-report')), 'нет Z'); });

  // Налоговые группы кассы: только между сменами, ключ идемпотентности от набора.
  await tab('settings');
  await page.check('form.masterkasa-tax-change input[name="add[]"][value="p4"]');
  await shot('settings-tax-change');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form.masterkasa-tax-change input[type=submit]')]);
  await step('группы кассы изменены: В — ПДВ 7% добавлена', async () => {
    must((await mock('/mock/state')).taxgroup_puts === 1, 'PUT');
    must(/В — ПДВ \(7%\)/.test(await page.textContent('.wrap')), 'нет группы В');
  });

  // Доступ бухгалтера: создать (КЕП create_principal), токен показан один раз и не хранится, отозвать.
  await clickIn('.wrap', 'masterkasa_reader_issue');
  const token = await page.inputValue('[data-masterkasa-copy-source]');
  await step('токен бухгалтера показан один раз и нигде не хранится', async () => {
    must(/^frp_test_/.test(token), 'токен');
    must((await mock('/mock/state')).auditors === 1, 'auditor');
    const dump = execSync('npx wp-env run cli wp db export - 2>/dev/null', { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 });
    must(!dump.includes(token), 'токен в базе');
    must(!wp('bash -c "cat wp-content/debug.log"').includes(token), 'токен в debug.log');
  });
  await shot('settings-reader-token');
  await tab('settings');
  await step('повторный показ — токена нет', async () => { must(!(await page.$('[data-masterkasa-copy-source]')), 'токен показан снова'); });
  await shot('settings-reader-active');
  await clickIn('.wrap', 'masterkasa_reader_revoke');
  await step('доступ бухгалтера отозван (КЕП revoke_principal)', async () => {
    must((await mock('/mock/state')).auditors === 0, 'auditor остался');
    must(await page.$('form:has(input[name=action][value="masterkasa_reader_issue"])'), 'нет кнопки генерации');
  });

  // Риск печатки (решение 8): signWith печаткой после закрепления директором — отказ Kasa и совет.
  await mock('/mock/flags', { seal: true });
  await tab('keys');
  await click('masterkasa_key_connect');
  await mock('/mock/flags', { seal_denied: true });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=registers&view=new&step=point');
  await page.selectOption('form.masterkasa-wizard select[name=credential]', { index: 1 });
  await page.fill('input[name=name]', 'Склад');
  await page.fill('[data-katottg-code]', 'UA80000000000093317');
  await page.fill('input[name=street]', 'вул. Складська');
  await page.fill('input[name=building]', '7');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form.masterkasa-wizard input[type=submit]')]);
  await step('печатка после закрепления директором: KEP_SERVER_SIGN_FAILED с советом', async () => {
    must(/директор|director/i.test(await notice()), 'нет совета: ' + (await notice()));
  });
  await shot('wizard-seal-denied');
  await mock('/mock/flags', {});
  for (const t of ['keys', 'registers', 'settings', 'connection']) { await tab(t); await noSecretFields(t); }
  await mock('/mock/pin', { pinned: false }); // Отключение ниже проверяет код из письма (владелец не закреплён).

  // Стадия 7. «Огляд», журнал, карточка, справка, ссылки покупателю.
  await tab('overview');
  await step('праздник первого фискального чека со ссылкой в кабинет ДПС', async () => {
    must((await banner()) === 'celebrate', String(await banner()));
    must(await page.$('[data-banner="celebrate"] a[href*="cabinet.tax.gov.ua"]'), 'нет ссылки ДПС');
  });
  await shot('overview-celebrate');
  await click('masterkasa_celebrated');
  await step('после праздника — самый важный банер (чек со сбоем смены)', async () => { must((await banner()) === 'failed', String(await banner())); });
  await shot('overview-failed');
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts');
  await step('журнал: по умолчанию «Сьогодні», вкладки со счётчиками, данные', async () => {
    must((await page.$eval('select[name=range]', (el) => el.value)) === 'today', 'период');
    must((await page.$$('#the-list tr[data-masterkasa-row]')).length > 0, 'строк нет');
    must(await page.$('.subsubsub a[data-tab="failed"]'), 'нет вкладок');
  });
  await shot('journal');
  await Promise.all([page.waitForNavigation(), page.click('.subsubsub a[data-tab="failed"]')]);
  await step('вкладка «Потребують уваги»: сбой смены', async () => {
    const st = await page.$$eval('#the-list tr[data-status]', (trs) => trs.map((t) => t.getAttribute('data-status')));
    must(st.length && st.every((x) => ['FAILED', 'NEEDS_REVIEW', 'WAITING_FUNDS'].includes(x)), st.join());
  });
  await Promise.all([page.waitForNavigation(), page.click('#the-list a[href*="masterkasa_order_retry"]')]);
  await step('«Повторити» в журнале: отказ Kasa показан текстом, возврат в журнал', async () => {
    must(/tab=receipts/.test(page.url()), page.url());
    must(await page.$('.wrap > .notice'), 'нет сообщения');
  });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&range=custom&from=2020-01-01&to=2020-01-02');
  await step('период без чеков: «За цей період чеків немає» и «Показати всі чеки»', async () => { must(await page.$('.masterkasa-show-all'), 'нет кнопки'); });
  await shot('journal-empty-period');
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&range=all&rows=10');
  await step('пагинация: 10 строк, есть следующая страница', async () => {
    must((await page.$$('#the-list tr[data-masterkasa-row]')).length === 10, 'строк не 10');
    must(await page.$('.tablenav-pages .next-page'), 'нет следующей страницы');
  });
  const fiscalRow = php('global $wpdb; echo "R:", $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}masterkasa_receipts WHERE register_env = \\"PRODUCTION\\" AND status = \\"ISSUED\\" ORDER BY id LIMIT 1" ), "\\n";').match(/R:(\d+)/)[1];
  const orderNo = php(`global $wpdb; echo "N:", $wpdb->get_var( "SELECT order_number FROM {$wpdb->prefix}masterkasa_receipts WHERE id = ${fiscalRow}" ), "\\n";`).match(/N:(\S+)/)[1];
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&range=all&q=' + encodeURIComponent(orderNo));
  await step('поиск по номеру заказа', async () => { must((await page.$$('#the-list tr[data-masterkasa-row]')).length >= 1, 'не найдено'); });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&receipt=' + fiscalRow);
  await page.waitForSelector('.masterkasa-qr-image', { timeout: 20000 });
  await step('карточка выданного чека: лента SVG, QR из REST, история переведена', async () => {
    must(await page.$('svg.masterkasa-tape'), 'нет ленты');
    must((await mock('/mock/state')).qr_calls >= 1, 'QR не запрошен');
    const hist = await page.$$eval('.masterkasa-history td:nth-child(2)', (tds) => tds.map((t) => t.textContent));
    must(hist.length && hist.every((t) => !/^receipt\./.test(t)), 'сырые события: ' + hist.join(' | '));
  });
  await shot('card-issued');
  // Каталог: чек тестовой кассы — лента мока пишет «тестова каса», с фискальной кассой она бы спорила.
  const testRow = php('global $wpdb; echo "R:", $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}masterkasa_receipts WHERE status = \\"ISSUED\\" AND register_env = \\"LOCAL\\" AND type = \\"SALE\\" AND order_id IS NOT NULL ORDER BY id DESC LIMIT 1" ), "\\n";').match(/R:(\d+)/)[1];
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&receipt=' + testRow);
  await page.waitForSelector('.masterkasa-qr-image', { timeout: 20000 });
  await shot('card-test');
  const failedRow = php('global $wpdb; echo "R:", $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}masterkasa_receipts WHERE status = \\"FAILED\\" ORDER BY id LIMIT 1" ), "\\n";').match(/R:(\d+)/)[1];
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&receipt=' + failedRow);
  await shot('card-failed');
  const skippedRow = php('global $wpdb; echo "R:", $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}masterkasa_receipts WHERE status = \\"SKIPPED\\" ORDER BY id LIMIT 1" ), "\\n";').match(/R:(\d+)/)[1];
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&receipt=' + skippedRow);
  await shot('card-skipped');
  // Опрос карточки: чек в очереди → очередь выдаёт → карточка перезагружается сама.
  const polled = newOrder('bacs', 'processing', product('Печиво вівсяне', '15', '0901210000'));
  php(`MasterKasa\\Receipts\\Pipeline::fiscalize_order( ${polled}, "manual" );`);
  const pendingRow = php(`global $wpdb; echo "R:", $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = ${polled}" ), "\\n";`).match(/R:(\d+)/)[1];
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&receipt=' + pendingRow);
  await shot('card-pending');
  queue();
  await page.waitForSelector('.masterkasa-card[data-status="ISSUED"]', { timeout: 30000 });
  await step('карточка «У черзі» сама обновилась до «Фіскалізовано»', async () => { must(true, ''); });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=help&q=cron');
  await step('справка: поиск находит WP-Cron, пункты раскрыты', async () => {
    must((await page.$$('details.masterkasa-help-item[open]')).length >= 1, 'не найдено');
    must(/wp-cron/i.test(await page.textContent('.wrap')), 'нет текста');
  });
  await shot('help-search');
  await tab('help');
  await shot('help');
  // Ссылки покупателю: «Мій акаунт» и письмо WC «Виконано».
  const fiscalOrder = php(`global $wpdb; echo "O:", $wpdb->get_var( "SELECT order_id FROM {$wpdb->prefix}masterkasa_receipts WHERE id = ${fiscalRow}" ), "\\n";`).match(/O:(\d+)/)[1];
  php(`$o = wc_get_order( ${fiscalOrder} ); $o->set_customer_id( 1 ); $o->save();`);
  await tab('settings');
  await page.check('input[type=checkbox][name=link_in_account]');
  await page.check('input[type=checkbox][name=link_in_emails]');
  await click('masterkasa_settings_save');
  const viewUrl = php(`echo "U:", wc_get_endpoint_url( "view-order", ${fiscalOrder}, wc_get_page_permalink( "myaccount" ) ), "\\n";`).match(/U:(\S+)/)[1];
  await page.goto(viewUrl);
  await step('«Мій акаунт»: ссылка на фискальный чек и «Перевірити в ДПС»', async () => {
    must(await page.$('.masterkasa-customer-receipts a[href*="/public/receipts/"]'), 'нет публичной ссылки');
    must(await page.$('.masterkasa-customer-receipts a[href*="cabinet.tax.gov.ua"]'), 'нет ссылки ДПС');
  });
  await shot('my-account');
  php(`$html = ""; add_filter( "pre_wp_mail", function ( $n, $a ) use ( &$html ) { $html = $a["message"]; return true; }, 10, 2 ); $e = WC()->mailer()->get_emails(); $e["WC_Email_Customer_Completed_Order"]->trigger( ${fiscalOrder} ); file_put_contents( WP_CONTENT_DIR . "/uploads/masterkasa-e2e-email.html", $html );`);
  await page.goto(SITE + '/wp-content/uploads/masterkasa-e2e-email.html');
  await step('письмо WC «Виконано»: блок со ссылкой на чек', async () => { must(await page.$('.masterkasa-customer-receipts a[href*="/public/receipts/"]'), 'нет ссылки в письме'); });
  await shot('wc-email');
  php('unlink( WP_CONTENT_DIR . "/uploads/masterkasa-e2e-email.html" );');

  // Стадия 8. Модуль Billing: баланс Kasa, счета, нехватка средств, низкий баланс.
  await step('после фискальных чеков модуль сам обновил кэш баланса (задача через минуту после чека)', async () => {
    const jobs = php('echo "J:", count( as_get_scheduled_actions( array( "hook" => "masterkasa_billing_refresh_once", "group" => "masterkasa", "status" => array( "pending", "complete" ), "per_page" => 50 ), "ids" ) ), "\n";').match(/J:(\d+)/)[1];
    must(Number(jobs) > 0, 'задачи обновления после чека нет');
    php('do_action( "masterkasa_billing_refresh_once" );');
    must(php('echo "C:", is_array( get_option( "masterkasa_billing_cache" ) ) ? "yes" : "no", "\n";').includes('C:yes'), 'кэша нет');
  });
  php('delete_option( "masterkasa_billing_cache" );');
  await tab('balance');
  await step('«Баланс»: кэша нет — экран в Kasa не ходит, просит «Оновити»', async () => {
    must(!(await page.$('.masterkasa-kpis')), 'KPI без кэша');
  });
  await click('masterkasa_billing_refresh');
  await step('после «Оновити»: баланс, шкала цін, «Ви тут» на 1–100, періоду ще немає', async () => {
    must(await page.$('.masterkasa-kpi[data-kpi="balance"]'), 'нет баланса');
    must(await page.$('.masterkasa-no-period'), 'нет текста про период');
    must((await page.$$('.masterkasa-tiers tr')).length === 4, 'ярусов не 4');
    must((await page.$$eval('.masterkasa-tiers tr', (trs) => trs.findIndex((t) => t.classList.contains('masterkasa-tier-here')))) === 0, 'не первый ярус');
  });
  await shot('balance-no-period');
  // 1. Баланс 0.50 → чек WAITING_FUNDS, банер со ссылкой на «Баланс».
  await mock('/mock/billing', { balance: '0.50' });
  await mock('/mock/flags', { funds: true });
  const poor = newOrder('bacs', 'processing', product('Шоколад чорний', '30', '0901210000'));
  php(`MasterKasa\\Receipts\\Pipeline::fiscalize_order( ${poor}, "manual" );`);
  queue();
  const poorRow = () => JSON.parse(php(`global $wpdb; echo "J:", wp_json_encode( $wpdb->get_row( "SELECT id, receipt_id, status FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = ${poor}" ) ), "\\n";`).match(/J:(.*)/)[1]);
  const before = poorRow();
  await tab('overview');
  await step('нет средств: чек «Очікує поповнення», банер со ссылкой на «Баланс»', async () => {
    must(before.status === 'WAITING_FUNDS', before.status);
    must((await banner()) === 'waiting_funds', String(await banner()));
    must(await page.$('[data-banner="waiting_funds"] a[href*="tab=balance"]'), 'нет ссылки на «Баланс»');
  });
  await shot('overview-no-funds');
  // 2. Счёт: текст, QR через REST плагина, двойная отправка не даёт второго счёта.
  await tab('balance');
  await page.fill('.masterkasa-invoice-form input[name=amount]', '500');
  await Promise.all([page.waitForNavigation(), page.click('.masterkasa-invoice-form input[type=submit]')]);
  await page.waitForFunction(() => { const i = document.querySelector('img.masterkasa-invoice-qr'); return i && i.complete && i.naturalWidth > 0; }, null, { timeout: 20000 });
  await step('счёт создан: реквизиты, «Копіювати», QR НБУ картинкой', async () => {
    must(/РАХУНОК НА ОПЛАТУ/.test(await page.textContent('.masterkasa-invoice-text')), 'нет текста счёта');
    must(await page.$('.masterkasa-invoice [data-masterkasa-copy-text]'), 'нет копирования');
    const st = await mock('/mock/state');
    must(st.invoice_posts === 1 && st.inv_qr_calls >= 1, JSON.stringify({ p: st.invoice_posts, q: st.inv_qr_calls }));
  });
  await shot('balance-invoice');
  await page.evaluate(async () => {
    const f = document.querySelector('.masterkasa-invoice-form');
    const fd = new FormData(f);
    const url = f.getAttribute('action');
    await Promise.all([fetch(url, { method: 'POST', body: fd }), fetch(url, { method: 'POST', body: fd })]);
  });
  await step('двойная отправка формы: в Kasa ушёл один POST, счёт один', async () => {
    const st = await mock('/mock/state');
    must(st.invoice_posts === 1 && st.invoices === 1, JSON.stringify({ p: st.invoice_posts, i: st.invoices }));
  });
  // 3. Оплата зачислена, вебхук billing.payment_recorded → чек выдан тем же receipt_id.
  await mock('/mock/pay', { amount: '500.00' });
  php('MasterKasa\\Webhook::process( array( "type" => "billing.payment_recorded" ) );');
  queue();
  const after = poorRow();
  await step('оплата → вебхук → чек выдан тем же receipt_id', async () => {
    must(after.status === 'ISSUED', after.status);
    must(after.receipt_id === before.receipt_id, before.receipt_id + ' → ' + after.receipt_id);
  });
  php('MasterKasa\\Billing\\Cache::refresh();');
  await tab('balance');
  await step('«Баланс» с периодом: оплата и списание в журнале', async () => {
    must(!(await page.$('.masterkasa-no-period')), 'период не открыт');
    const types = await page.$$eval('.masterkasa-ledger tr[data-type]', (trs) => trs.map((t) => t.getAttribute('data-type')));
    must(types.includes('payment') && types.includes('charge'), types.join());
  });
  await shot('balance-period');
  // 4. Низкий баланс → банер на «Огляді». Чеки со сбоем стадии 7 переводятся в пропущенные: иначе их банер важнее.
  php('global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}masterkasa_receipts SET status = \\"SKIPPED\\", skip_reason = \\"CANCELLED\\" WHERE status IN (\\"FAILED\\", \\"NEEDS_REVIEW\\")" );');
  await mock('/mock/billing', { threshold: '1000.00' });
  php('MasterKasa\\Billing\\Cache::refresh();');
  await tab('overview');
  await step('низкий баланс: банер со ссылкой на «Баланс»; KPI периода Kasa на «Огляді»', async () => {
    must((await banner()) === 'low_balance', String(await banner()));
    must((await page.$$('.masterkasa-kpi')).length === 4, 'KPI не 4');
    must(await page.$('.masterkasa-tier-now'), 'нет шкалы на «Огляді»');
  });
  await shot('overview-billing');
  await tab('balance');
  await shot('balance-low');
  // 5. Счета недоступны: адрес получателя не подтверждён — честный текст, счёт не создан.
  await mock('/mock/flags', { issuer_unconfirmed: true });
  await page.fill('.masterkasa-invoice-form input[name=amount]', '300');
  await Promise.all([page.waitForNavigation(), page.click('.masterkasa-invoice-form input[type=submit]')]);
  await step('BILLING_ISSUER_UNCONFIRMED: «рахунки тимчасово недоступні», без нового счёта', async () => {
    must(await page.$('.wrap > .notice-error'), 'нет ошибки');
    must((await mock('/mock/state')).invoices === 1, 'счёт создан');
  });
  await shot('balance-issuer');
  await mock('/mock/flags', {});
  await tab('help');
  await step('справка: раздел «Баланс і ціна» со ссылкой на вкладку', async () => { must(await page.$('details.masterkasa-help-item a[href*="tab=balance"]'), 'нет раздела'); });

  // Стадия 9. Магазин в EUR: чек в гривнях по курсу НБУ (мок НБУ: EUR 49.5717), возврат по курсу продажи.
  php('update_option( "woocommerce_currency", "EUR" );');
  await tab('settings');
  await step('магазин в EUR, пересчёт выключен: AUTO недоступен, к НБУ ни одного запроса', async () => {
    must(await page.isDisabled('input[name=mode][value=AUTO]'), 'AUTO доступен');
    must(!(await page.isChecked('input[name=fx_nbu][type=checkbox]')), 'настройка включена по умолчанию');
    must((await mock('/mock/state')).nbu_calls === 0, 'запросы к НБУ при выключенной настройке');
  });
  await page.check('input[name=fx_nbu][type=checkbox]');
  await click('masterkasa_settings_save');
  await page.check('input[name=mode][value=AUTO]');
  await click('masterkasa_settings_save');
  await step('«Замовлення в іншій валюті» включено — AUTO доступен и сохранён', async () => {
    must(await page.isChecked('input[name=fx_nbu][type=checkbox]'), 'настройка не сохранена');
    must(await page.isChecked('input[name=mode][value=AUTO]'), 'AUTO не сохранён');
  });
  await page.$eval('input[name=fx_nbu][type=checkbox]', (el) => el.scrollIntoView({ block: 'center' }));
  await page.screenshot({ path: `${out}-${LOCALE}-fx-settings.png` });
  const eurProduct = product('Кавоварка гейзерна', '100', '0901210000');
  const eurOrder = () => php(`$o = wc_create_order(); $o->add_product( wc_get_product( ${eurProduct} ), 1 ); $o->set_payment_method( "bacs" ); $o->set_payment_method_title( "bacs" ); $o->set_currency( "EUR" ); $o->set_billing_email( "buyer@example.com" ); $o->calculate_totals(); $o->save(); $o->update_status( "processing" ); echo "ORDER:", $o->get_id(), "\\n";`).match(/ORDER:(\d+)/)[1];
  // 1. НБУ недоступен: чек не создан, задача заказа отложена; после восстановления — чек.
  await mock('/mock/flags', { nbu_down: true });
  const eur = eurOrder();
  queue();
  const retries = () => Number(php(`echo "N:", count( as_get_scheduled_actions( array( "hook" => "masterkasa_order", "args" => array( ${eur}, "orders/paid" ), "group" => "masterkasa", "status" => "pending" ), "ids" ) ), "\\n";`).match(/N:(\d+)/)[1]);
  await step('НБУ недоступен: строки чека нет, повтор задачи заказа поставлен', async () => {
    must(rows(eur).length === 0, JSON.stringify(rows(eur)));
    must((await mock('/mock/state')).nbu_calls >= 1, 'к НБУ не ходили');
    must(retries() === 1, 'повтор не поставлен');
  });
  await mock('/mock/flags', {});
  // Повтор наступил: задача выполняется сейчас (как Action Scheduler по сроку).
  php(`global $wpdb; $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = %s AND args = %s", gmdate( "Y-m-d H:i:s", time() - 5 ), gmdate( "Y-m-d H:i:s", time() - 5 ), "masterkasa_order", "pending", wp_json_encode( array( ${eur}, "orders/paid" ) ) ) );`);
  await drain();
  const eurSale = () => rows(eur).find((r) => r.type === 'SALE') || {};
  const saleKop = () => Number(php(`global $wpdb; echo "K:", $wpdb->get_var( "SELECT total_kop FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = ${eur} AND type = \\"SALE\\"" ), "\\n";`).match(/K:(-?\d+)/)[1]);
  await step('после восстановления НБУ: чек выдан в гривнях по курсу (100.00 EUR → 4957.17 грн)', async () => {
    must(eurSale().status === 'ISSUED', JSON.stringify(eurSale()));
    must(saleKop() === 495717, String(saleKop()));
  });
  await page.goto(SITE + '/wp-admin/admin.php?page=masterkasa&tab=receipts&receipt=' + eurSale().id);
  await step('карточка чека: сумма заказа в EUR, курс НБУ, «Перераховано з EUR» в истории', async () => {
    const text = await page.textContent('.masterkasa-card-status');
    must(/100\.00 EUR/.test(text) && /49\.5717/.test(text), text.replace(/\s+/g, ' ').slice(0, 300));
    must(await page.$('.masterkasa-history tr[data-event="order.converted"]'), 'нет события в истории');
  });
  await shot('receipt-fx');
  // 2. Возврат всего заказа: видатковий чек на сумму продажи в гривнях.
  php(`$o = wc_get_order( ${eur} ); $items = array(); foreach ( $o->get_items() as $id => $it ) { $items[ $id ] = array( "qty" => $it->get_quantity(), "refund_total" => $it->get_total() ); } wc_create_refund( array( "order_id" => ${eur}, "amount" => $o->get_total(), "line_items" => $items, "reason" => "e2e" ) );`);
  await drain();
  await step('возврат заказа в EUR: видатковий чек на 4957.17 грн (курс продажи)', async () => {
    const ret = rows(eur).find((r) => r.type === 'RETURN') || {};
    must(ret.status === 'ISSUED', JSON.stringify(ret));
    const kop = Number(php(`global $wpdb; echo "K:", $wpdb->get_var( "SELECT total_kop FROM {$wpdb->prefix}masterkasa_receipts WHERE order_id = ${eur} AND type = \\"RETURN\\"" ), "\\n";`).match(/K:(-?\d+)/)[1]);
    must(kop === 495717, String(kop));
  });
  await tab('help');
  await step('справка: «Замовлення в іноземній валюті» описывает курс НБУ', async () => {
    must(/bank\.gov\.ua/.test(await page.textContent('.wrap')), 'нет текста о курсе НБУ');
  });
  // Магазин снова в гривнях, пересчёт выключен.
  php('update_option( "woocommerce_currency", "UAH" ); $s = get_option( "masterkasa_settings" ); $s["fx_nbu"] = false; update_option( "masterkasa_settings", $s );');


  // Стадия 10. Доступность всех вкладок и заказа с фискальным чеком, пока сайт подключён и данные есть.
  await step('доступность: подписи полей, имена кнопок, alt, контраст, видимый фокус (tests/e2e/a11y.js)', async () => {
    let out = '';
    try { out = execSync('node ' + __dirname + '/a11y.js', { env: { ...process.env, SITE, ORDER_ID: String(fiscalOrder) }, encoding: 'utf8', timeout: 300000 }); } catch (e) { out = (e.stdout || '') + (e.stderr || ''); }
    must(/A11Y: passed/.test(out), out.split('\n').filter((l) => /FAIL|^\s{5}/.test(l)).slice(0, 12).join(' | '));
  });

  // 7. Отключение: подтверждение в браузере и на странице Kasa (код из письма), ключи стёрты.
  await tab('connection');
  const dialogsBefore = dialogs.length; // Окна возвратов WooCommerce стадии 5 — до отключения.
  await click('masterkasa_disconnect_start');
  console.log('     сообщение:', await notice());
  await step('отключено: подтверждение в браузере, код из письма, ключи стёрты', async () => {
    must(dialogs.length - dialogsBefore === 1, 'окон подтверждения: ' + (dialogs.length - dialogsBefore));
    must(state().setup_status === 'NONE', state().setup_status);
    must((await mock('/mock/state')).adminKeys === 0, 'ключи администратора в Kasa не отозваны');
    must((await mock('/mock/log')).includes('302 confirmed'), 'нет подтверждения кодом из письма');
    must(await has('masterkasa_connect_start'), 'нет кнопки подключения');
  });
  await shot('disconnected');

  const uniq = [...new Set(failed)];
  console.log('ответы ≥ 400 (' + failed.length + '):', uniq.length ? '\n  ' + uniq.join('\n  ') : 'нет');
  console.log('console:', errs.length ? errs.join(' | ') : 'clean', '| в окне смены адреса:', windowErrs.length);
  console.log('раскладка (tests/e2e/layout.js):', layoutIssues.length ? '\n  ' + [...new Set(layoutIssues)].join('\n  ') : 'без нарушений');
  await browser.close();
  if (errs.length || failed.length || layoutIssues.length) process.exit(1);
})().catch(async (e) => { console.error('FAIL', e.message); if (global.mkFail) { await global.mkFail(); } process.exit(1); });
