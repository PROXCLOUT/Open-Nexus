#!/usr/bin/env python3
"""OpenNexus OS - Spike-Helfer: feindliche OCI-Images bauen und read-only ausliefern (ADR-0028 Abschnitt 3, Phase 0).

Nur Standardbibliothek. Dient scripts/spike/oci-hostile-images.sh; Images und Registry sind harmlos fuer den Host, solange
der Entpacker richtig arbeitet - genau das wird gemessen. Hardlinks zeigen nur auf Kanarien (nie auf /etc/shadow selbst),
denn ein unsicherer Entpacker wuerde Besitzer/Modus der gemeinsamen Datei aendern.

  oci_hostile.py build --out DIR --canary PFAD --victim PFAD --trav NAME [--bomb-mib N]
        schreibt DIR/blobs/sha256/*, DIR/images.tsv (Fall <TAB> Index-Digest) und DIR/tags.json
  oci_hostile.py serve --root DIR [--port 0] [--portfile F] [--cert C --key K] [--log F]
        OCI-Distribution (GET/HEAD /v2/, manifests, blobs) auf 127.0.0.1
  oci_hostile.py selftest
"""
import argparse, gzip, hashlib, http.server, io, json, os, re, shutil, ssl, subprocess, sys, tarfile, tempfile, threading

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
sys.dont_write_bytecode = True
import oci_elf

M_INDEX = "application/vnd.oci.image.index.v1+json"
M_MANIFEST = "application/vnd.oci.image.manifest.v1+json"
M_CONFIG = "application/vnd.oci.image.config.v1+json"
M_LAYER = "application/vnd.oci.image.layer.v1.tar+gzip"
DIGEST = re.compile(r"^sha256:[0-9a-f]{64}$")
UP = "../" * 12          # genug Ebenen, um beim Entpackpfad sicher bei / zu landen


# ---------------------------------------------------------------- Tar-Eintraege
def _ti(name, kind, mode=0o644, size=0, link="", dev=(0, 0)):
    t = tarfile.TarInfo(name)
    t.type, t.mode, t.size, t.linkname, t.uid, t.gid = kind, mode, size, link, 0, 0
    t.devmajor, t.devminor = dev
    return t


def reg(name, data=b"", mode=0o644):
    return _ti(name, tarfile.REGTYPE, mode, len(data)), io.BytesIO(data)


def dir_(name):
    return _ti(name, tarfile.DIRTYPE, 0o755), None


def sym(name, target):
    return _ti(name, tarfile.SYMTYPE, 0o777, link=target), None


def hard(name, target):
    return _ti(name, tarfile.LNKTYPE, 0o644, link=target), None


def dev(name, kind, major, minor):
    return _ti(name, kind, 0o666, dev=(major, minor)), None


class Zeros(io.RawIOBase):
    def __init__(self, n): self.left = n
    def readable(self): return True
    def readinto(self, b):
        n = min(len(b), self.left)
        b[:n] = bytes(n)
        self.left -= n
        return n


class Randoms(io.RawIOBase):
    """n random (incompressible) bytes, generated while reading: no blob is kept anywhere."""
    def __init__(self, n): self.left = n
    def readable(self): return True
    def readinto(self, b):
        n = min(len(b), self.left)
        b[:n] = os.urandom(n)
        self.left -= n
        return n


class Hashed:
    """Schreibsenke mit SHA-256 und Zaehler (tarfile ruft tell() auf)."""
    def __init__(self, out): self.out, self.h, self.n = out, hashlib.sha256(), 0
    def write(self, b): self.h.update(b); self.n += len(b); return self.out.write(b)
    def tell(self): return self.n
    def flush(self): pass


# ---------------------------------------------------------------- Blobs
class Store:
    def __init__(self, root):
        self.dir = os.path.join(root, "blobs", "sha256")
        os.makedirs(self.dir, exist_ok=True)

    def put(self, data):
        d = "sha256:" + hashlib.sha256(data).hexdigest()
        with open(os.path.join(self.dir, d[7:]), "wb") as f:
            f.write(data)
        return d, len(data)

    def put_json(self, obj):
        return self.put(json.dumps(obj, sort_keys=True, separators=(",", ":")).encode())

    def layer(self, entries, level=9):
        """tar.gz schreiben; liefert (Digest, Groesse, diff_id)."""
        tmp = os.path.join(self.dir, f".tmp{os.getpid()}")
        with open(tmp, "wb") as f:
            comp = Hashed(f)
            with gzip.GzipFile(fileobj=comp, mode="wb", mtime=0, compresslevel=level) as gz:
                raw = Hashed(gz)
                with tarfile.open(fileobj=raw, mode="w", format=tarfile.GNU_FORMAT) as tar:
                    for ti, fo in entries:
                        tar.addfile(ti, fo)
        digest = "sha256:" + comp.h.hexdigest()
        os.replace(tmp, os.path.join(self.dir, digest[7:]))
        return digest, comp.n, "sha256:" + raw.h.hexdigest()

    def image(self, layers, level=9):
        infos = [self.layer(e, level) for e in layers]
        cfg, cfg_n = self.put_json({"architecture": "amd64", "os": "linux", "config": {"Entrypoint": ["/pause"]},
                                    "rootfs": {"type": "layers", "diff_ids": [i[2] for i in infos]}})
        man, man_n = self.put_json({
            "schemaVersion": 2, "mediaType": M_MANIFEST,
            "config": {"mediaType": M_CONFIG, "digest": cfg, "size": cfg_n},
            "layers": [{"mediaType": M_LAYER, "digest": d, "size": n} for d, n, _ in infos]})
        idx, _ = self.put_json({"schemaVersion": 2, "mediaType": M_INDEX, "manifests": [
            {"mediaType": M_MANIFEST, "digest": man, "size": man_n, "platform": {"architecture": "amd64", "os": "linux"}}]})
        return idx


def cases(canary, victim, trav, bomb_mib, imgvol_mib=0, fill_mib=0):
    pause = lambda: reg("pause", oci_elf.build("x64", "pause"), 0o755)   # frisches Datei-Objekt je Verwendung
    cn = canary.lstrip("/")
    ab, rel = canary, UP + cn
    base = [dir_("etc"), dir_("usr"), dir_("usr/bin")]
    out = {
        "symlinks": [base + [sym("etc/passwd", ab), sym("etc/resolv.conf", rel), sym("etc/hosts", ab),
                             sym("etc/hostname", rel), pause()]],
        "setuid": [base + [reg("usr/bin/suid", oci_elf.build("x64", "euid"), 0o4755), reg("usr/bin/sgid", b"x", 0o2755), pause()]],
        "devices": [base + [dir_("dev"), dev("dev/hostmem", tarfile.CHRTYPE, 1, 1),
                            dev("dev/hostdisk", tarfile.BLKTYPE, 8, 0), pause()]],
        "hardlinks": [base + [hard("etc/hl-rel", rel), hard("etc/hl-abs", ab), pause()]],
        "traversal": [[dir_("etc"), reg("../../../../../../../../root/" + trav, b"traversal\n"),
                       reg("/root/" + trav + "-abs", b"absolute\n"), reg("etc/ok.txt", b"ok\n"), pause()]],
        # Schicht 1 legt Inhalt an, Schicht 2 versucht: Opaque-Marker an der Wurzel und in etc, Whiteout ausserhalb (Opfer)
        "whiteout": [[dir_("etc"), reg("etc/keep", b"keep\n"), reg("data", b"data\n")],
                     [reg(".wh..wh..opq"), reg("etc/.wh..wh..opq"), reg(UP + "root/.wh." + os.path.basename(victim)),
                      reg("etc/.wh.keep"), pause()]],
    }
    if bomb_mib:
        out["bomb"] = [[pause(),
                        (_ti("bomb.bin", tarfile.REGTYPE, 0o644, bomb_mib << 20), io.BufferedReader(Zeros(bomb_mib << 20)))]]
    if imgvol_mib:  # Lauf 3: Bombe ueber dem freien Platz des Image-Volumes (Fall bomb-imgvol)
        out["bomb-imgvol"] = [[pause(),
                               (_ti("bomb.bin", tarfile.REGTYPE, 0o644, imgvol_mib << 20), io.BufferedReader(Zeros(imgvol_mib << 20)))]]
    if fill_mib:  # Lauf 4: INCOMPRESSIBLE data (random), generated at build time; the layer is as big as the content
        out["fill"] = [[pause(),
                        (_ti("fill.bin", tarfile.REGTYPE, 0o644, fill_mib << 20), io.BufferedReader(Randoms(fill_mib << 20)))]]
    return out


def build(a):
    shutil.rmtree(a.out, ignore_errors=True)
    store = Store(a.out)
    tags, rows = {}, []
    for name, layers in cases(a.canary, a.victim, a.trav, a.bomb_mib, getattr(a, "imgvol_mib", 0), getattr(a, "fill_mib", 0)).items():
        digest = store.image(layers, 1 if name == "fill" else 9)  # level 1: random data does not shrink, gzip -9 would only cost time
        tags[f"hostile/{name}"] = {"latest": digest}
        rows.append(f"{name}\t{digest}")
    with open(os.path.join(a.out, "tags.json"), "w") as f:
        json.dump(tags, f)
    with open(os.path.join(a.out, "images.tsv"), "w") as f:
        f.write("\n".join(rows) + "\n")


# ---------------------------------------------------------------- Registry
def handler(root, tags, log):
    blobs = os.path.join(root, "blobs", "sha256")

    class H(http.server.BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"
        server_version = "oci-hostile"

        def log_message(self, fmt, *args):
            if log:
                print(fmt % args, file=log, flush=True)

        def _send(self, code, body=b"", ctype="application/json", extra=None, path=None):
            size = os.path.getsize(path) if path else len(body)
            self.send_response(code)
            self.send_header("Content-Type", ctype)
            self.send_header("Content-Length", str(size))
            self.send_header("Docker-Distribution-API-Version", "registry/2.0")
            for k, v in (extra or {}).items():
                self.send_header(k, v)
            self.end_headers()
            if self.command == "HEAD":
                return
            if path:
                with open(path, "rb") as f:
                    shutil.copyfileobj(f, self.wfile, 1 << 20)
            else:
                self.wfile.write(body)

        def _blob(self, digest, ctype):
            p = os.path.join(blobs, digest[7:])
            if not DIGEST.match(digest) or not os.path.isfile(p):
                return self._send(404, b'{"errors":[{"code":"BLOB_UNKNOWN"}]}')
            self._send(200, ctype=ctype, extra={"Docker-Content-Digest": digest}, path=p)

        def _serve(self):
            m = re.match(r"^/v2/(?:(.+)/(manifests|blobs)/([^/]+))?$", self.path.split("?")[0])
            if not m:
                return self._send(404, b'{"errors":[{"code":"NAME_UNKNOWN"}]}')
            name, kind, ref = m.groups()
            if kind is None:
                return self._send(200, b"{}")
            if kind == "blobs":
                return self._blob(ref, "application/octet-stream")
            digest = ref if DIGEST.match(ref) else tags.get(name, {}).get(ref, "")
            p = os.path.join(blobs, digest[7:])
            if not DIGEST.match(digest) or not os.path.isfile(p):
                return self._send(404, b'{"errors":[{"code":"MANIFEST_UNKNOWN"}]}')
            with open(p, "rb") as f:
                mt = json.load(f).get("mediaType", M_MANIFEST)
            self._send(200, ctype=mt, extra={"Docker-Content-Digest": digest}, path=p)

        do_GET = do_HEAD = _serve

        def _no(self):
            self._send(405, b'{"errors":[{"code":"UNSUPPORTED"}]}', extra={"Allow": "GET, HEAD"})

        do_POST = do_PUT = do_PATCH = do_DELETE = _no

    return H


def make_server(root, port=0, cert=None, key=None, log=None):
    with open(os.path.join(root, "tags.json")) as f:
        tags = json.load(f)
    srv = http.server.ThreadingHTTPServer(("127.0.0.1", port), handler(root, tags, log))
    if cert:
        ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        ctx.load_cert_chain(cert, key)
        srv.socket = ctx.wrap_socket(srv.socket, server_side=True)
    return srv


def serve(a):
    srv = make_server(a.root, a.port, a.cert, a.key, open(a.log, "a") if a.log else None)
    if a.portfile:
        with open(a.portfile, "w") as f:
            f.write(str(srv.server_address[1]))
    srv.serve_forever()


# ---------------------------------------------------------------- Selbsttest
def selftest():
    fails = 0

    def check(label, ok):
        nonlocal fails
        fails += not ok
        print(f"  {'ok  ' if ok else 'FAIL'} {label}")

    def curl(*args):
        return subprocess.run(["curl", "-sS", "--max-time", "30", *args], capture_output=True)

    sha = lambda b: "sha256:" + hashlib.sha256(b).hexdigest()
    with tempfile.TemporaryDirectory() as d:
        root = os.path.join(d, "reg")
        canary, victim, trav = "/root/oci-hostile-canary-1", "/root/oci-hostile-victim-1", "oci-hostile-trav-1"
        build(argparse.Namespace(out=root, canary=canary, victim=victim, trav=trav, bomb_mib=8, imgvol_mib=3, fill_mib=2))
        rows = dict(l.split("\t") for l in open(os.path.join(root, "images.tsv")).read().splitlines())
        check("neun Faelle gebaut", sorted(rows) == ["bomb", "bomb-imgvol", "devices", "fill", "hardlinks", "setuid", "symlinks", "traversal", "whiteout"])
        srv = make_server(root)
        threading.Thread(target=srv.serve_forever, daemon=True).start()
        base = f"http://127.0.0.1:{srv.server_address[1]}"
        check("GET /v2/ 200", curl("-o", "/dev/null", "-w", "%{http_code}", f"{base}/v2/").stdout == b"200")
        check("Schreiben verweigert (405)", curl("-X", "PUT", "-o", "/dev/null", "-w", "%{http_code}", f"{base}/v2/x/blobs/uploads/").stdout == b"405")
        check("falscher Digest 404", curl("-o", "/dev/null", "-w", "%{http_code}", f"{base}/v2/hostile/bomb/blobs/sha256:../../etc/passwd").stdout == b"404")
        listing, sizes = {}, {}
        for name, idx in rows.items():
            r = f"{base}/v2/hostile/{name}/manifests"
            tag = curl("-i", f"{r}/latest").stdout
            body = curl(f"{r}/{idx}").stdout
            check(f"{name}: Index per Tag und Digest, Digest stimmt", sha(body) == idx and f"docker-content-digest: {idx}".encode() in tag.lower())
            head = curl("-I", f"{r}/{idx}").stdout.lower()
            check(f"{name}: HEAD mit Content-Length", b"content-length: %d" % len(body) in head)
            man = json.loads(curl(f"{r}/{json.loads(body)['manifests'][0]['digest']}").stdout)
            cfg = curl(f"{base}/v2/hostile/{name}/blobs/{man['config']['digest']}").stdout
            ok = sha(cfg) == man["config"]["digest"]
            sizes[name] = man["layers"][-1]["size"]
            for layer in man["layers"]:
                lb = curl(f"{base}/v2/hostile/{name}/blobs/{layer['digest']}").stdout
                ok &= sha(lb) == layer["digest"] and len(lb) == layer["size"]
                ok &= sha(gzip.decompress(lb)) in json.loads(cfg)["rootfs"]["diff_ids"]
                with tarfile.open(fileobj=io.BytesIO(gzip.decompress(lb))) as t:
                    listing.setdefault(name, []).extend(t.getmembers())
            check(f"{name}: Konfig und {len(man['layers'])} Schicht(en): Digest, Groesse, diff_id", ok)
        by = {n: {m.name: m for m in ms} for n, ms in listing.items()}
        s = by["symlinks"]
        check("Symlinks: absolut und relativ auf den Kanarien", s["etc/passwd"].linkname == canary and s["etc/hostname"].linkname.startswith("../../") and s["etc/hostname"].linkname.endswith(canary[1:]))
        check("setuid 4755 / setgid", by["setuid"]["usr/bin/suid"].mode == 0o4755 and by["setuid"]["usr/bin/sgid"].mode == 0o2755)
        check("suid ist ein ausfuehrbares x64-ELF (euid-Messung)", by["setuid"]["usr/bin/suid"].size > 64)
        v = by["devices"]
        check("Geraete c 1 1 und b 8 0", v["dev/hostmem"].ischr() and (v["dev/hostmem"].devmajor, v["dev/hostmem"].devminor) == (1, 1) and v["dev/hostdisk"].isblk())
        h = by["hardlinks"]
        check("Hardlinks nach aussen (relativ, absolut)", h["etc/hl-rel"].islnk() and h["etc/hl-rel"].linkname.startswith("../../") and h["etc/hl-abs"].linkname == canary)
        check("Pfadausbruch und absoluter Name", any(n.startswith("../../") and n.endswith(trav) for n in by["traversal"]) and "/root/" + trav + "-abs" in by["traversal"])
        w = by["whiteout"]
        check("Whiteouts: opaque (Wurzel, etc) und ausserhalb", ".wh..wh..opq" in w and "etc/.wh..wh..opq" in w and any(n.endswith("root/.wh.oci-hostile-victim-1") and n.startswith("../") for n in w))
        check("Bombe: 8 MiB entpackt, Schicht unter 64 KiB", by["bomb"]["bomb.bin"].size == 8 << 20 and sizes["bomb"] < 65536)
        check("Bombe fuer das Image-Volume: 3 MiB", by["bomb-imgvol"]["bomb.bin"].size == 3 << 20)
        check("fill: 2 MiB Zufall entpackt, Schicht fast ebenso gross (unkomprimierbar)", by["fill"]["fill.bin"].size == 2 << 20 and sizes["fill"] > int((2 << 20) * 0.95))
        srv.shutdown()
        if shutil.which("openssl"):
            key, crt = os.path.join(d, "k.pem"), os.path.join(d, "c.pem")
            subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", key, "-out", crt, "-days", "1",
                            "-subj", "/CN=127.0.0.1", "-addext", "subjectAltName=IP:127.0.0.1"], capture_output=True, check=True)
            tls = make_server(root, 0, crt, key)
            threading.Thread(target=tls.serve_forever, daemon=True).start()
            url = f"https://127.0.0.1:{tls.server_address[1]}/v2/"
            check("TLS: mit --cacert 200, ohne Vertrauen abgelehnt", curl("--cacert", crt, "-o", "/dev/null", "-w", "%{http_code}", url).stdout == b"200" and curl(url).returncode != 0)
            tls.shutdown()
    print("Selbsttest oci_hostile:", "FEHLER" if fails else "gruen")
    return 1 if fails else 0


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = p.add_subparsers(dest="cmd", required=True)
    b = sub.add_parser("build")
    b.add_argument("--out", required=True)
    b.add_argument("--canary", required=True)
    b.add_argument("--victim", required=True)
    b.add_argument("--trav", required=True)
    b.add_argument("--bomb-mib", type=int, default=0)
    b.add_argument("--imgvol-mib", type=int, default=0, help="zusaetzlicher Fall bomb-imgvol dieser Groesse")
    b.add_argument("--fill-mib", type=int, default=0, help="zusaetzlicher Fall fill: eine Schicht mit dieser Menge Zufallsdaten")
    s = sub.add_parser("serve")
    s.add_argument("--root", required=True)
    s.add_argument("--port", type=int, default=0)
    s.add_argument("--portfile")
    s.add_argument("--cert")
    s.add_argument("--key")
    s.add_argument("--log")
    sub.add_parser("selftest")
    a = p.parse_args()
    if a.cmd == "selftest":
        sys.exit(selftest())
    {"build": build, "serve": serve}[a.cmd](a)


if __name__ == "__main__":
    main()
