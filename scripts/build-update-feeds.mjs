#!/usr/bin/env node
// Baut und signiert die Hersteller-Feeds (contracts/update-feed.md, contracts/vulnerability-feed.md).
//
//   node scripts/build-update-feeds.mjs stable          --releases <gh-releases.json> --key <ed25519-pem> --out <dir> [--now <iso>]
//   node scripts/build-update-feeds.mjs vulnerabilities --key <ed25519-pem> --out <dir> [--now <iso>] [--osv-dir <dir> --kev <datei> --epss <datei>]
//
// Schreibt <out>/stable.json bzw. vulnerabilities.json und daneben <name>.sig (Base64 der rohen Ed25519-Signatur ueber die exakten Bytes).
// Der Schluessel ist der Feed-Schluessel (OPENNEXUS_UPDATE_FEED_SIGNING_KEY), nie der Release- oder Store-Schluessel.
// HP-08: mit --pq-key <ml-dsa-65-pem> zusaetzlich <name>.mldsa.sig (Base64 der ML-DSA-65-Signatur ueber dieselben Bytes; scripts/pq-sign.sh,
// OpenSSL >= 3.5 oder das Go-Werkzeug nexus-pqsign). Enthaelt der oeffentliche Feed-Schluessel (update-feed-pubkey.pem) den ML-DSA-65-Schluessel,
// verlangt das Panel beide Signaturen.
import { execFileSync } from "node:child_process";
import { createPrivateKey, sign } from "node:crypto";
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { gunzipSync } from "node:zlib";
import { dirname, join } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

export const SECURITY_MARKER = /\[security\]/i; // im Release-Text (Tag-Nachricht)
export const EN_SEPARATOR = /^---en---\s*$/m; // trennt den deutschen vom englischen Text
const VERSION = /^v?(\d+\.\d+\.\d+)$/;
const MAX_RELEASES = 20;
const MAX_NOTE = 1000;

export function signBytes(bytes, keyPem) {
  return sign(null, bytes, createPrivateKey(keyPem)).toString("base64");
}

/** ML-DSA-65 signature (Base64) of bytes with the key file pqKeyPath, through scripts/pq-sign.sh. */
export function signBytesPq(bytes, pqKeyPath) {
  const tmp = mkdtempSync(join(tmpdir(), "feed-pq-"));
  try {
    writeFileSync(join(tmp, "m"), bytes);
    execFileSync("bash", [join(dirname(fileURLToPath(import.meta.url)), "pq-sign.sh"), pqKeyPath, join(tmp, "m"), join(tmp, "s")], { stdio: ["ignore", "ignore", "inherit"] });
    return readFileSync(join(tmp, "s")).toString("base64");
  } finally {
    rmSync(tmp, { recursive: true, force: true });
  }
}

function write(out, name, data, keyPem, pqKeyPath) {
  mkdirSync(out, { recursive: true });
  const bytes = Buffer.from(JSON.stringify(data, null, 2) + "\n");
  writeFileSync(join(out, name), bytes);
  writeFileSync(join(out, name + ".sig"), signBytes(bytes, keyPem) + "\n");
  if (pqKeyPath) writeFileSync(join(out, name + ".mldsa.sig"), signBytesPq(bytes, pqKeyPath) + "\n");
}

const iso = (d) => new Date(d).toISOString().replace(/\.\d+Z$/, "Z");

/** Release-Text -> {security, notes:{de,en}}. Format: deutscher Text, optional `---en---` und englischer Text, `[security]` irgendwo. */
export function parseNotes(body, version) {
  const text = String(body ?? "").replace(/\r/g, "");
  const security = SECURITY_MARKER.test(text);
  const clean = (s) => s.replace(new RegExp(SECURITY_MARKER, "gi"), "").replace(/\n{3,}/g, "\n\n").trim().slice(0, MAX_NOTE);
  const [de, ...rest] = text.split(EN_SEPARATOR);
  const fallback = `OpenNexus OS ${version}`;
  const deText = clean(de) || fallback;
  return { security, notes: { de: deText, en: clean(rest.join("\n")) || deText } };
}

/** @param releases Antwort von `gh api repos/<org>/<repo>/releases --paginate` (Seiten duerfen verschachtelt sein) */
export function stableFeed(releases, now = new Date()) {
  const list = releases.flat(Infinity)
    .filter((r) => r && !r.draft && !r.prerelease && VERSION.test(r.tag_name ?? "") && r.published_at)
    .map((r) => {
      const version = r.tag_name.replace(/^v/, "");
      const { security, notes } = parseNotes(r.body, version);
      return { version, publishedAt: iso(r.published_at), security, notes };
    })
    .sort((a, b) => b.version.localeCompare(a.version, undefined, { numeric: true }))
    .slice(0, MAX_RELEASES);
  if (list.length === 0) throw new Error("keine veroeffentlichte Version gefunden: kein Feed");
  return { channel: "stable", generatedAt: iso(now), releases: list };
}

// ---- Schwachstellen-Feed -------------------------------------------------------------------------------------------
// Nur was der Abgleich (Matcher/InstalledSoftware) kennt: Debian-Quellpakete der Zellen (Debian 13). PHP heisst in Debian php<N.M>
// und wird auf `php` abgebildet, begrenzt auf die Nebenversion (sonst traefe ein Fund fuer 8.4 jede andere PHP-Version).
export const SOURCES = [
  { ecosystem: "Debian:13", osv: "openssl", name: "openssl" },
  { ecosystem: "Debian:13", osv: "nginx", name: "nginx" },
  { ecosystem: "Debian:13", osv: "nodejs", name: "nodejs" },
  { ecosystem: "Debian:13", osv: "php8.4", name: "php", minor: "8.4" },
  { ecosystem: "Debian:12", osv: "php8.2", name: "php", minor: "8.2" },
];
// Debian kennt keinen CVSS-Wert; die Dringlichkeit wird auf einen Wert abgebildet (Naeherung, im Vertrag beschrieben)
const URGENCY = { critical: 9.5, high: 8.0, medium: 5.5, low: 3.0 };
const MAX_DETAILS = 2000;

function scoped(events, minor) {
  if (!minor) return events;
  const out = events.map((e) => (e.introduced === "0" ? { introduced: `${minor}.0` } : e));
  if (!out.some((e) => e.fixed)) out.push({ last_affected: `${minor}.99999` }); // ungepatcht: nur diese Nebenversion
  return out;
}

/** OSV-Eintraege (mehrere je CVE moeglich) zu je einem Eintrag je CVE: FeedSync nimmt die CVE als Schluessel. */
export function buildRecords(osvResults) {
  const byId = new Map();
  for (const { source, vulns } of osvResults) {
    for (const v of vulns) {
      // gleiche Regel wie FeedSync::primaryId: die erste gueltige CVE-Kennung aus Eintrags-ID, Aliasen (und upstream), sonst die ID
      const cve = [v.id, ...(v.aliases ?? []), ...(v.upstream ?? [])].find((a) => typeof a === "string" && /^CVE-\d{4}-\d+$/.test(a) && /^[A-Za-z0-9._:-]{3,40}$/.test(a));
      const id = cve ?? v.id;
      if (!/^[A-Za-z0-9._:-]{3,40}$/.test(id)) continue;
      const affected = [];
      let urgency = null;
      for (const a of v.affected ?? []) {
        if (a.package?.name !== source.osv || a.package?.ecosystem !== source.ecosystem) continue;
        const events = (a.ranges ?? []).flatMap((r) => r.events ?? []);
        if (events.length === 0) continue;
        urgency = a.ecosystem_specific?.urgency ?? urgency;
        affected.push({
          package: { ecosystem: source.ecosystem, name: source.name, purl: `pkg:deb/debian/${source.name}` },
          ranges: [{ type: "ECOSYSTEM", events: scoped(events, source.minor) }],
        });
      }
      if (affected.length === 0) continue;
      const known = byId.get(id);
      const record = known ?? {
        id, aliases: [], summary: String(v.summary ?? v.details ?? id).split("\n")[0].slice(0, 500), details: String(v.details ?? "").slice(0, MAX_DETAILS),
        published: v.published, modified: v.modified, severity: v.severity ?? [], affected: [], references: (v.references ?? []).slice(0, 10),
      };
      record.affected.push(...affected);
      record.aliases = [...new Set([...record.aliases, v.id, ...(v.aliases ?? [])])].filter((a) => a !== id);
      if (v.modified && (!record.modified || v.modified > record.modified)) record.modified = v.modified;
      const score = URGENCY[urgency] ?? null;
      if (score !== null && (record.database_specific?.cvss_score ?? 0) < score) record.database_specific = { cvss_score: score, cvss_source: "debian-urgency" };
      byId.set(id, record);
    }
  }
  return [...byId.values()].sort((a, b) => a.id.localeCompare(b.id));
}

async function load(location, init) {
  if (!/^https?:\/\//.test(location)) return readFileSync(location);
  const res = await fetch(location, { ...init, signal: AbortSignal.timeout(120_000) });
  if (!res.ok) throw new Error(`${location}: HTTP ${res.status}`);
  return Buffer.from(await res.arrayBuffer());
}

async function osvQuery(source, osvDir) {
  if (osvDir) {
    try { return JSON.parse(readFileSync(join(osvDir, `${source.ecosystem.replace(":", "_")}__${source.osv}.json`))).vulns ?? []; } catch { return []; }
  }
  const vulns = [];
  let token;
  do {
    const body = { package: { name: source.osv, ecosystem: source.ecosystem }, ...(token ? { page_token: token } : {}) };
    const page = JSON.parse(await load("https://api.osv.dev/v1/query", { method: "POST", body: JSON.stringify(body) }));
    vulns.push(...(page.vulns ?? []));
    token = page.next_page_token;
  } while (token);
  return vulns;
}

export function kevRows(json, ids) {
  return (json.vulnerabilities ?? []).filter((r) => ids.has(r.cveID)).map((r) => ({ cveId: r.cveID, dueDate: r.dueDate }));
}

export function epssRows(csv, ids) {
  const rows = [];
  for (const line of csv.split("\n")) {
    const [cve, score, percentile] = line.split(",");
    if (ids.has(cve)) rows.push({ cveId: cve, score: Number(score), percentile: Number(percentile) });
  }
  return rows;
}

export async function vulnerabilityFeed({ now = new Date(), osvDir, kev, epss } = {}) {
  const results = [];
  for (const source of SOURCES) results.push({ source, vulns: await osvQuery(source, osvDir) });
  const records = buildRecords(results);
  if (records.length === 0) throw new Error("OSV lieferte keine Eintraege: Feed wird nicht veroeffentlicht");
  const ids = new Set(records.map((r) => r.id));
  const kevBytes = await load(kev ?? "https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json");
  const epssBytes = await load(epss ?? "https://epss.cyentia.com/epss_scores-current.csv.gz");
  const epssText = (epssBytes[0] === 0x1f && epssBytes[1] === 0x8b ? gunzipSync(epssBytes) : epssBytes).toString();
  return {
    schema: "opennexus-vulnerability-feed/1",
    vulnerabilities: records,
    kev: kevRows(JSON.parse(kevBytes.toString()), ids),
    epss: epssRows(epssText, ids),
    generatedAt: iso(now),
  };
}

// ---- CLI -----------------------------------------------------------------------------------------------------------
async function main(argv) {
  const [cmd, ...rest] = argv;
  const opt = {};
  for (let i = 0; i < rest.length; i += 2) opt[rest[i].replace(/^--/, "")] = rest[i + 1];
  if (!["stable", "vulnerabilities"].includes(cmd) || !opt.key || !opt.out) {
    console.error("Aufruf: build-update-feeds.mjs stable|vulnerabilities --key <pem> --out <dir> [...] ");
    process.exit(2);
  }
  const keyPem = readFileSync(opt.key);
  const now = opt.now ? new Date(opt.now) : new Date();
  if (cmd === "stable") {
    write(opt.out, "stable.json", stableFeed(JSON.parse(readFileSync(opt.releases)), now), keyPem, opt["pq-key"]);
  } else {
    write(opt.out, "vulnerabilities.json", await vulnerabilityFeed({ now, osvDir: opt["osv-dir"], kev: opt.kev, epss: opt.epss }), keyPem, opt["pq-key"]);
  }
  console.log(`${cmd}: geschrieben nach ${opt.out}`);
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? "").href) {
  main(process.argv.slice(2)).catch((e) => { console.error(`Fehler: ${e.message}`); process.exit(1); });
}
