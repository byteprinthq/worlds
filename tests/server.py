"""A pretended Minecraft server for the tests, beside worlds.py in the folder of the server. Not the real game: it makes the world named in server.properties with the
writer of the tests, writes the first lines of the log, and answers commands with a line. Startup: python server.py java -jar server.jar"""
import datetime, random, sys, time
from pathlib import Path

from worlds import level_old, put, region, world_new

home = Path("/home/container")
props = dict(line.split("=", 1) for line in (home / "server.properties").read_text().splitlines() if "=" in line and not line.startswith("#"))
version = (home / "version.txt").read_text().split() if (home / "version.txt").exists() else ["26.4.1", "4920"]
(home / "logs").mkdir(exist_ok=True)
log = (home / "logs/latest.log").open("w", buffering=1)


def say(text):
    line = f"[{datetime.datetime.now():%H:%M:%S}] [Server thread/INFO]: {text}"
    print(line, flush=True)
    log.write(line + "\n")


say(f"Starting minecraft server version {version[0]}")
name = props.get("level-name", "world")
world = home / name
if (home / "crash").exists():
    say("Failed to start the minecraft server")
    sys.exit(1)
if not (world / "level.dat").exists():
    say(f'Preparing level "{name}"')
    text = props.get("level-seed", "").replace("\\", "")
    seed = int(text) if text.lstrip("-").isdigit() else random.getrandbits(62) if not text else sum(ord(c) * 31 ** (len(text) - n - 1) for n, c in enumerate(text)) % 2**31
    mode = ["survival", "creative", "adventure", "spectator"].index(props.get("gamemode", "survival"))
    kind = dict(seed=seed, mode=mode, hardcore=props.get("hardcore") == "true", flat=props.get("level-type", "").endswith("flat"), structures=props.get("generate-structures") != "false")
    if int(version[1]) >= 4700:
        world_new(world, name, (version[0], int(version[1])), difficulty=props.get("difficulty", "easy"), **kind)
        region(world / "dimensions/minecraft/overworld/region/r.0.0.mca", 0, 0, seed % 97, int(version[1]), range(200))
    else:
        put(world / "level.dat", level_old(name, (version[0], int(version[1])), difficulty=["peaceful", "easy", "normal", "hard"].index(props.get("difficulty", "easy")), **kind))
        region(world / "region/r.0.0.mca", 0, 0, seed % 97, int(version[1]), range(200))
for part in (world, world / "dimensions/minecraft/the_nether", world / "dimensions/minecraft/the_end"):
    part.mkdir(parents=True, exist_ok=True)
(world / "session.lock").write_bytes("☃".encode())
time.sleep(1)
say('Done (1.042s)! For help, type "help"')
for line in sys.stdin:
    if line.strip() == "stop":
        if (home / "slow").exists():
            say("Still busy")
            continue
        say("Stopping the server")
        time.sleep(1)
        sys.exit(0)
    say(f"Command: {line.strip()}")
