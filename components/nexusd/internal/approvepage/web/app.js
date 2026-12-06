'use strict';
// nexusd approval page (B-04). No framework, no network except GET /approve/info
// of this very origin. Everything shown comes from the link fragment (what the
// control plane asks for) or from /approve/info (what nexusd itself says: node
// id, rpId, approver credentials). The challenge is computed HERE from the
// values the human sees; the control plane cannot supply a different one.

const MAX_LIFETIME_MS = 10 * 60 * 1000; // nexusd refuses approvals with a longer notAfter

const TEXT = {
  de: {
    title: 'Freigabe', loading: 'Lade …', noRequest: 'Diese Seite wird mit einer Freigabeanfrage aus der Verwaltungsoberfläche geöffnet. Es liegt keine Anfrage vor.',
    badRequest: 'Die Anfrage ist unvollständig oder ungültig. Es wird nichts signiert.', expired: 'Die Anfrage ist abgelaufen. Fordere in der Verwaltungsoberfläche eine neue an.',
    tooLong: 'Die Gültigkeit der Anfrage ist länger als erlaubt. Es wird nichts signiert.', noCredential: 'Auf diesem Server ist kein Genehmiger für diese Herkunft eingetragen (nexusd approver add).',
    op: 'Aktion', target: 'Ziel', node: 'Server', expiry: 'Gültig bis', approve: 'Mit Passkey genehmigen', copy: 'Kopieren', copied: 'Kopiert.',
    warn: 'Prüfe Aktion, Ziel und Server. Mit der Genehmigung erlaubst du genau diese eine Handlung auf genau diesem Server. Sie lässt sich nicht rückgängig machen.',
    working: 'Warte auf den Passkey …', failed: 'Die Genehmigung ist fehlgeschlagen oder wurde abgebrochen.',
    done: 'Genehmigt. Kopiere diesen Text und füge ihn in der Verwaltungsoberfläche ein. Er gilt nur für diese Anfrage und bis zum angegebenen Ablauf.',
    register: 'Genehmiger registrieren. Das erzeugt einen neuen Passkey für diese Herkunft; eingetragen wird er erst durch den Befehl unten auf dem Server.',
    create: 'Passkey erzeugen', registered: 'Passkey erzeugt. Speichere den Schlüssel als key.pem und führe den Befehl auf dem Server aus:',
    ops: {
      'cell.purge': 'Zelle endgültig löschen', 'cell.purge_now': 'Zelle SOFORT endgültig löschen (ohne Karenzzeit)', 'mail.purge_now': 'Postfachdaten SOFORT endgültig löschen (ohne Karenzzeit)', 'snapshot.delete': 'Schnappschuss endgültig löschen', 'node.decommission': 'Server außer Betrieb nehmen', 'node.admit': 'Server in den Verbund aufnehmen (Fingerabdruck mit der Ausgabe des Installers vergleichen)', 'host.shell.open': 'System-Terminal öffnen (Root-Shell auf dem Host, wird aufgezeichnet)',
      'host.keys.rotate': 'Vertrauensschlüssel der Verwaltung ändern', 'mail.purge': 'Postfachdaten endgültig löschen',
    },
    unknownOp: 'Unbekannte Aktion (wird nur angezeigt, nicht erklärt)',
    needPanel: 'Diese Seite ist nur über das Panel erreichbar (als Administrator angemeldet). Öffne sie dort über „Freigabe-Passkey einrichten“ bzw. über die Freigabe-Aufforderung.',
    ticketUsed: 'Der Zugangslink wurde schon verwendet oder ist abgelaufen. Öffne die Seite erneut aus dem Panel.', tooMany: 'Zu viele Fehlversuche. Warte eine Minute.',
    regCommand: 'Befehl für diesen Server (als root ausführen, nachdem der Schlüssel als approver-key.pem gespeichert ist). Pfad anpassen, falls die Datei woanders gespeichert ist: ersetzen Sie <benutzer> durch Ihren Benutzernamen bzw. den vollständigen Pfad der Datei (absoluter Pfad, nicht ./):', regKey: 'Öffentlicher Schlüssel (approver-key.pem):', saveKey: 'Als Datei speichern',
    fingerprint: 'Fingerabdruck des neuen Servers (vergleichen)', cells: 'Zellen', batchHint: 'Eine Unterschrift gilt für alle aufgeführten Zellen dieses Servers.', sent: 'Genehmigt und an die Verwaltungsoberfläche übergeben. Du kannst dieses Fenster schließen.',
  },
  en: {
    title: 'Approval', loading: 'Loading …', noRequest: 'Open this page with an approval request from the management interface. There is no request.',
    badRequest: 'The request is incomplete or invalid. Nothing will be signed.', expired: 'The request has expired. Ask the management interface for a new one.',
    tooLong: 'The request is valid for longer than allowed. Nothing will be signed.', noCredential: 'No approver is registered on this server for this origin (nexusd approver add).',
    op: 'Action', target: 'Target', node: 'Server', expiry: 'Valid until', approve: 'Approve with passkey', copy: 'Copy', copied: 'Copied.',
    warn: 'Check action, target and server. By approving you allow exactly this one action on exactly this server. It cannot be undone.',
    working: 'Waiting for the passkey …', failed: 'The approval failed or was cancelled.',
    done: 'Approved. Copy this text and paste it into the management interface. It is valid for this request only and until the stated expiry.',
    register: 'Register an approver. This creates a new passkey for this origin; it only counts once the command below has been run on the server.',
    create: 'Create passkey', registered: 'Passkey created. Save the key as key.pem and run the command on the server:',
    ops: {
      'cell.purge': 'Permanently delete a cell', 'cell.purge_now': 'Permanently delete a cell NOW (no grace period)', 'mail.purge_now': 'Permanently delete mailbox data NOW (no grace period)', 'snapshot.delete': 'Permanently delete a snapshot', 'node.decommission': 'Decommission the server', 'node.admit': 'Admit the server to the cluster (compare the fingerprint with the installer output)', 'host.shell.open': 'Open the system terminal (root shell on the host, recorded)',
      'host.keys.rotate': 'Change the trust keys of the management', 'mail.purge': 'Permanently delete mailbox data',
    },
    unknownOp: 'Unknown action (shown, not explained)',
    needPanel: 'This page can only be reached through the panel (signed in as administrator). Open it there via "Set up approval passkey" or the approval prompt.',
    ticketUsed: 'The access link has already been used or has expired. Open the page again from the panel.', tooMany: 'Too many failed attempts. Wait a minute.',
    regCommand: 'Command for this server (run as root once the key is saved as approver-key.pem). Adjust the path if you saved it elsewhere: replace <benutzer> with your user name or the full path of the file (absolute path, not ./):', regKey: 'Public key (approver-key.pem):', saveKey: 'Save as file',
    fingerprint: 'Fingerprint of the new server (compare)', cells: 'Cells', batchHint: 'One signature covers all listed cells of this server.', sent: 'Approved and handed to the management interface. You can close this window.',
  },
};

const RE = {
  op: /^[a-z][a-z0-9]*(\.[a-z0-9_]+)+$/,
  target: /^[A-Za-z0-9._\/:;,=@+-]{1,300}$/,
  nonce: /^[A-Za-z0-9_-]{16,128}$/,
  notAfter: /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/,
};
const CELL_RE = /^[A-Za-z0-9._\/=@+-]{1,200}$/; // one target of a batch: no ',' ':' (they delimit the signed string)
const MAX_BATCH = 64; // approval.MaxBatch
const MSG_TYPE = 'opennexus.approval';

function b64url(bytes) {
  let s = '';
  const a = new Uint8Array(bytes);
  for (let i = 0; i < a.length; i++) s += String.fromCharCode(a[i]);
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function fromB64url(s) {
  s = s.replace(/-/g, '+').replace(/_/g, '/');
  while (s.length % 4) s += '=';
  const bin = atob(s);
  const out = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
  return out;
}

// parseFragment: "#op=..&target=..&nonce=..&notAfter=.." (one target) or
// "#op=..&targets=a,b,c&nonce=..&notAfter=.." (batch approval) -> {op,target,targets,nonce,notAfter,returnOrigin}
// or null. For a batch `target` is the signed string "batch:" + sorted names (approval.BatchTarget in nexusd),
// `targets` the sorted list. `return` is the origin of the panel that opened the page (checked later against nexusd's list).
function parseFragment(hash) {
  const p = new URLSearchParams(String(hash).replace(/^#/, ''));
  const isBatch = p.has('targets');
  if (isBatch && p.has('target')) return null; // ambiguous
  const keys = ['op', isBatch ? 'targets' : 'target', 'nonce', 'notAfter'];
  const raw = {};
  for (const k of keys) {
    if (p.getAll(k).length !== 1) return null; // a repeated or missing parameter is ambiguous: refuse
    raw[k] = p.get(k);
  }
  if (p.getAll('return').length > 1) return null;
  for (const k of ['op', 'nonce', 'notAfter']) if (!RE[k].test(raw[k])) return null;
  if (Number.isNaN(Date.parse(raw.notAfter))) return null;
  const returnOrigin = p.get('return') || '';
  if (returnOrigin.length > 255) return null;
  const req = { op: raw.op, nonce: raw.nonce, notAfter: raw.notAfter, returnOrigin };
  if (isBatch) {
    const list = raw.targets.split(',');
    if (list.length < 1 || list.length > MAX_BATCH || new Set(list).size !== list.length || !list.every((c) => CELL_RE.test(c))) return null;
    list.sort(); // byte order of ASCII, like sort.Strings
    req.targets = list;
    req.target = 'batch:' + list.join(',');
  } else {
    if (!RE.target.test(raw.target) || raw.target.startsWith('batch:')) return null; // a batch is only accepted as a visible list
    req.target = raw.target;
  }
  return req;
}

// challengeBytes: SHA-256(op "\n" nodeId "\n" target "\n" nonce "\n" notAfter), the
// same as approval.Challenge in nexusd (nexusd compares it with clientDataJSON).
async function challengeBytes(op, nodeId, target, nonce, notAfter, subtle) {
  const data = new TextEncoder().encode([op, nodeId, target, nonce, notAfter].join('\n'));
  return new Uint8Array(await (subtle || crypto.subtle).digest('SHA-256', data));
}

// envelope: the "approval" field of a nexusd request (batch: with the signed target list).
function envelope(req, cred) {
  const e = {
    type: 'webauthn', credentialId: b64url(cred.rawId), clientDataJSON: b64url(cred.response.clientDataJSON),
    authenticatorData: b64url(cred.response.authenticatorData), signature: b64url(cred.response.signature),
    nonce: req.nonce, notAfter: req.notAfter,
  };
  if (req.targets) e.targets = req.targets;
  return e;
}

// fragmentTicket: the access ticket of the control plane (`ticket=` in the fragment), or ''. Never part of the request the human sees or signs.
function fragmentTicket(hash) {
  const p = new URLSearchParams(String(hash).replace(/^#/, ''));
  const all = p.getAll('ticket');
  return all.length === 1 && /^[A-Za-z0-9_.-]{20,4096}$/.test(all[0]) ? all[0] : '';
}

// infoBody: the body of POST /approve/info: ticket plus exactly the values the page will show and sign (nexusd compares them with the ticket).
function infoBody(ticket, req) {
  return req ? { ticket, op: req.op, target: req.target, nonce: req.nonce, notAfter: req.notAfter } : { ticket, register: true };
}

// registerCommand: the command nexusd built for THIS installation (real paths), with the credential id filled in.
function registerCommand(template, credentialId) {
  return String(template).split('{{CREDENTIAL_ID}}').join(credentialId);
}

function normOrigin(o) { return String(o || '').trim().toLowerCase().replace(/\/+$/, ''); }

// returnTarget: the one origin the envelope may be posted to: an origin of the control plane login that nexusd
// itself knows (info.loginOrigins, --login-origin). The link may only choose among them (`return`); with exactly
// one known origin it is that one. Never '*', never an origin from the link alone. '' = no automatic hand-over.
function returnTarget(info, req) {
  const known = (info.loginOrigins || []).map(normOrigin).filter(Boolean);
  const wanted = normOrigin(req.returnOrigin);
  if (wanted) return known.includes(wanted) ? wanted : '';
  return known.length === 1 ? known[0] : '';
}

// handBack: posts the envelope to the opening panel window. True if a message was sent.
function handBack(opener, origin, env) {
  if (!opener || !origin || origin === '*') return false;
  try { opener.postMessage({ type: MSG_TYPE, envelope: env }, origin); return true; } catch (e) { return false; }
}

function pem(der) {
  const b = btoa(String.fromCharCode(...new Uint8Array(der)));
  return '-----BEGIN PUBLIC KEY-----\n' + b.replace(/(.{64})/g, '$1\n').replace(/\n$/, '') + '\n-----END PUBLIC KEY-----\n';
}

if (typeof module !== 'undefined') {
  module.exports = { fragmentTicket, infoBody, registerCommand, parseFragment, challengeBytes, envelope, returnTarget, handBack, b64url, fromB64url, MAX_LIFETIME_MS, MSG_TYPE };
}

if (typeof document !== 'undefined') {
  const $ = (id) => document.getElementById(id);
  const t = TEXT[(navigator.language || 'de').toLowerCase().startsWith('de') ? 'de' : 'en'];
  const status = (msg, bad) => { $('status').textContent = msg; $('status').className = bad ? 'warn' : ''; };
  document.documentElement.lang = t === TEXT.de ? 'de' : 'en';
  $('title').textContent = t.title;
  document.title = 'OpenNexus ' + t.title;
  status(t.loading);

  const labels = { 'l-op': t.op, 'l-target': t.target, 'l-node': t.node, 'l-cells': t.cells, 'l-fp': t.fingerprint, 'l-expiry': t.expiry };
  for (const id of Object.keys(labels)) $(id).textContent = labels[id];

  // the ticket leaves the address bar at once (it is single use anyway); the rest of the fragment stays readable
  const ticket = fragmentTicket(location.hash);
  const isRegister = new URLSearchParams(location.hash.replace(/^#/, '')).has('register');
  try {
    const p = new URLSearchParams(location.hash.replace(/^#/, ''));
    p.delete('ticket');
    history.replaceState(null, '', location.pathname + (p.toString() ? '#' + p.toString() : ''));
  } catch (e) { /* not essential */ }

  async function fetchInfo(body) {
    let res;
    try {
      res = await fetch('/approve/info', { method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    } catch (e) { status(t.failed, true); return null; }
    if (res.status === 429) { status(t.tooMany, true); return null; }
    if (!res.ok) {
      let reason = '';
      try { reason = (await res.json()).error || ''; } catch (e) { /* none */ }
      status(reason === 'ticket_expired' || reason === 'ticket_used' ? t.ticketUsed : t.needPanel, true);
      return null;
    }
    return res.json();
  }

  (async function main() {
    if (!ticket) { status(t.needPanel, true); return; }
    let req = null;
    if (!isRegister) {
      if (!location.hash || location.hash === '#') { status(t.noRequest, true); return; }
      req = parseFragment(location.hash);
      if (!req) { status(t.badRequest, true); return; }
      const na0 = Date.parse(req.notAfter);
      if (na0 <= Date.now()) { status(t.expired, true); return; }
      if (na0 - Date.now() > MAX_LIFETIME_MS + 60 * 1000) { status(t.tooLong, true); return; }
    }
    const info = await fetchInfo(infoBody(ticket, req)); // without a valid ticket nexusd answers 403 and nothing is offered
    if (!info) return;
    if (isRegister) return registerMode(info);
    if (info.purpose !== 'approve') { status(t.needPanel, true); return; }
    const na = Date.parse(req.notAfter);
    if (!info.credentials.length) { status(t.noCredential, true); return; }

    $('v-op').textContent = req.op + ' – ' + (t.ops[req.op] || t.unknownOp);
    if (req.targets) {
      $('l-target').hidden = $('v-target').hidden = true;
      $('l-cells').hidden = $('d-cells').hidden = false;
      $('v-cells').replaceChildren(...req.targets.map((c) => { const li = document.createElement('li'); li.textContent = c; return li; }));
      $('batch-hint').textContent = t.batchHint;
    } else {
      $('v-target').textContent = req.target;
    }
    const adm = req.op === 'node.admit' ? /^node\/[A-Za-z0-9_-]+\/([0-9a-f]{64})\/(.+)$/.exec(req.target || '') : null;
    if (adm) { // the human compares THIS with the installer output: first 128 bit in blocks of four
      $('v-fp').textContent = adm[1].slice(0, 32).match(/.{4}/g).join(' ') + '  (' + adm[2] + ')';
      $('l-fp').hidden = $('v-fp').hidden = false;
    }
    $('v-node').textContent = info.nodeId; // from nexusd itself, not from the link
    $('v-expiry').textContent = new Date(na).toLocaleString() + ' (' + req.notAfter + ')';
    $('warn').textContent = t.warn;
    $('approve').textContent = t.approve;
    $('request').hidden = false;
    status('');

    $('approve').addEventListener('click', async () => {
      $('approve').disabled = true;
      status(t.working);
      try {
        const challenge = await challengeBytes(req.op, info.nodeId, req.target, req.nonce, req.notAfter);
        const cred = await navigator.credentials.get({ publicKey: {
          challenge, rpId: info.rpId, userVerification: 'required', timeout: 120000,
          allowCredentials: info.credentials.map((c) => ({ type: 'public-key', id: fromB64url(c.id) })),
        } });
        const env = envelope(req, cred);
        $('envelope').value = JSON.stringify(env);
        // hand the result to the panel window that opened this page (only to the login origin nexusd knows); copy/paste stays as fallback
        const sent = handBack(window.opener, returnTarget(info, req), env);
        $('result-text').textContent = sent ? t.sent : t.done;
        $('copy').textContent = t.copy;
        $('result').hidden = false;
        $('request').hidden = true;
        status('');
      } catch (e) {
        $('approve').disabled = false;
        status(t.failed, true);
      }
    });
    $('copy').addEventListener('click', async () => {
      $('envelope').select();
      try { await navigator.clipboard.writeText($('envelope').value); status(t.copied); } catch (e) { document.execCommand('copy'); }
    });
  })();

  function registerMode(info) {
    if (info.purpose !== 'register') { status(t.needPanel, true); return; }
    status('');
    $('register-text').textContent = t.register;
    $('create').textContent = t.create;
    $('register').hidden = false;
    $('create').addEventListener('click', async () => {
      try {
        const cred = await navigator.credentials.create({ publicKey: {
          challenge: crypto.getRandomValues(new Uint8Array(32)),
          rp: { id: info.rpId, name: 'OpenNexus approval' },
          user: { id: crypto.getRandomValues(new Uint8Array(16)), name: info.user || 'approver', displayName: info.user || 'Approver' },
          pubKeyCredParams: [{ type: 'public-key', alg: -7 }, { type: 'public-key', alg: -8 }],
          authenticatorSelection: { userVerification: 'required', residentKey: 'discouraged' }, attestation: 'none', timeout: 120000,
        } });
        const key = pem(cred.response.getPublicKey());
        $('reg-command').value = registerCommand(info.command, b64url(cred.rawId));
        $('reg-pem').value = key;
        $('reg-command-label').textContent = t.regCommand;
        $('reg-pem-label').textContent = t.regKey;
        $('copy-command').textContent = t.copy;
        $('save-key').textContent = t.saveKey;
        $('create').hidden = true;
        $('registered').hidden = false;
        status('');
        $('copy-command').addEventListener('click', async () => {
          try { await navigator.clipboard.writeText($('reg-command').value); status(t.copied); } catch (e) { $('reg-command').select(); document.execCommand('copy'); }
        });
        $('save-key').addEventListener('click', () => {
          const a = document.createElement('a');
          a.href = URL.createObjectURL(new Blob([key], { type: 'application/x-pem-file' }));
          a.download = 'approver-key.pem';
          a.click();
          URL.revokeObjectURL(a.href);
        });
      } catch (e) { status(t.failed, true); }
    });
  }
}
