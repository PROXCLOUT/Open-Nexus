// node --test internal/approvepage/  (make test-approvepage)
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { parseFragment, challengeBytes, envelope, b64url } = require('./web/app.js');

// The same vector as TestChallengeVector in approvepage_vector_test.go (nexusd's approval.Challenge).
const VECTOR = { op: 'host.keys.rotate', node: 'node_4fc8cb92d69541e4', target: 'node/add:abc;remove:', nonce: 'AAAAAAAAAAAAAAAAAAAAAAAA', notAfter: '2026-11-24T12:00:00Z',
  challenge: 'puKVkfa-ZSxIO0uWQIgRUScpZaTRy5DbB9TJ488F2eU' };

test('challenge equals approval.Challenge of nexusd', async () => {
  const c = await challengeBytes(VECTOR.op, VECTOR.node, VECTOR.target, VECTOR.nonce, VECTOR.notAfter);
  assert.equal(b64url(c), VECTOR.challenge);
});

test('the node id is part of the challenge', async () => {
  const a = await challengeBytes(VECTOR.op, 'node_a', VECTOR.target, VECTOR.nonce, VECTOR.notAfter);
  const b = await challengeBytes(VECTOR.op, 'node_b', VECTOR.target, VECTOR.nonce, VECTOR.notAfter);
  assert.notEqual(b64url(a), b64url(b));
});

test('fragment parsing accepts a complete request and nothing else', () => {
  const ok = '#op=cell.purge&target=c-01h00000000000000000000001&nonce=AAAAAAAAAAAAAAAAAAAAAA&notAfter=2026-11-24T12:00:00Z';
  assert.deepEqual(parseFragment(ok), { op: 'cell.purge', target: 'c-01h00000000000000000000001', nonce: 'AAAAAAAAAAAAAAAAAAAAAA', notAfter: '2026-11-24T12:00:00Z', returnOrigin: '' });
  for (const bad of ['', '#', '#op=cell.purge', ok.replace('cell.purge', 'cell purge'), ok.replace('nonce=AAAAAAAAAAAAAAAAAAAAAA', 'nonce=short'),
    ok.replace('2026-11-24T12:00:00Z', 'tomorrow'), ok + '&target=<script>', ok.replace('c-01h', '<b>')]) {
    assert.equal(parseFragment(bad), null, bad);
  }
});

test('envelope has the fields nexusd expects, base64url without padding', () => {
  const buf = (s) => new TextEncoder().encode(s).buffer;
  const e = envelope({ nonce: 'N'.repeat(20), notAfter: '2026-11-24T12:00:00Z' },
    { rawId: buf('id?>'), response: { clientDataJSON: buf('cd'), authenticatorData: buf('ad'), signature: buf('sg') } });
  assert.deepEqual(Object.keys(e).sort(), ['authenticatorData', 'clientDataJSON', 'credentialId', 'nonce', 'notAfter', 'signature', 'type']);
  assert.equal(e.type, 'webauthn');
  for (const k of ['credentialId', 'clientDataJSON', 'authenticatorData', 'signature']) assert.match(e[k], /^[A-Za-z0-9_-]+$/);
});

// ── batch approval (several cells, one signature) ──
const { returnTarget, handBack, MSG_TYPE } = require('./web/app.js');
const BATCH = '#op=cell.purge&targets=c-c,c-a,c-b&nonce=AAAAAAAAAAAAAAAAAAAAAAAA&notAfter=2026-11-24T12:00:00Z';

test('batch challenge equals approval.Challenge of nexusd over BatchTarget (same vector as Go)', async () => {
  const req = parseFragment(BATCH);
  assert.deepEqual(req.targets, ['c-a', 'c-b', 'c-c']); // sorted for the signature, whatever order the link had
  assert.equal(req.target, 'batch:c-a,c-b,c-c');
  const c = await challengeBytes(req.op, 'node_4fc8cb92d69541e4', req.target, req.nonce, req.notAfter);
  assert.equal(b64url(c), 'gvj0HWNUiJPaRQBBkyz0AfD7ot4S9hk3PLttp_JG1VY');
});

test('batch fragment: refuses ambiguity, duplicates, forbidden characters and a forged single "batch:" target', () => {
  for (const bad of [BATCH + '&target=c-a', BATCH.replace('c-c,c-a,c-b', 'c-a,c-a'), BATCH.replace('c-c,c-a,c-b', 'c-a,c:b'), BATCH.replace('c-c,c-a,c-b', 'c-a,,c-b'),
    BATCH.replace('c-c,c-a,c-b', ''), BATCH + '&targets=c-d',
    '#op=cell.purge&target=batch:c-a,c-b&nonce=AAAAAAAAAAAAAAAAAAAAAAAA&notAfter=2026-11-24T12:00:00Z',
    BATCH.replace('c-c,c-a,c-b', Array.from({ length: 65 }, (_, i) => 'c' + i).join(','))]) {
    assert.equal(parseFragment(bad), null, bad);
  }
});

test('batch envelope carries the signed target list', () => {
  const buf = (s) => new TextEncoder().encode(s).buffer;
  const req = parseFragment(BATCH);
  const e = envelope(req, { rawId: buf('id'), response: { clientDataJSON: buf('cd'), authenticatorData: buf('ad'), signature: buf('sg') } });
  assert.deepEqual(e.targets, ['c-a', 'c-b', 'c-c']);
});

test('hand-back goes only to a login origin nexusd knows, never to *', () => {
  const info = { loginOrigins: ['https://panel.example.org'] };
  assert.equal(returnTarget(info, { returnOrigin: '' }), 'https://panel.example.org');
  assert.equal(returnTarget(info, { returnOrigin: 'https://panel.example.org/' }), 'https://panel.example.org');
  assert.equal(returnTarget(info, { returnOrigin: 'https://evil.example' }), '', 'the link cannot choose a foreign origin');
  assert.equal(returnTarget({ loginOrigins: ['https://a.example', 'https://b.example'] }, { returnOrigin: '' }), '', 'ambiguous: copy/paste');
  assert.equal(returnTarget({ loginOrigins: [] }, { returnOrigin: 'https://x.example' }), '');
  const sent = [];
  const opener = { postMessage: (m, o) => sent.push([m, o]) };
  assert.equal(handBack(opener, '*', { a: 1 }), false);
  assert.equal(handBack(opener, '', { a: 1 }), false);
  assert.equal(handBack(null, 'https://panel.example.org', { a: 1 }), false);
  assert.equal(handBack(opener, 'https://panel.example.org', { a: 1 }), true);
  assert.deepEqual(sent, [[{ type: MSG_TYPE, envelope: { a: 1 } }, 'https://panel.example.org']]);
});
