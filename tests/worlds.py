"""Writes small but real worlds for the tests: level.dat, region files with chunks, players. Three layouts of Java and the head of Bedrock.
Usage: python worlds.py <folder> writes the sample worlds. server.py uses the same functions."""
import gzip, io, math, random, struct, sys, time, uuid, zipfile, zlib
from pathlib import Path


class Tag:
    def __init__(self, kind, value):
        self.kind, self.value = kind, value


def byte(x): return Tag(1, int(x))
def short(x): return Tag(2, x)
def integer(x): return Tag(3, x)
def long(x): return Tag(4, x)
def real(x): return Tag(5, x)
def double(x): return Tag(6, x)
def text(x): return Tag(8, x)
def many(kind, items): return Tag(9, (kind, items))
def group(**items): return Tag(10, items)
def named(items): return Tag(10, items)
def ints(items): return Tag(11, items)
def longs(items): return Tag(12, items)


def body(tag, end=">"):
    k, v = tag.kind, tag.value
    if k in (1, 2, 3, 4, 5, 6):
        return struct.pack(end + " bhiqfd"[k], v)
    if k == 8:
        raw = v.encode()
        return struct.pack(end + "H", len(raw)) + raw
    if k == 9:
        return struct.pack(end + "bi", v[0], len(v[1])) + b"".join(body(one, end) for one in v[1])
    if k == 10:
        return b"".join(struct.pack(end + "bH", one.kind, len(name.encode())) + name.encode() + body(one, end) for name, one in v.items()) + b"\0"
    if k == 11:
        return struct.pack(f"{end}i{len(v)}i", len(v), *v)
    if k == 12:
        return struct.pack(f"{end}i{len(v)}Q", len(v), *[one & (2**64 - 1) for one in v])
    raise ValueError(k)


def nbt(root, end=">"):
    return struct.pack(end + "bH", 10, 0) + body(root, end)


def put(path, data):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(data)


def pack_bits(values, bits):
    each, out = 64 // bits, []
    for start in range(0, len(values), each):
        word = 0
        for n, value in enumerate(values[start:start + each]):
            word |= value << (n * bits)
        out.append(word)
    return out


def ground(x, z, seed):
    """Height and upmost block of a column: hills, a lake, a beach, snow on top."""
    high = 66 + 14 * math.sin((x + seed % 97) / 61) + 12 * math.cos((z - seed % 53) / 47) + 5 * math.sin((x + z) / 23)
    high = int(high)
    if high < 62:
        return 62, "minecraft:water"
    if high < 65:
        return high, "minecraft:sand"
    if high > 86:
        return high, "minecraft:snow_block"
    if high > 80:
        return high, "minecraft:stone"
    if (x // 5 * 7 + z // 5 * 13 + seed) % 11 == 0:
        return high + 5, "minecraft:oak_leaves"
    return high, "minecraft:grass_block"


def chunk(cx, cz, seed, inhabited, data_version, top=None, trap=None):
    heights, tops = [], {}
    for z in range(16):
        for x in range(16):
            y, block = top or ground(cx * 16 + x, cz * 16 + z, seed)
            heights.append(y + 1 + 64)
            tops[(x, y, z)] = block
    sections = []
    for sy in range(-4, 20):
        inside = {k: v for k, v in tops.items() if k[1] >> 4 == sy}
        low = min(heights) - 65
        if not inside:
            name = "minecraft:stone" if sy * 16 + 15 < low else "minecraft:air"
            sections.append(group(Y=byte(sy), block_states=group(palette=many(10, [group(Name=text(name))])), biomes=group(palette=many(8, [text("minecraft:plains")]))))
            continue
        names = ["minecraft:air", "minecraft:stone", *sorted(set(inside.values()) - {"minecraft:stone"})]
        surface = [heights[n] - 65 for n in range(256)]
        cells = []
        for y in range(16):
            for z in range(16):
                for x in range(16):
                    here, high = sy * 16 + y, surface[z * 16 + x]
                    cells.append(names.index(tops[(x, high, z)]) if here == high else 1 if here < high else 0)
        palette = [group(Name=text(n), Properties=group(snowy=text("false"))) if n == "minecraft:grass_block" else group(Name=text(n)) for n in names]
        sections.append(group(biomes=group(palette=many(8, [text("minecraft:plains")])), block_states=group(data=longs(pack_bits(cells, max(4, (len(names) - 1).bit_length()))), palette=many(10, palette)), Y=byte(sy)))
    signs = [] if trap is None else [group(id=text("minecraft:sign"), InhabitedTime=long(trap))]
    return group(DataVersion=integer(data_version), xPos=integer(cx), yPos=integer(-4), zPos=integer(cz), Status=text("minecraft:full"), LastUpdate=long(1000),
                 InhabitedTime=long(inhabited), sections=many(10, sections), block_entities=many(10, signs),
                 Heightmaps=group(MOTION_BLOCKING=longs(pack_bits(heights, 9)), WORLD_SURFACE=longs(pack_bits(heights, 9))), structures=group(References=group(), starts=group()))


def region(path, rx, rz, seed, data_version, chunks=range(1024), inhabited=lambda n: 0, way=2, top=None, old=None, broken=(), trap=None):
    """A region file as the game writes it: two pages of places and times, then chunks in pages of 4096 bytes."""
    places, times, data, page = [0] * 1024, [0] * 1024, b"", 2
    for n in chunks:
        raw = nbt(chunk(rx * 32 + n % 32, rz * 32 + n // 32, seed, inhabited(n), data_version, top, trap))
        raw = {1: gzip.compress, 2: zlib.compress}.get(way, lambda x: x)(raw)
        if n in broken:
            raw = raw[:40] + bytes(40) + raw[80:]
        raw = struct.pack(">IB", len(raw) + 1, way) + raw
        pages = -(-len(raw) // 4096)
        places[n], times[n] = page << 8 | pages, int(time.time())
        data += raw.ljust(pages * 4096, b"\0")
        page += pages
    put(path, struct.pack(">1024I", *places) + struct.pack(">1024I", *times) + data)
    if old:
        import os
        os.utime(path, (time.time() - old * 86400,) * 2)


RULES_OLD = {"doDaylightCycle": "true", "doMobSpawning": "true", "keepInventory": "false", "mobGriefing": "true", "randomTickSpeed": "3", "spawnRadius": "10", "doWeatherCycle": "true", "playersSleepingPercentage": "100"}
RULES_NEW = {"minecraft:advance_time": byte(1), "minecraft:spawn_mobs": byte(1), "minecraft:keep_inventory": byte(0), "minecraft:mob_griefing": byte(1), "minecraft:random_tick_speed": integer(3), "minecraft:respawn_radius": integer(10), "minecraft:advance_weather": byte(1)}


def made(seed, flat=False, structures=True, new=False):
    kind = text("minecraft:flat" if flat else "minecraft:noise")
    return group(bonus_chest=byte(0), seed=long(seed), **{"generate_structures" if new else "generate_features": byte(structures)},
                 dimensions=named({"minecraft:overworld": group(type=text("minecraft:overworld"), generator=group(type=kind))}))


def level_old(name, version=("1.21.4", 4189), seed=1, mode=0, difficulty=2, hardcore=False, played=None, flat=False, fight=True, structures=True):
    """level.dat before 26.1: everything in one file."""
    data = dict(allowCommands=byte(0), DataVersion=integer(version[1]), DayTime=long(38000), Difficulty=byte(difficulty), DifficultyLocked=byte(0), GameRules=named({k: text(v) for k, v in RULES_OLD.items()}),
                GameType=integer(mode), hardcore=byte(hardcore), initialized=byte(1), LastPlayed=long(int((played or time.time()) * 1000)), LevelName=text(name), raining=byte(0), rainTime=integer(90000),
                SpawnX=integer(12), SpawnY=integer(71), SpawnZ=integer(-40), SpawnAngle=real(0.0), thundering=byte(0), thunderTime=integer(40000), clearWeatherTime=integer(0), Time=long(1240000), version=integer(19133),
                Version=group(Id=integer(version[1]), Name=text(version[0]), Series=text("main"), Snapshot=byte(0)), WanderingTraderSpawnChance=integer(25), WasModded=byte(1),
                WorldGenSettings=made(seed, flat, structures), BorderSize=double(59999968.0), ServerBrands=many(8, [text("Paper")]))
    if fight:
        data["DragonFight"] = group(DragonKilled=byte(1), PreviouslyKilled=byte(1), NeedsStateScanning=byte(0))
    return gzip.compress(nbt(group(Data=named(data))))


def world_new(folder, name, version=("26.4.1", 4920), seed=1, mode=0, difficulty="normal", hardcore=False, played=None, flat=False, structures=True):
    """The files of a world since 26.1, without region files."""
    data = dict(allowCommands=byte(0), DataVersion=integer(version[1]), difficulty_settings=group(difficulty=text(difficulty), hardcore=byte(hardcore), locked=byte(0)), GameType=integer(mode), initialized=byte(1),
                LastPlayed=long(int((played or time.time()) * 1000)), LevelName=text(name), spawn=group(dimension=text("minecraft:overworld"), pitch=real(0.0), yaw=real(0.0), pos=ints([12, 71, -40])), Time=long(1240000),
                version=integer(19133), Version=group(Id=integer(version[1]), Name=text(version[0]), Series=text("main"), Snapshot=byte(0)), WasModded=byte(1), ServerBrands=many(8, [text("Paper")]))
    put(folder / "level.dat", gzip.compress(nbt(group(Data=named(data)))))
    saved = lambda tag: gzip.compress(nbt(group(data=tag, DataVersion=integer(version[1]))))
    put(folder / "data/minecraft/game_rules.dat", saved(named(RULES_NEW)))
    put(folder / "data/minecraft/weather.dat", saved(group(clear_weather_time=integer(0), rain_time=integer(90000), raining=byte(0), thunder_time=integer(40000), thundering=byte(0))))
    put(folder / "data/minecraft/world_gen_settings.dat", saved(made(seed, flat, structures, True)))
    put(folder / "dimensions/minecraft/the_end/data/minecraft/ender_dragon_fight.dat", saved(group(dragon_killed=byte(1))))


def players(folder, new, count=3):
    for n in range(count):
        who = uuid.UUID(int=0x1234567890ABCDEF1234567890ABCDEF + n)
        put(folder / ("players/data" if new else "playerdata") / f"{who}.dat", gzip.compress(nbt(group(Health=real(20.0), XpLevel=integer(n)))))
        put(folder / ("players/stats" if new else "stats") / f"{who}.json", b'{"stats":{}}')
        put(folder / ("players/advancements" if new else "advancements") / f"{who}.json", b"{}")


def bedrock(folder, name, seed=7, played=None):
    raw = nbt(group(LevelName=text(name), RandomSeed=long(seed), GameType=integer(1), Difficulty=integer(1), LastPlayed=long(int(played or time.time())), IsHardcore=byte(0),
                    lastOpenedWithVersion=many(3, [integer(1), integer(26), integer(60), integer(5), integer(0)]), SpawnX=integer(0), SpawnY=integer(32767), SpawnZ=integer(0)), "<")
    put(folder / "level.dat", struct.pack("<II", 10, len(raw)) + raw)
    put(folder / "levelname.txt", name.encode())
    put(folder / "db/CURRENT", b"MANIFEST-000001\n")
    put(folder / "db/000005.ldb", bytes(120000))


def sample(root, small=True):
    """The worlds of the test server. Half of the far regions were never visited."""
    random.seed(4)
    some = [n for n in range(1024) if not small or (n % 32 < 12 and n // 32 < 12)]
    new, version = root / "world", ("26.4.1", 4920)
    world_new(new, "world", version, seed=-4172144997902289642, played=time.time() - 3600)
    players(new, True)
    over = new / "dimensions/minecraft/overworld"
    for rx in range(-2, 3):
        for rz in range(-2, 2):
            far = abs(rx) == 2
            visited = (lambda n: 0) if far else (lambda n: 40000 if n % 7 == 0 else 200)
            region(over / f"region/r.{rx}.{rz}.mca", rx, rz, 11, version[1], range(1024) if not small or not far else some, visited, old=200 if far else None)
            region(over / f"entities/r.{rx}.{rz}.mca", rx, rz, 11, version[1], [0])
            region(over / f"poi/r.{rx}.{rz}.mca", rx, rz, 11, version[1], [0])
    tickets = group(data=group(tickets=many(10, [group(type=text("minecraft:forced"), level=integer(31), ticks_left=long(0), chunk_pos=ints([70, 5]))])), DataVersion=integer(version[1]))
    put(over / "data/minecraft/chunk_tickets.dat", gzip.compress(nbt(tickets)))
    region(new / "dimensions/minecraft/the_nether/region/r.0.0.mca", 0, 0, 11, version[1], some, lambda n: 900, top=(100, "minecraft:netherrack"))
    region(new / "dimensions/minecraft/the_end/region/r.0.0.mca", 0, 0, 11, version[1], some, lambda n: 100, top=(60, "minecraft:end_stone"))

    split = root / "skyblock"  # as Bukkit, Spigot and Paper before 26.1 keep it
    for tail, inside in (("", ""), ("_nether", "DIM-1/"), ("_the_end", "DIM1/")):
        here = Path(str(split) + tail)
        put(here / "level.dat", level_old("skyblock" + tail, seed=99, played=time.time() - 40 * 86400, mode=0, difficulty=1, fight=tail == "_the_end"))
        put(here / "uid.dat", uuid.uuid4().bytes)
        region(here / f"{inside}region/r.0.0.mca", 0, 0, 5, 4189, some, lambda n: 100)
    players(split, False)

    plain = root / "adventure map"  # as the game itself kept it before 26.1
    put(plain / "level.dat", level_old("Lost Harbour", ("1.20.1", 3465), seed=2024, mode=2, difficulty=3, hardcore=True, played=time.time() - 400 * 86400))
    for inside in ("", "DIM-1/", "DIM1/"):
        region(plain / f"{inside}region/r.0.0.mca", 0, 0, 8, 3465, some, lambda n: 100)
    players(plain, False, 1)


if __name__ == "__main__":
    out = Path(sys.argv[1])
    sample(out)
    bedrock(out / "worlds/Bedrock level", "Bedrock level")
    # Zips as other programs write them: sizes behind the data, and the long notation for more than 4 GB.
    (out / "zips").mkdir(exist_ok=True)

    class Pipe(io.RawIOBase):
        def __init__(self, path): self.to = open(path, "wb")
        def writable(self): return True
        def write(self, data): return self.to.write(data)

    for name in ("behind", "long"):
        pipe = Pipe(out / f"zips/{name}.zip")
        with zipfile.ZipFile(pipe if name == "behind" else out / "zips/long.zip", "w", zipfile.ZIP_DEFLATED) as made:
            for path, plain in (("w/level.dat", b"x"), ("w/region/r.0.0.mca", bytes(3_000_000))):
                with made.open(path, "w", force_zip64=name == "long") as into:
                    into.write(plain)
        pipe.to.close()
    odd = out / "odd"
    region(odd / "r.0.0.mca", 0, 0, 3, 4920, range(64), lambda n: n * 100, broken=(5,))
    region(odd / "r.1.0.mca", 1, 0, 3, 4920, range(8), lambda n: 0, way=1, trap=777)
    region(odd / "r.2.0.mca", 2, 0, 3, 4920, range(8), lambda n: 5, way=3)
    region(odd / "r.3.0.mca", 3, 0, 3, 4920, range(8), lambda n: 5, way=4)
