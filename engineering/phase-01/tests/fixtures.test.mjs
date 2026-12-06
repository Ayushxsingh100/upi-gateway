import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import test from 'node:test';
import { fixtureServer } from '../tools/fixtures.mjs';

test('synthetic fixtures and webhook receipts over loopback', async t => {
  const secret = 'fixture-only-key';
  const timestamp = 1767323045;
  const server = fixtureServer({ secret, now: () => timestamp });
  await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
  t.after(() => new Promise(resolve => server.close(resolve)));
  const base = 'http://127.0.0.1:'+server.address().port+'/fixtures';
  assert.deepEqual(await (await fetch(base+'/status')).json(), { state: 'PENDING', order: 'fixture-order' });
  const event = JSON.stringify({ event_id: 'fixture-event-01', data: { test: true } });
  const digest = createHmac('sha256', secret).update(timestamp+'.'+event).digest('hex');
  const send = (body, signature) => fetch(base+'/webhook', {
    method: 'POST', body, headers: { 'X-Signature': signature },
  });
  const signature = 't='+timestamp+',v1='+digest;
  assert.equal((await send(event, '')).status, 401);
  assert.equal((await send(event+' ', signature)).status, 401);
  assert.deepEqual(await (await send(event, signature)).json(), { duplicate: false });
  assert.deepEqual(await (await send(event, signature)).json(), { duplicate: true });
});
