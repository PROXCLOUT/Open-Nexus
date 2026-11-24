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
  assert.deepEqual(parseFragment(ok), { op: 'cell.purge', target: 'c-01h00000000000000000000001', nonce: 'AAAAAAAAAAAAAAAAAAAAAA', notAfter: '2026-11-24T12:00:00Z' });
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
