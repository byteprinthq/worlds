# Archives for tests/link.php, made beside tests/link-server.py from the samples of tests/worlds.py: put worlds.py in /tmp/w and the samples in /tmp/samples.
import io, os, random, stat, sys, tarfile, zipfile
from pathlib import Path
sys.path.insert(0, "/tmp/w"); os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
src = Path("/tmp/samples/world")
out = Path("/tmp/files"); out.mkdir(exist_ok=True)
files = sorted(p for p in src.rglob("*") if p.is_file())
def zipped(name, prefixes=("Island/",), extra=(), level=zipfile.ZIP_DEFLATED, skip=()):
    with zipfile.ZipFile(out / name, "w", level) as z:
        for pre in prefixes:
            for f in files:
                rel = f.relative_to(src).as_posix()
                if rel not in skip:
                    z.write(f, pre + rel)
        for n, data in extra:
            z.writestr(n, data)
zipped("one.zip")
zipped("two.zip", ("Alpha/", "Beta/", "old/Alpha/"))
with tarfile.open(out / "one.tar.gz", "w:gz") as t:
    t.add(src, "Island")
zipped("nolevel.zip", skip=("level.dat",))
zipped("upper.zip", skip=("level.dat",), extra=[("Island/LEVEL.DAT", (src / "level.dat").read_bytes())])
zipped("escape.zip", extra=[("../../escaped.txt", "out")])
zipped("escape2.zip", extra=[("Island/..\\..\\escaped.txt", "out")])
zipped("absolute.zip", extra=[("/etc/escaped.txt", "out")])
with zipfile.ZipFile(out / "link.zip", "w") as z:
    for f in files: z.write(f, "Island/" + f.relative_to(src).as_posix())
    i = zipfile.ZipInfo("Island/evil"); i.create_system = 3; i.external_attr = (stat.S_IFLNK | 0o777) << 16; z.writestr(i, "/etc/passwd")
with tarfile.open(out / "link.tar.gz", "w:gz") as t:
    t.add(src, "Island"); i = tarfile.TarInfo("Island/evil"); i.type = tarfile.SYMTYPE; i.linkname = "/etc/passwd"; t.addfile(i)
zipped("program.zip", extra=[("Island/run.sh", "echo")])
with zipfile.ZipFile(out / "bomb.zip", "w", zipfile.ZIP_DEFLATED) as z:
    z.write(src / "level.dat", "Island/level.dat"); z.write(next(p for p in files if p.suffix == ".mca"), "Island/region/r.0.0.mca")
    for n in range(6):
        with z.open(f"Island/region/r.{n+1}.0.mca", "w", force_zip64=False) as h:
            for _ in range(1800): h.write(bytes(1_000_000))
with zipfile.ZipFile(out / "thousands.zip", "w") as z:
    z.write(src / "level.dat", "Island/level.dat")
    for n in range(200_001): z.writestr(f"Island/data/{n}.txt", "")
with zipfile.ZipFile(out / "packs.zip", "w") as z:
    z.writestr("datapacks/x/pack.mcmeta", "{}"); z.write(next(p for p in files if p.suffix == ".mca"), "region/r.0.0.mca")
(out / "page.zip").write_bytes(b"<!DOCTYPE html><html>not an archive</html>")
(out / "rar.zip").write_bytes(b"Rar!\x1a\x07\x00" + bytes(100))
(out / "cut.zip").write_bytes((out / "one.zip").read_bytes()[:-500])
# Large and unsqueezable, for progress and cancelling: 150 MB
with zipfile.ZipFile(out / "large.zip", "w", zipfile.ZIP_STORED) as z:
    for f in files: z.write(f, "Big/" + f.relative_to(src).as_posix())
    rnd = random.Random(1)
    with z.open("Big/region/r.9.9.mca", "w") as h:
        for _ in range(150): h.write(rnd.randbytes(1_000_000))
for f in sorted(out.iterdir()): print(f.name, f.stat().st_size)
