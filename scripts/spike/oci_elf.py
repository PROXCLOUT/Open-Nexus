#!/usr/bin/env python3
"""OpenNexus OS - Spike-Helfer: winzige statische ELF-Programme ohne Compiler (BC-21, ADR-0028 Phase 0).

Jedes Programm ruft genau einen Syscall auf (i386 per `int 0x80`, x86_64 per `syscall`) und beendet sich mit dem
Fehlercode des Aufrufs. Abbildung des Exit-Codes: 0 = Aufruf erfolgreich (Rueckgabe >= 0), N = errno N (Rueckgabe -N):
  1 EPERM (z. B. Seccomp-Aktion errno 1)   2 ENOENT   13 EACCES   14 EFAULT (Aufruf erreichte den Kernel)
  22 EINVAL   38 ENOSYS   97 EAFNOSUPPORT.  Beim Ausfuehren selbst: 126/127 = Programm nicht startbar (kein 32-Bit-Kernel?).
Arten: getpid (Kontrolle: Programm laeuft, Ergebnis 0), enosys (Kontrolle: Syscall 9999 -> 38), unshare (CLONE_NEWUSER),
  mount (none -> /nonexistent-probe, tmpfs: 2 = Kernel erreicht, 1 = gesperrt), uring (io_uring_setup(0, NULL): 14 = Kernel
  erreicht), pause (blockiert; Einstieg der Images). Neu (Pruefung nach Phase 0, M2):
  socket je Familie AF_ALG (alg), AF_VSOCK (vsock), AF_RDS (rds), je ueber socketcall (Name <art>) UND ueber den direkten
  Aufruf 359 (Name <art>359; auf x64 ist beides socket 41): 97 ist allein nicht eindeutig (auch "Familie nicht vorhanden"),
  mit V0 vergleichen; clone/clone3 (CLONE_NEWUSER bzw. leere Struktur: 22 = Kernel erreicht, 38 = gesperrt),
  umount (i386 22, altes Gegenstueck zu umount2; "/" ist Wurzel des Mount-Namespaces: 1 = ohne Capability/gesperrt,
  16 EBUSY = Kernel hat die Pruefung der Capability bestanden, haengt aber nichts aus) und umount2 (i386 52, x64 166).
  Lauf 3 (2026-12-13): euid (nur x64) endet mit dem Exit-Code geteuid() mod 256 (setuid-Messung in oci-hostile-images.sh).

  python3 oci_elf.py gen DIR      alle Programme <arch>-<art> nach DIR schreiben
  python3 oci_elf.py selftest     erzeugen, Header pruefen, lokal ausfuehren (ohne root)
"""
import os, struct, subprocess, sys, tempfile

BASE = {"i386": 0x08048000, "x64": 0x00400000}
NEWUSER = 0x10000000
# art -> {arch: (syscall-nr, args)}; bytes-Argumente werden als Zeiger auf Daten im Programm uebergeben
KINDS = {
    "getpid": {"i386": (20, []), "x64": (39, [])},
    "enosys": {"i386": (9999, []), "x64": (9999, [])},
    "unshare": {"i386": (310, [NEWUSER]), "x64": (272, [NEWUSER])},
    "mount": {"i386": (21, [b"none\0", b"/nonexistent-probe\0", b"tmpfs\0"]),
              "x64": (165, [b"none\0", b"/nonexistent-probe\0", b"tmpfs\0"])},
    "uring": {"i386": (425, [0, 0]), "x64": (425, [0, 0])},
    # i386: socketcall(1 = SYS_SOCKET, Zeiger auf {Familie, Typ, 0}) UND der direkte Aufruf 359 (seit Kernel 4.3, BC-30);
    # x64: socket (41) in beiden Namen. Typen: ALG SOCK_SEQPACKET (5), VSOCK SOCK_STREAM (1), RDS SOCK_SEQPACKET (5)
    "alg": {"i386": (102, [1, struct.pack("<III", 38, 5, 0)]), "x64": (41, [38, 5, 0])},
    "alg359": {"i386": (359, [38, 5, 0]), "x64": (41, [38, 5, 0])},
    "vsock": {"i386": (102, [1, struct.pack("<III", 40, 1, 0)]), "x64": (41, [40, 1, 0])},
    "vsock359": {"i386": (359, [40, 1, 0]), "x64": (41, [40, 1, 0])},
    "rds": {"i386": (102, [1, struct.pack("<III", 21, 5, 0)]), "x64": (41, [21, 5, 0])},
    "rds359": {"i386": (359, [21, 5, 0]), "x64": (41, [21, 5, 0])},
    # clone(CLONE_NEWUSER | SIGCHLD, 0, ...): 1 = gesperrt; 0 = ging durch (Kind und Eltern beenden sich beide mit 0)
    "clone": {"i386": (120, [NEWUSER | 17]), "x64": (56, [NEWUSER | 17])},
    # clone3(NULL, 0): 22 EINVAL = Kernel erreicht, 38 = gesperrt (Soll unter V7)
    "clone3": {"i386": (435, [0, 0]), "x64": (435, [0, 0])},
    "umount": {"i386": (22, [b"/\0"]), "x64": (166, [b"/\0", 0])},
    "umount2": {"i386": (52, [b"/\0", 0]), "x64": (166, [b"/\0", 0])},
    "pause": {"x64": (34, [])},
    # Lauf 3 (2026-12-13): geteuid, Exit-Code = euid mod 256 (root 0, uid 1000 -> 232); Inhalt von /usr/bin/suid im Fall setuid
    "euid": {"x64": (107, [])},
}
# mov <Argumentregister>, imm32 und xor-Nullung, in Argumentreihenfolge (i386: ebx ecx edx esi edi; x64: rdi rsi rdx)
MOV = {"i386": [0xBB, 0xB9, 0xBA, 0xBE, 0xBF], "x64": [0xBF, 0xBE, 0xBA]}
ZERO = {"i386": [b"\x31\xdb", b"\x31\xc9", b"\x31\xd2", b"\x31\xf6", b"\x31\xff"],
        "x64": [b"\x31\xff", b"\x31\xf6", b"\x31\xd2", b"\x45\x31\xd2", b"\x45\x31\xc0"]}  # r10, r8: nur genullt
# Ergebnis in eax/rax -> Exit-Code (errno oder 0): ebx = (r >> 31) & -r; dann exit-Syscall
TAIL = {"i386": bytes.fromhex("89c3 c1fb1f f7d8 21c3 b801000000 cd80"),
        "x64": bytes.fromhex("4889c7 48c1ff3f 48f7d8 4821c7 b83c000000 0f05")}
# euid: Rueckgabe unveraendert als Exit-Code (mov edi,eax; mov eax,60; syscall) statt der errno-Abbildung
TAIL_RAW = {"x64": bytes.fromhex("89c7 b83c000000 0f05")}
SYSCALL = {"i386": b"\xcd\x80", "x64": b"\x0f\x05"}


def build(arch, kind):
    nr, args = KINDS[kind][arch]
    hdr = 84 if arch == "i386" else 120
    ptr = BASE[arch] + hdr
    data = b"".join(a for a in args if isinstance(a, bytes))
    code = b"\xb8" + struct.pack("<I", nr)
    for i in range(5):
        if i >= len(args):
            code += ZERO[arch][i]
            continue
        a = args[i]
        if isinstance(a, bytes):
            a, ptr = ptr, ptr + len(a)
        code += bytes([MOV[arch][i]]) + struct.pack("<I", a)
    code += SYSCALL[arch] + (TAIL_RAW if kind == "euid" else TAIL)[arch]
    size = hdr + len(data) + len(code)
    entry = BASE[arch] + hdr + len(data)
    if arch == "i386":
        eh = b"\x7fELF\x01\x01\x01" + b"\0" * 9 + struct.pack("<HHIIIIIHHHHHH", 2, 3, 1, entry, 52, 0, 0, 52, 32, 1, 0, 0, 0)
        ph = struct.pack("<IIIIIIII", 1, 0, BASE[arch], BASE[arch], size, size, 5, 0x1000)
    else:
        eh = b"\x7fELF\x02\x01\x01" + b"\0" * 9 + struct.pack("<HHIQQQIHHHHHH", 2, 62, 1, entry, 64, 0, 0, 64, 56, 1, 0, 0, 0)
        ph = struct.pack("<IIQQQQQQ", 1, 5, 0, BASE[arch], BASE[arch], size, size, 0x1000)
    return eh + ph + data + code


def gen(directory):
    os.makedirs(directory, exist_ok=True)
    for kind, per_arch in KINDS.items():
        for arch in per_arch:
            path = os.path.join(directory, f"{arch}-{kind}")
            with open(path, "wb") as f:
                f.write(build(arch, kind))
            os.chmod(path, 0o755)


def selftest():
    fails = 0

    def check(label, ok, extra=""):
        nonlocal fails
        fails += not ok
        print(f"  {'ok  ' if ok else 'FAIL'} {label} {extra}")

    sock = [0, 97, 1, 22, 93, 94]  # 93/94: Typ/Protokoll nicht unterstuetzt (Familie vorhanden, Aufruf erreichte den Kernel)
    allowed = {"getpid": [0], "enosys": [38], "uring": [14, 1, 38], "mount": [2, 1, 13, 38],
               "unshare": [0, 1, 22, 38], "clone": [0, 1, 22, 38], "clone3": [22, 1, 38, 14],
               "umount": [1, 16, 22], "umount2": [1, 16, 22], "euid": [os.geteuid() & 255]}
    for k in ("alg", "alg359", "vsock", "vsock359", "rds", "rds359"):
        allowed[k] = sock
    for arch, mach, cls in (("i386", 3, 1), ("x64", 62, 2)):
        b = build(arch, "getpid")
        check(f"{arch}: ELF-Kopf", b[:4] == b"\x7fELF" and b[4] == cls and struct.unpack_from("<H", b, 18)[0] == mach)
    with tempfile.TemporaryDirectory() as d:
        gen(d)
        for name in sorted(os.listdir(d)):
            arch, kind = name.split("-", 1)
            if kind == "pause":
                continue
            try:
                rc = subprocess.run([os.path.join(d, name)], timeout=10).returncode
            except OSError as e:
                check(f"{name}: startbar", arch == "i386", f"(32-Bit hier nicht ausfuehrbar, uebersprungen: {e})")
                continue
            check(f"{name}: Exit-Code {rc}", rc in allowed[kind], f"(erlaubt {allowed[kind]})")
    print("ELF-Selbsttest:", "FEHLER" if fails else "gruen")
    return 1 if fails else 0


if __name__ == "__main__":
    if len(sys.argv) == 3 and sys.argv[1] == "gen":
        gen(sys.argv[2])
    elif len(sys.argv) == 2 and sys.argv[1] == "selftest":
        sys.exit(selftest())
    else:
        sys.exit(__doc__)
