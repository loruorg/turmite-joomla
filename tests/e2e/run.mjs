// End-to-end tests against a real shop and a real Turmite server in demo mode.
//
//   node run.mjs hika5|hika6|vm5 [name filter]
//
// Start both first: turmite-testbed up, shop.sh up. Use the same TESTBED_NAME, TESTBED_PORT, SHOP_NAME and SHOP_PORT for each
// command. Screenshots go to SCREENSHOTS (default: no screenshots). The tests run three at a time, those that start with
// "setting:" run alone at the end.
import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import hikashop from './hikashop.mjs';
import virtuemart from './virtuemart.mjs';

const [name = 'hika5', filter = ''] = process.argv.slice(2);
const here = dirname(fileURLToPath(import.meta.url));
const site = `http://localhost:${Number(process.env.SHOP_PORT ?? 18640) + { hika5: 1, hika6: 2, vm5: 3 }[name]}`;
const container = `${process.env.SHOP_NAME ?? 'tm-joomla'}-${name}`;
const shots = process.env.SCREENSHOTS;
if (shots) mkdirSync(shots, { recursive: true });

const run = (file, args) => execFileSync(file, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim();
const testbed = (...args) => run(join(here, 'turmite-testbed'), args);
const sql = (query) => run(join(here, 'shop.sh'), ['sql', name, query]);
const env = Object.fromEntries(testbed('env').split('\n').map((line) => line.split(/=(.*)/s).slice(0, 2)));

const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const assert = (ok, message) => {
  if (!ok) throw new Error(message);
};
const equal = (got, want, what) => assert(String(got) === String(want), `${what}: want ${want}, got ${got}`);
async function until(read, want, what) {
  let got;
  for (let i = 0; i < 80; i++) {
    got = read();
    if (String(got) === String(want)) return;
    await sleep(500);
  }
  equal(got, want, what);
}

const browser = await chromium.launch();
async function text(page) {
  const body = await page.locator('body').innerText();
  assert(!/(LIB|PLG|PKG)_\w*TURMITE\w*/.test(body), `the page has a text without a translation: ${/(LIB|PLG|PKG)_\w*TURMITE\w*/.exec(body)}`);
  return body;
}
const shot = (page, file) => shots && page.screenshot({ path: join(shots, `${name}-${file}.png`), fullPage: true });
async function open(width = 1280, height = 900) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'en-US' });
  await context.route((url) => url.hostname !== 'localhost', (route) => route.abort());
  const page = await context.newPage();
  page.setDefaultTimeout(45000);
  return page;
}
async function admin() {
  const page = await open(1440, 1000);
  await page.goto(`${site}/administrator/`);
  await page.fill('[name=username]', 'admin');
  await page.fill('[name=passwd]', 'turmite-testbed-only');
  await page.click('#btn-login-submit');
  await page.locator('#btn-login-submit').waitFor({ state: 'detached' });
  await page.waitForLoadState('load');
  return page;
}

const shop = (name === 'vm5' ? virtuemart : hikashop)({ site, sql, open, admin, env, shot, assert, equal, run, container });
const { waiting, paid, hold, canceled, refunded } = shop.states;

const reload = (o) => ([o.id, o.number, o.total, o.currency, o.token] = shop.find(o).split('\t'));
const invoices = (o) => sql(`select count(*) from jos_turmite_invoices where order_id=${o.id}`);
const invoice = (o) => ([o.invoice, o.invoiceUrl] = sql(`select invoice_id, invoice_url from jos_turmite_invoices where order_id=${o.id} order by created desc limit 1`).split('\t'));
const notes = (o) => sql(`select group_concat(status, ':', note order by id) from jos_turmite_events where order_id=${o.id}`);
/** Places an order with the checkout of the shop. */
async function order(o) {
  await shop.checkout(o);
  await shop.confirm(o);
  await o.page.waitForURL(`${env.TURMITE_URL}/i/**`);
  reload(o);
  invoice(o);
  equal(o.page.url(), o.invoiceUrl, 'invoice URL');
  equal(shop.status(o), waiting, 'status of the new order');
}

function ipn(body, { secret = env.TURMITE_IPN_SECRET, time = Math.floor(Date.now() / 1000), headers, url = shop.ipnUrl(), method = 'POST' } = {}) {
  const raw = typeof body === 'string' ? body : JSON.stringify(body);
  return fetch(url, {
    method,
    redirect: 'manual',
    body: method === 'GET' ? undefined : raw,
    headers: headers ?? {
      'content-type': 'application/json',
      'x-turmite-timestamp': String(time),
      'x-turmite-signature': `v1=${createHmac('sha256', secret).update(`${time}.${raw}`).digest('hex')}`,
    },
  }).then(async (r) => {
    // A PHP notice in the answer is an error too.
    const answer = await r.text();
    equal(/^\{.*\}$/.test(answer) && JSON.parse(answer).ok, r.status === 200, `answer body ${answer.slice(0, 200)}`);
    return r.status;
  });
}
let nextPayment = Date.now() * 1000;
const payment = (o, status, change = {}) => ({
  payment_id: nextPayment++, payment_status: status, order_id: o.id, invoice_id: Number(o.invoice), price_amount: Number(o.total), price_currency: o.currency,
  pay_amount: 0.001, actually_paid: 0.001, pay_currency: 'btc', network: 'btc', payin_hash: null, updated_at: new Date().toISOString(), ...change,
});

const tests = {
  async 'paid, and the same IPN again'(o) {
    await order(o);
    const done = JSON.parse(testbed('pay', o.id));
    await until(() => shop.status(o), paid, 'status');
    equal(shop.reference(o), done.payment_id, 'transaction ID');
    await o.page.goto(shop.returnUrl(o));
    assert((await text(o.page)).includes(shop.texts.paid), 'the return page says paid');
    assert(!(await text(o.page)).includes(shop.texts.waiting), 'the return page does not say waiting');
    await shot(o.page, 'paid');
    const again = payment(o, 'finished', { payment_id: Number(done.payment_id), actually_paid: done.actually_paid, updated_at: done.updated_at });
    const before = notes(o);
    equal(await ipn(again), 200, 'repeat');
    equal(notes(o), before, 'events after the repeat');
    equal(shop.changes(o, paid), 1, 'changes to paid');
  },

  async 'four IPNs at the same moment'(o) {
    await order(o);
    const body = payment(o, 'finished');
    equal(await Promise.all([1, 2, 3, 4].map(() => ipn(body))), '200,200,200,200', 'answers');
    equal(shop.status(o), paid, 'status');
    equal(shop.reference(o), body.payment_id, 'transaction ID');
    equal(shop.changes(o, paid), 1, 'changes to paid');
    equal(await ipn(payment(o, 'finished')), 200, 'a second payment');
    equal(shop.reference(o), body.payment_id, 'transaction ID after the second payment');
    assert(shop.history(o).includes('A second payment for this order finished.'), `note: ${shop.history(o)}`);
    equal(shop.status(o), paid, 'status after the second payment');
  },

  async 'return page before the payment, half paid, then the rest'(o) {
    await order(o);
    await o.page.goto(shop.returnUrl(o));
    assert((await text(o.page)).includes(shop.texts.waiting), 'the return page says not confirmed');
    equal(await o.page.getByRole('link', { name: 'Open the payment page' }).getAttribute('href'), o.invoiceUrl, 'payment link');
    await shot(o.page, 'return');
    equal(shop.status(o), waiting, 'status after the return page');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => notes(o)?.includes('partially_paid:partial'), true, 'half');
    equal(shop.status(o), hold, 'status after half');
    await o.page.goto(shop.returnUrl(o));
    assert((await text(o.page)).includes(shop.texts.partial), 'the return page says partial');
    testbed('pay', o.id, 'btc', '0.5');
    await until(() => shop.status(o), paid, 'status after the rest');
  },

  async 'refunded'(o) {
    await order(o);
    testbed('pay', o.id);
    await until(() => shop.status(o), paid, 'status');
    testbed('action', o.id, 'refunded');
    await until(() => shop.status(o), refunded, 'status after the refund');
  },

  async 'expired, then a late payment'(o) {
    await order(o);
    const old = payment(o, 'waiting');
    const current = payment(o, 'waiting');
    equal([await ipn(old), await ipn(current)], '200,200', 'two coins');
    equal(await ipn({ ...old, payment_status: 'expired' }), 200, 'the first coin expires');
    equal(shop.status(o), waiting, 'status after the older payment expired');
    equal(await ipn({ ...current, payment_status: 'expired', updated_at: new Date().toISOString() }), 200, 'the second coin expires');
    equal(shop.status(o), canceled, 'status');
    equal(await ipn({ ...current, payment_status: 'finished', updated_at: new Date().toISOString() }), 200, 'late payment');
    equal(shop.status(o), paid, 'status after the late payment');
    equal(await ipn({ ...current, payment_status: 'partially_paid', updated_at: '2020-01-01T00:00:00.000Z' }), 200, 'an old update');
    equal(shop.status(o), paid, 'status after an old update');
  },

  async 'back to the shop without a payment'(o) {
    await order(o);
    await o.page.getByRole('link', { name: /return to/i }).click();
    await o.page.waitForURL(`${site}/**`);
    assert((await text(o.page)).includes(shop.product ?? 'Botanical print'), 'the cart is still there');
    await shot(o.page, 'back');
    equal(shop.status(o), shop.canceledAfterReturn, 'status');
    equal(await ipn(payment(o, 'finished')), 200, 'late payment');
    equal(shop.status(o), paid, 'status after the late payment');
  },

  async 'refused IPNs'(o) {
    await order(o);
    const body = payment(o, 'finished');
    const now = Math.floor(Date.now() / 1000);
    equal(await ipn(body, { secret: 'wrong' }), 401, 'wrong signature');
    equal(await ipn(body, { headers: {} }), 401, 'no signature');
    equal(await ipn(body, { time: now - 400 }), 401, 'old');
    equal(await ipn(body, { time: now + 400 }), 401, 'future');
    equal(await ipn(body, { method: 'GET' }), 401, 'GET');
    equal(await ipn('not json'), 400, 'not JSON');
    equal(await ipn({ event: 'test', data: { message: 'Test event from Turmite.' } }), 200, 'test event');
    equal(await ipn({ ...body, order_id: '99999999' }), 404, 'unknown order');
    equal(await ipn({ ...body, order_id: "1' or '1'='1" }), 404, 'order that is no number');
    equal(shop.status(o), waiting, 'status after refused IPNs');
  },

  async 'wrong amount, currency or invoice'(o) {
    await order(o);
    for (const change of [{ price_amount: 0.01 }, { price_currency: 'jpy' }, { invoice_id: 1 }, { invoice_id: null }]) {
      equal(await ipn(payment(o, 'finished', change)), 200, JSON.stringify(change));
      equal(shop.status(o), hold, JSON.stringify(change));
    }
    assert(shop.history(o).includes('The payment does not agree with the order.'), 'note');
    equal(await ipn(payment(o, 'finished')), 200, 'the correct payment');
    equal(shop.status(o), paid, 'status after the correct payment');
  },

  async 'a change that failed runs again'(o) {
    await order(o);
    const body = payment(o, 'finished');
    // The state after an error between the event and the change of the order.
    sql(`insert into jos_turmite_events set shop='${name === 'vm5' ? 'virtuemart' : 'hikashop'}', order_id=${o.id}, payment_id='${body.payment_id}', status='finished', received='0.001', pay_amount='0.001', pay_currency='btc', network='btc', transaction_hash='', payment_updated='${body.updated_at}', action='pay', note='', mismatch='', applied=0, created=now()`);
    equal(await ipn(body), 200, 'answer');
    equal(shop.status(o), paid, 'status');
    equal(sql(`select count(*), min(applied) from jos_turmite_events where order_id=${o.id}`), '1\t1', 'events');
  },

  async 'order in the administration'(o) {
    await order(o);
    equal(await ipn(payment(o, 'partially_paid', { actually_paid: 0.0004, updated_at: '2026-01-01T00:00:01.000Z' })), 200, 'part');
    equal(await ipn(payment(o, 'finished', { payin_hash: '4a5e1e4baab89f3a32518a88c31bc87f618f76673e2cc77ab2127b7afdeda33b' })), 200, 'rest');
    equal(await ipn(payment(o, 'finished', { price_amount: 1 })), 200, 'wrong amount after the payment');
    equal(shop.status(o), paid, 'status');
    const page = await admin();
    await page.goto(shop.orderPage(o));
    const details = await text(page);
    for (const want of ['0.0004 of 0.001 BTC', '4a5e1e4b', 'The payment does not agree with the order. Check it in Turmite. (price_amount)']) {
      assert(details.includes(want), `the order page has "${want}"`);
    }
    await shot(page, 'order');
    await page.context().close();
  },

  async 'checkout'(o) {
    await shop.checkout(o);
    await shot(o.page, 'checkout');
    await o.page.setViewportSize({ width: 390, height: 844 });
    await shot(o.page, 'checkout-390');
  },

  async 'setting: the server refuses the key'(o) {
    await shop.checkout(o);
    shop.breakSettings();
    try {
      await shop.confirm(o);
      await o.page.getByText('The crypto payment could not start.').waitFor();
      assert((await text(o.page)).includes(shop.product ?? 'Botanical print'), 'the cart is still there');
      await shot(o.page, 'error');
      const log = run('docker', ['exec', container, 'cat', '/var/www/html/administrator/logs/turmite.php']);
      assert(/HTTP status 401/.test(log) && !log.includes(env.TURMITE_API_KEY.slice(3)), 'the log has the status and no key');
    } finally {
      shop.repairSettings();
    }
  },

  async 'setting: another payment currency'(o) {
    if (!shop.setCurrency) return;
    shop.setCurrency(true);
    try {
      await order(o);
      equal(o.currency, 'usd', 'currency');
      equal(sql(`select currency from jos_turmite_invoices where order_id=${o.id}`), 'USD', 'currency of the invoice');
      testbed('pay', o.id);
      await until(() => shop.status(o), paid, 'status');
    } finally {
      shop.setCurrency(false);
    }
  },

  async 'setting: not configured'(o) {
    shop.clearUrl();
    try {
      await shop.checkout(o).catch(() => {});
      equal(await shop.methodCount(o), 0, 'payment methods');
    } finally {
      shop.restoreUrl();
    }
  },

  async 'setting: offline mode'(o) {
    await order(o);
    const config = (value) => run('docker', ['exec', '-u', 'www-data', container, 'php', '/var/www/html/cli/joomla.php', 'config:set', `offline=${value}`, '-n']);
    config('true');
    try {
      equal(await ipn(payment(o, 'finished')), 200, 'answer');
      equal(shop.status(o), paid, 'status');
    } finally {
      config('false');
    }
  },
};

let failed = 0;
async function test(title, work) {
  const start = Date.now();
  const o = {};
  try {
    await work(o);
    console.log(`ok    ${title} (${((Date.now() - start) / 1000).toFixed(1)} s)`);
  } catch (e) {
    failed++;
    console.log(`FAIL  ${title}: ${e.message}\n      at ${o.page?.url()}`);
    if (o.page) await Promise.resolve(shot(o.page, `failed-${title.replace(/\W+/g, '-')}`)).catch(() => {});
  }
  await o.page?.context().close();
}
await test('settings page', shop.settings);
// The other tests need the settings.
if (failed) process.exit(1);
const chosen = Object.entries(tests).filter(([title]) => title.includes(filter));
const alone = chosen.filter(([title]) => title.startsWith('setting:'));
const queue = chosen.filter((entry) => !alone.includes(entry));
await Promise.all([1, 2, 3].map(async () => {
  for (let next; (next = queue.shift()); ) await test(...next);
}));
for (const next of alone) await test(...next);
await browser.close();
process.exit(failed ? 1 : 0);
