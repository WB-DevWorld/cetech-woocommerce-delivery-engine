// Local test only: a pretend Paystack on 127.0.0.1:9922 for Medusa's fake-paystack preload. Never charges.
import { createServer } from 'node:http';
import { randomUUID } from 'node:crypto';
createServer(async (req, res) => {
  let body = ''; for await (const c of req) body += c;
  const answer = (code, data) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify({ status: code < 400, message: 'ok', data })); };
  const path = req.url.split('?')[0];
  if (req.method === 'POST' && path === '/transaction/initialize') { const reference = `ref${randomUUID().slice(0, 8)}`; return answer(200, { reference, access_code: 'code', authorization_url: `https://checkout.paystack.com/${reference}` }); }
  if (path.startsWith('/transaction/verify/')) return answer(200, { reference: path.split('/').pop(), status: 'abandoned' });
  answer(200, []);
}).listen(9922, '127.0.0.1', () => console.log('pretend Paystack on 9922'));
