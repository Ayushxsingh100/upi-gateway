import { createHmac, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';

export function fixtureServer({ secret, now = () => Math.floor(Date.now() / 1000) }) {
  if (!secret) throw new Error('A synthetic webhook key is required.');
  const receiptIds = new Set();

  return createServer(async (request, response) => {
    if (request.method === 'GET' && request.url === '/fixtures/status') {
      response.writeHead(200, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify({ state: 'PENDING', order: 'fixture-order' }));
      return;
    }
    if (request.method !== 'POST' || request.url !== '/fixtures/webhook') {
      response.writeHead(404).end();
      return;
    }
    try {
      const chunks = [];
      let bytes = 0;
      for await (const chunk of request) {
        bytes += chunk.length;
        if (bytes > 8192) {
          response.writeHead(413).end();
          return;
        }
        chunks.push(chunk);
      }
      const body = Buffer.concat(chunks);
      const match = /^t=(\d+),v1=([a-f0-9]{64})$/.exec(request.headers['x-signature'] ?? '');
      if (!match || Math.abs(now() - Number(match[1])) > 300) {
        response.writeHead(401).end();
        return;
      }
      const expected = createHmac('sha256', secret).update(match[1]+'.').update(body).digest();
      if (!timingSafeEqual(expected, Buffer.from(match[2], 'hex'))) {
        response.writeHead(401).end();
        return;
      }
      const event = JSON.parse(body);
      if (event?.data?.test !== true || !/^fixture-[a-z0-9-]+$/.test(event.event_id ?? '')) {
        response.writeHead(422).end();
        return;
      }
      const duplicate = receiptIds.has(event.event_id);
      receiptIds.add(event.event_id);
      response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify({ duplicate }));
    } catch {
      response.writeHead(400).end();
    }
  });
}
