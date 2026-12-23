// Local, throwaway: Matlao's shop service (ContentDomains PR 263 build) against a real local Medusa (main).
// Made-up data only. Usage: node harness.mjs <path to apps/api> <publishable key>
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';
import { readFile, readdir } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';
import { execFileSync } from 'node:child_process';
const [api, pk] = process.argv.slice(2);
const req = createRequire(api + '/package.json');
const imp = (p) => import(pathToFileURL(api + '/' + p).href);
await import(pathToFileURL(req.resolve('reflect-metadata')).href);
const { PGlite } = await import(pathToFileURL(req.resolve('@electric-sql/pglite')).href);
const { ShopService } = await imp('dist/shop/shop.service.js');
const { unlimitedWrites } = await imp('dist/content/write-limits.js');
const M = 'http://localhost:9000';
const results = []; let failed = 0;
const check = (ok, msg, extra = '') => { results.push(`${ok ? 'PASS' : 'FAIL'}  ${msg}${extra ? ' — ' + extra : ''}`); if (!ok) failed++; console.log(results.at(-1)); };
const psql = (q) => execFileSync('docker', ['exec', 'lt-pg', 'psql', '-U', 'medusa', '-d', 'matlao_commerce', '-Atc', q], { encoding: 'utf8' }).trim();

async function call(path, { method = 'GET', body, token, store = false } = {}) {
  const headers = { 'content-type': 'application/json' };
  if (token) headers.authorization = `Bearer ${token}`;
  if (store) headers['x-publishable-api-key'] = pk;
  const res = await fetch(M + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  const text = await res.text(); const data = text ? JSON.parse(text) : {};
  if (!res.ok) throw Object.assign(new Error(`${method} ${path} -> ${res.status} ${text.slice(0, 300)}`), { status: res.status });
  return data;
}
// Medusa: a made-up product, GHS 1,000 each, stock 50 at the CB store, on the Matlao shop.
const { token } = await call('/auth/user/emailpass', { method: 'POST', body: { email: 'local@example.test', password: 'local-only-password-0001' } });
const { stock_locations: [location] } = await call('/admin/stock-locations?name=Consolidated%20Businesses%20store', { token });
const { sales_channels: [channel] } = await call('/admin/sales-channels?name=Matlao%20shop', { token });
const { shipping_profiles: [profile] } = await call('/admin/shipping-profiles?type=default', { token });
const handle = `local-test-${Date.now()}`;
const { product } = await call('/admin/products', { method: 'POST', token, body: {
  title: 'Local test drill (not for sale)', handle, status: 'published', options: [{ title: 'Size', values: ['One'] }],
  variants: [{ title: 'One', sku: handle, options: { Size: 'One' }, manage_inventory: true, prices: [{ currency_code: 'ghs', amount: 1000 }] }],
  shipping_profile_id: profile.id, sales_channels: [{ id: channel.id }], metadata: { company: 'cb', owner: 'cb' } } });
const { variants: [v] } = await call(`/admin/products/${product.id}/variants?fields=id,inventory_items.inventory_item_id`, { token });
const inv = v.inventory_items[0].inventory_item_id;
await call(`/admin/inventory-items/${inv}/location-levels`, { method: 'POST', token, body: { location_id: location.id, stocked_quantity: 50 } });
const level = async () => (await call(`/admin/inventory-items/${inv}?fields=location_levels.*`, { token })).inventory_item.location_levels.find((l) => l.location_id === location.id);
const ITEM = `med-cetech-${v.id}`;

// Matlao: its own schema in an in-memory Postgres, as its tests do.
const pg = new PGlite();
const client = (c) => ({ query: async (s, p = []) => { const r = await c.query(s, p); return { rows: r.rows, rowCount: r.affectedRows ?? r.rows.length }; } });
const sql = client(pg); const database = { ...sql, transaction: (fn) => pg.transaction((tx) => fn(client(tx))) };
const dir = api + '/migrations/';
for (const n of (await readdir(dir)).filter((n) => /^\d+.*\.sql$/.test(n)).sort()) await pg.exec(await readFile(dir + n, 'utf8'));
await sql.query("UPDATE commercial_settings SET value=$1::jsonb WHERE key='limits'", [JSON.stringify(unlimitedWrites())]);
const env = { NODE_ENV: 'development', MATLAO_BILLING_MODE: 'test', APP_ORIGIN: 'http://localhost:3000',
  MATLAO_SHOP_STORES: JSON.stringify([{ key: 'cetech', kind: 'medusa', mode: 'sell', label: 'CETECH', url: M, publishableKey: pk, seller: 'cb' }]) };
const shop = new ShopService(database, null, { env, fetcher: fetch });
const row = async (id) => (await sql.query('SELECT * FROM shop_orders WHERE id=$1', [id])).rows[0];
async function buyer(quantity = 1) {
  const a = { identityId: randomUUID(), accountId: randomUUID(), plan: 'Free', displayName: 'Test Buyer' };
  await sql.query("INSERT INTO accounts(id,kind,display_name,plan) VALUES($1,'personal',$2,'Free')", [a.accountId, a.displayName]);
  await sql.query('INSERT INTO identities(id,issuer,subject,account_id,display_name,email) VALUES($1,$2,$3,$4,$5,$6)', [a.identityId, 'https://users.example.test', a.identityId, a.accountId, a.displayName, `buyer-${a.accountId.slice(0, 8)}@example.test`]);
  await sql.query("INSERT INTO account_memberships(identity_id,account_id,role) VALUES($1,$2,'owner')", [a.identityId, a.accountId]);
  await shop.setQuantity(a, ITEM, { quantity });
  return a;
}
const same = { method: 'delivery', deliveryOption: 'delivery-same-day', market: 'GH', country: 'GH', area: 'Labone', phone: '024 123 4567', address: '12 Palm Street', accept: true };
const next = { ...same, deliveryOption: 'delivery-next-day' };
const station = { ...same, deliveryOption: 'delivery-station', area: 'Tamale', address: 'Neoplan, Circle' };
const pickup = { method: 'pickup', deliveryOption: 'pickup', market: 'GH', accept: true };
const PNG = 'data:image/png;base64,' + Buffer.from('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da6300010000050001cd5a2a6f0000000049454e44ae426082', 'hex').toString('base64');
const RUN = String(Date.now()).slice(-6); const TX1 = `LOC${RUN}A`, TX2 = `LOC${RUN}B`;
const safe = async (label, fn) => { try { await fn(); } catch (e) { check(false, label, e.message.slice(0, 300)); } };

// A. Delivery choices
await safe('delivery choices read from Medusa', async () => {
  const who = await buyer(1);
  const { options, momo } = await shop.checkoutOptions(who, 'cetech');
  const got = options.map((o) => `${o.code}:${o.price}`).join(', ');
  check(got === 'delivery-same-day:80, delivery-next-day:50, delivery-station:30, pickup:0', 'one item (GHS 1,000): same-day 80, next-day 50, station 30, pickup 0; old flat price hidden', got);
  check(options.every((o) => o.description && o.title), 'every choice has a title and description', options.map((o) => o.title).join(' | '));
  check(momo === true, 'MoMo offered to Matlao');
  await shop.setQuantity(who, ITEM, { quantity: 10 });
  const ten = (await shop.checkoutOptions(who, 'cetech')).options.map((o) => `${o.code}:${o.price}`).join(', ');
  check(ten === 'delivery-same-day:0, delivery-next-day:0, delivery-station:30, pickup:0', 'GHS 10,000: same-day and next-day free, station 30', ten);
  await shop.setQuantity(who, ITEM, { quantity: 9 });
  const nine = (await shop.checkoutOptions(who, 'cetech')).options.map((o) => `${o.code}:${o.price}`).join(', ');
  check(nine.startsWith('delivery-same-day:80, delivery-next-day:50'), 'back to GHS 9,000: prices return', nine);
});
for (const [label, body, price] of [['same-day', same, 80], ['next-day', next, 50], ['station', station, 30], ['pickup', pickup, 0]]) {
  await safe(`checkout with ${label}`, async () => {
    const who = await buyer(1);
    const order = await shop.checkout(who, { ...body, deliveryPrice: price });
    check(order.quote === price && order.amountDue === 1000 + price, `checkout with ${label}: delivery ${price}, due ${1000 + price}`, `quote ${order.quote}, due ${order.amountDue}, pay ${order.payment}`);
  });
}
await safe('free delivery checkout', async () => {
  const who = await buyer(10);
  const order = await shop.checkout(who, { ...next, deliveryPrice: 0 });
  check(order.quote === 0 && order.amountDue === 10000, 'GHS 10,000 with next-day: delivery 0, due 10,000', `quote ${order.quote}, due ${order.amountDue}`);
});

// B. Manual MoMo, Matlao to Medusa
const medusaOrderOf = async (id) => (await row(id)).medusa_order_id;
const momoRec = async (orderId) => (await call(`/admin/momo?status=`, { token })).momo_payments?.find((m) => m.order_id === orderId) ?? null;
let confirmedOrder = null;
await safe('MoMo order: hold', async () => {
  const who = await buyer(2); const before = (await level()).reserved_quantity;
  const order = await shop.checkout(who, { ...same, deliveryPrice: 80, payment: 'momo' });
  check(order.payment === 'momo' && order.stage === 'awaiting-payment' && !order.goodsPaymentUrl, 'MoMo checkout: order placed, waiting, no Paystack page', `stage ${order.stage}`);
  const mid = await medusaOrderOf(order.id);
  check(!!mid, 'Matlao kept the Medusa order id', mid);
  check((await level()).reserved_quantity === before + 2, 'stock held in Medusa');
  let read = await shop.momo(who, order.id);
  check(read.momo?.status === 'awaiting_payment' && read.momo.amount === 2080 && read.momo.account?.number === '0200000000', 'waiting screen: status, amount 2,080, test account', JSON.stringify(read.momo ?? read).slice(0, 200));
  check(read.momo.secondsLeft > 800 && read.momo.canExtend === false, 'about 15 minutes left, no extension yet', `${read.momo.secondsLeft}s`);
  check((await row(order.id)).goods_paid_at === null, 'authorized is not paid in Matlao');
  await shop.extendMomo(who, order.id).then(() => check(false, 'early extension refused'), (e) => check(/5 minutes/.test(e.message), 'early extension refused with Medusa\'s words', e.message));
  psql(`update momo_payment set expires_at = now() + interval '4 minutes' where order_id='${mid}'`);
  read = await shop.extendMomo(who, order.id);
  check(read.momo.extended === true && read.momo.secondsLeft > 1100, 'extension at 4 minutes left adds 15 minutes', `${read.momo.secondsLeft}s`);
  await shop.extendMomo(who, order.id).then(() => check(false, 'second extension refused'), (e) => check(true, 'second extension refused', e.message));
  await shop.sendMomoProof(who, order.id, { transactionId: TX1 }).then(() => check(false, 'proof without screenshot refused'), (e) => check(true, 'proof without screenshot refused', e.message));
  read = await shop.sendMomoProof(who, order.id, { transactionId: TX1, screenshot: PNG });
  check(read.momo.status === 'submitted' && read.order.stage === 'awaiting-payment', 'proof sent: submitted, still not paid', read.momo.message);
  const rec = await momoRec(mid);
  check(rec?.status === 'submitted', 'staff list in Medusa shows it to check');
  await call(`/admin/momo/${rec.id}/confirm`, { method: 'POST', token, body: {} });
  read = await shop.momo(who, order.id);
  const r = await row(order.id);
  check(read.momo.status === 'confirmed' && !!r.goods_paid_at && r.stage === 'ready-to-dispatch', 'Confirm in Medusa: Matlao marks it paid and ready to dispatch', `momo ${read.momo.status}, stage ${r.stage}`);
  const n = (await sql.query("SELECT title FROM notifications WHERE account_id=$1", [who.accountId])).rows.map((x) => x.title);
  check(n.filter((t) => t === 'Payment received').length === 1, 'member told "Payment received" once', n.join(', '));
  confirmedOrder = mid;
});
await safe('MoMo reused ID and Reject', async () => {
  const who = await buyer(1);
  const order = await shop.checkout(who, { ...pickup, deliveryPrice: 0, payment: 'momo' });
  await shop.sendMomoProof(who, order.id, { transactionId: TX1, screenshot: PNG }).then(() => check(false, 'reused transaction ID refused'), (e) => check(/already/.test(e.message), 'reused transaction ID refused', e.message));
  await shop.sendMomoProof(who, order.id, { transactionId: TX2, screenshot: PNG });
  const mid = await medusaOrderOf(order.id); const rec = await momoRec(mid);
  const before = (await level()).reserved_quantity;
  await call(`/admin/momo/${rec.id}/reject`, { method: 'POST', token, body: { reason: 'Local test: not received' } });
  const read = await shop.momo(who, order.id); const r = await row(order.id);
  check(read.momo.status === 'rejected' && r.stage === 'cancelled' && !r.goods_paid_at, 'Reject in Medusa: Matlao cancels, never paid', `momo ${read.momo.status}, stage ${r.stage}, reason ${read.momo.reason}`);
  check((await level()).reserved_quantity === before - 1, 'stock freed in Medusa');
});
await safe('MoMo expiry', async () => {
  const who = await buyer(1);
  const order = await shop.checkout(who, { ...pickup, deliveryPrice: 0, payment: 'momo' });
  const mid = await medusaOrderOf(order.id);
  psql(`update momo_payment set expires_at = now() - interval '1 minute' where order_id='${mid}'`);
  let st = '';
  for (let i = 0; i < 18; i++) { await new Promise((r) => setTimeout(r, 10_000)); st = (await momoRec(mid))?.status; if (st === 'expired') break; }
  check(st === 'expired', 'Medusa\'s job expires the hold', st);
  const read = await shop.momo(who, order.id); const r = await row(order.id);
  check(read.momo.status === 'expired' && r.stage === 'cancelled', 'Matlao shows it expired and cancels it', `momo ${read.momo.status}, stage ${r.stage}`);
});
console.log(`\n${results.length - failed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
