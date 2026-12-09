#!/usr/bin/env python3
"""Hilfen fuer scripts/spike/compose-spike.sh (ADR-0030 Phase 0), nur Python-Standardbibliothek.

  python3 compose_spike.py mkimage ELF OUTDIR      OCI-Layout mit genau einer Datei /pause (Einstieg ["/pause"]) bauen;
                                                   druckt den Digest des Manifests (Rueckfall, wenn kein Builder lief)
  python3 compose_spike.py layout2tags DIR NAME    tags.json fuer die Loopback-Registry (oci_hostile.py serve) aus index.json
                                                   eines OCI-Layouts schreiben; druckt den Digest, den Incus ziehen soll
  python3 compose_spike.py dnsmasq NAME=IP ...     raw.dnsmasq-Zeilen fuer ein Stack-Netz (host-record je Dienst, no-resolv)
  python3 compose_spike.py selftest                alles ohne root pruefen
"""
import gzip
import hashlib
import io
import json
import os
import re
import shutil
import sys
import tarfile
import tempfile

M_INDEX = "application/vnd.oci.image.index.v1+json"
M_MANIFEST = "application/vnd.oci.image.manifest.v1+json"
M_CONFIG = "application/vnd.oci.image.config.v1+json"
M_LAYER = "application/vnd.oci.image.layer.v1.tar+gzip"
DIGEST = re.compile(r"^sha256:[0-9a-f]{64}$")
NAME = re.compile(r"^[a-z][a-z0-9-]{0,30}$")
IPV4 = re.compile(r"^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$")


def put(root, data):
    d = "sha256:" + hashlib.sha256(data).hexdigest()
    os.makedirs(os.path.join(root, "blobs", "sha256"), exist_ok=True)
    with open(os.path.join(root, "blobs", "sha256", d[7:]), "wb") as f:
        f.write(data)
    return d, len(data)


def mkimage(elf, out):
    shutil.rmtree(out, ignore_errors=True)
    os.makedirs(out)
    raw = io.BytesIO()
    with tarfile.open(fileobj=raw, mode="w", format=tarfile.PAX_FORMAT) as t:
        with open(elf, "rb") as f:
            data = f.read()
        ti = tarfile.TarInfo("pause")
        ti.size, ti.mode, ti.mtime = len(data), 0o755, 0
        t.addfile(ti, io.BytesIO(data))
    diff = "sha256:" + hashlib.sha256(raw.getvalue()).hexdigest()
    layer, lsize = put(out, gzip.compress(raw.getvalue(), mtime=0))
    cfg = {"architecture": "amd64", "os": "linux", "config": {"Entrypoint": ["/pause"]},
           "rootfs": {"type": "layers", "diff_ids": [diff]}}
    cdig, csize = put(out, json.dumps(cfg, sort_keys=True).encode())
    man = {"schemaVersion": 2, "mediaType": M_MANIFEST, "config": {"mediaType": M_CONFIG, "digest": cdig, "size": csize},
           "layers": [{"mediaType": M_LAYER, "digest": layer, "size": lsize}]}
    mdig, msize = put(out, json.dumps(man, sort_keys=True).encode())
    with open(os.path.join(out, "index.json"), "w") as f:
        json.dump({"schemaVersion": 2, "mediaType": M_INDEX, "manifests": [
            {"mediaType": M_MANIFEST, "digest": mdig, "size": msize, "platform": {"architecture": "amd64", "os": "linux"}}]}, f)
    with open(os.path.join(out, "oci-layout"), "w") as f:
        f.write('{"imageLayoutVersion":"1.0.0"}')
    return mdig


def layout2tags(root, name):
    """The digest Incus should pull: the first manifest of index.json (an image index stays an index: Incus picks the platform)."""
    with open(os.path.join(root, "index.json")) as f:
        idx = json.load(f)
    ms = idx.get("manifests") or []
    if not ms or not DIGEST.match(ms[0].get("digest", "")):
        raise SystemExit("index.json ohne Manifest")
    d = ms[0]["digest"]
    if not os.path.isfile(os.path.join(root, "blobs", "sha256", d[7:])):
        raise SystemExit("Manifest-Blob fehlt: " + d)
    with open(os.path.join(root, "tags.json"), "w") as f:
        json.dump({name: {"latest": d}}, f)
    return d


def dnsmasq(pairs):
    lines = []
    for p in pairs:
        n, _, ip = p.partition("=")
        if not NAME.match(n) or not IPV4.match(ip):
            raise SystemExit("ungueltig: " + p)
        lines.append(f"host-record={n},{ip}")
    # keine Weiterleitung: alles ausser den Dienstnamen ist NXDOMAIN/REFUSED (ADR-0030 4, Ausgangsliste leer)
    lines += ["no-resolv", "no-hosts"]
    return "\n".join(lines)


def selftest():
    fails = 0

    def check(label, ok):
        nonlocal fails
        fails += not ok
        print(f"  {'ok  ' if ok else 'FAIL'} {label}")

    with tempfile.TemporaryDirectory() as d:
        elf = os.path.join(d, "elf")
        with open(elf, "wb") as f:
            f.write(b"\x7fELF-test")
        out = os.path.join(d, "layout")
        md = mkimage(elf, out)
        check("mkimage: Manifest-Digest", bool(DIGEST.match(md)))
        ok = True
        for b in os.listdir(os.path.join(out, "blobs", "sha256")):
            with open(os.path.join(out, "blobs", "sha256", b), "rb") as f:
                ok = ok and hashlib.sha256(f.read()).hexdigest() == b
        check("mkimage: Blobs tragen ihren Digest als Namen", ok)
        check("layout2tags: Digest = Manifest", layout2tags(out, "spike/app") == md)
        with open(os.path.join(out, "tags.json")) as f:
            check("layout2tags: tags.json", json.load(f) == {"spike/app": {"latest": md}})
        with open(os.path.join(out, "blobs", "sha256", md[7:])) as f:
            man = json.load(f)
        with tarfile.open(os.path.join(out, "blobs", "sha256", man["layers"][0]["digest"][7:])) as t:
            m = t.getmember("pause")
            check("Schicht: /pause mit 0755", m.mode == 0o755 and m.isfile())
    txt = dnsmasq(["db=10.0.0.10", "redis=10.0.0.11"])
    check("dnsmasq: host-record je Dienst", "host-record=db,10.0.0.10" in txt and "host-record=redis,10.0.0.11" in txt)
    check("dnsmasq: keine Weiterleitung", "no-resolv" in txt and "server=" not in txt)
    try:
        dnsmasq(["db;x=1.2.3.4"])
        check("dnsmasq: ungueltiger Name abgelehnt", False)
    except SystemExit:
        check("dnsmasq: ungueltiger Name abgelehnt", True)
    print("Selbsttest compose_spike:", "FEHLER" if fails else "gruen")
    return 1 if fails else 0


def main():
    a = sys.argv[1:]
    if a == ["selftest"]:
        sys.exit(selftest())
    if len(a) == 3 and a[0] == "mkimage":
        print(mkimage(a[1], a[2]))
    elif len(a) == 3 and a[0] == "layout2tags":
        print(layout2tags(a[1], a[2]))
    elif len(a) >= 2 and a[0] == "dnsmasq":
        print(dnsmasq(a[1:]))
    else:
        print(__doc__)
        sys.exit(2)


if __name__ == "__main__":
    main()
