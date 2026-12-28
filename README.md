# Worlds

The worlds of a Minecraft server: see them, switch, make, copy, upload, download and clean them up, without knowing folders.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The Worlds page of a server with each world as a card](art/page.webp)

## What you get

- **A page for each server** with every world: size and how it is spread over the dimensions, version it was last opened with, seed, last played, game mode,
  difficulty, and which one is in use. The Nether and the End belong to their world, also where they lie in folders of their own.
- **New world** with name, seed, kind (normal, flat, large biomes, amplified), structures, hardcore, game mode and difficulty.
- **Switch** to another world. When the world is newer than the server you are warned and have to say yes; when it is older, a copy is offered first.
- **Rename, copy, download** as one archive, **upload** a `.zip` or `.tar.gz`. The world is found in whatever folder of the archive it lies, and when
  there are several you choose one.
- **World from a link**: paste the address of a `.zip` or `.tar.gz`; the panel loads it and sends it to the server.
- **Delete**, or **reset** only the Nether, only the End (with its dragon) or only the players.
- **Settings of a world**: difficulty, game mode, hardcore, time, weather, spawn and all game rules. While the server is off they are written into the world,
  while it runs they are sent as commands.
- **A map** from above, drawn from the region files, and **clearing regions** nobody ever visited, seen on the map before anything happens.
- **A way back.** What is deleted, reset, cleared or changed waits on the page and comes back with one press. When the extension Trash is
  installed, deleted worlds go there instead.
- Long work runs in the queue with progress on the page, goes on when you leave, and can be stopped until something is moved.
  When it fails, everything is put back as it was, and the server runs again if it ran before.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the entry in the menu ("Worlds") from the package, so that one
word stays English unless the extension Languages is installed.

## Every feature in pictures

### See every world of a server

Each world is a card with its size, how it is spread over the dimensions, version, last time played, game mode, difficulty and seed. The one in use is marked.

### Make a new world

Choose a name, seed, kind of world, game mode and difficulty. The server uses it from then on and the old one stays.

![The dialog for a new world](art/new.webp)

### Upload a world

Pick a `.zip` or `.tar.gz`, or an archive that is already on the server. It is checked before it is unpacked.

![The dialog for uploading a world archive](art/upload.webp)

### World from a link

In "Upload a world", paste the address of the archive itself. The panel loads it and sends it on to the server, without keeping a copy of its own.
The page shows how much has arrived, and Cancel takes it away again. An archive with several worlds waits for your choice.

![The upload dialog with a link to an archive and the name of the new world](art/link.webp)

Only public addresses are asked, also after a redirect. A page of a map site is not a file and is said so; nothing is scraped. Where the other
server does not say how large the file is, it cannot be loaded. The address is written into no log, not even one of the node, which is why the
node's own download is not used.

### Switch to another world

The dialog says what can go wrong, for example an older world, and offers a copy first.

![The dialog for switching to an older world, with a copy first](art/switch.webp)

### Do more with a world

The menu of a card has rename, copy, download, reset and delete.

![The More menu of a world card](art/menu.webp)

### Rename a world

All its dimensions get the new name.

![The rename dialog](art/rename.webp)

### Copy a world

The dialog says how large the world is before you copy it.

![The copy dialog with the size of the world](art/copy.webp)

### Download a world

The world is packed into one archive that waits for 24 hours.

![The dialog for packing a world to download](art/download.webp)

### Delete a world

When the extension Trash is installed, the world goes there.

![The delete dialog, which says the world goes into the trash](art/delete.webp)

### Reset the Nether, the End or the players

Only that part starts again. What was there is kept.

![The dialog for resetting the Nether](art/reset.webp)

### Change the settings of a world

Difficulty, game mode, time, weather, spawn and the game rules. While the server runs they are sent as commands.

![The settings of a world with its game rules](art/settings.webp)

### Read the map

The map is drawn from the region files. It goes on when you leave the page and can be cancelled.

![The progress of reading a map](art/reading.webp)

### See the world from above

Look at the overworld, the Nether or the End, and make the picture larger.

![A map of a world drawn from its region files](art/map.webp)

### Clear regions nobody visited

Choose a limit and see on the map what would go.

![The map with the regions that would be cleared marked red](art/clear.webp)

### Confirm before anything happens

You see how many regions and how much space.

![The confirmation for clearing regions](art/clear-ask.webp)

### Bring something back

What was reset, cleared, deleted or changed waits on the page until it is deleted for good.

![The list of things that can come back](art/kept.webp)

### Choose what to bring back

What is there now is kept in exchange.

![The dialog for bringing back the Nether of a world](art/back.webp)

### See what was done

Every change with who did it and when.

![The history of a server](art/history.webp)

### Set the limits for your panel

Under Admin, Extensions, Worlds: archive sizes, how long things are kept and the map.

![The settings of Worlds in the admin area](art/admin.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The Worlds page in Arabic, right to left"> <img src="art/phone.webp" width="26%" alt="The Worlds page on a phone">

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/worlds/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/worlds

The panel's queue worker and its scheduler (cron) have to run, as Pterodactyl asks for anyway.

The page is there for servers whose startup command runs `java` or the Bedrock server.

## With Plans

With the extension [Plans](https://github.com/bloxent/plans) the owner of the panel decides per game and egg where this page is open, how many worlds a server may hold (new, copied, uploaded and brought back worlds count), how large an uploaded world archive may be and whether worlds can be downloaded from here. Worlds that exist stay. These are limits of this page, not of the files: SFTP and the file manager stay as the panel allows them, and a world that the extension Trash brings back is not counted again. `tests/plans.php` tries the limits with a stand-in.

## Settings

Admin, Extensions, Worlds.

| Setting | At first | What it does |
|---|---|---|
| Largest archive | 2048 MB | For uploads. The upload limit of the node counts as well; larger archives can be put on the server by SFTP and chosen on the page |
| Largest world in an archive | 10240 MB | What comes out of an archive |
| Keep for | 14 days | How long deleted and changed things can come back. 0: until somebody deletes them |
| Map of the world | on | The map and clearing regions |
| Largest map | 2000 files | Dimensions with more region files are not read |

## Rights

The owner of a server and administrators may do everything. For subusers there are five rights. Each needs the panel's own rights for the same thing as well:

| Right | Allows | Needs as well |
|---|---|---|
| `ext.worlds.view` | see worlds, sizes, settings, maps | read files |
| `ext.worlds.switch` | choose the world in use | read and update files |
| `ext.worlds.change` | make, rename, copy, upload, settings, read the map, bring back | read, create and update files; for a new world also `switch`; for settings while the server runs, send commands |
| `ext.worlds.delete` | delete, reset, clear regions, delete kept things for good | read and delete files |
| `ext.worlds.download` | download a world | read files and their contents, archive files |

Whatever has to stop a running server also needs the rights to start and stop it. Everything is written into the server's activity log.

## How it works

Three layouts of the Java edition are known: one folder with `dimensions/` and `players/` (since 26.1), one folder with `DIM-1` and `DIM1` (before), and three
folders `world`, `world_nether`, `world_the_end` (Bukkit, Spigot, and Paper before 26.1). Bedrock worlds are shown and can be downloaded, nothing else.

When a world from Bukkit, Spigot or Paper before 26.1 is used on a server with Vanilla, Fabric, Quilt, Forge or NeoForge, its Nether and End go from the folders
beside it into the world, where this software looks for them. A copy of the world as it was is kept first. The extension Versions does the same when the software changes.

What has to come back lies in the folder `.worlds` of the server. The file manager of the panel does not show or open it. That keeps it out of the way, it is not
a lock: whoever may write files on this server can reach it by SFTP, by an upload or with an archive, just as they can reach the worlds themselves. So the panel writes down the names, sizes
and times of everything it puts away (above 20,000 files only their number and total size), and a checksum of each `level.dat`. When something no longer fits, the page says so before it comes back, and you decide. Things are moved there, not copied, so even a large world is gone or back in a moment. It takes
space of the server and is part of its backups; add `/.worlds/` to `.pteroignore` if you do not want that.

**Archives** are read by the panel before the node unpacks them: every name in them is checked. Paths that lead outside, links, passwords, programs in
the folder of the world and archives over the limits are refused. What an archive says about its size is not believed: every file in it is unpacked once while it is read, without keeping it, and it ends as soon as more comes out than allowed. A zip
may only use the usual ways of packing (deflate, or none). The names that count are those of the table of the archive, byte for byte, as the node reads them. Only the world itself is put where the server finds it, the rest is thrown away.

**When something goes wrong** in the middle, everything is put back. Where that does not work either, because the node is gone or a file is in the way, the page shows it under "Needs a decision" with
"Bring back" and "Delete for good". Such parts may exist nowhere else, so nothing deletes them by itself, however old they get.

**Settings** of a server that is off are changed all together or not at all: the new files are written beside the old ones, read again, and then change places.

**Clearing regions.** The game counts for each chunk how long players were near it. A region goes only when every one of its chunks could be read and none
was above the limit you chose. The regions around the spawn and those with chunks that are always loaded stay. When a chunk cannot be read
(LZ4, chunks in files of their own), its region stays. Exactly the regions you saw and agreed to are taken; one that was written to since the map was read stays.

## Limits

- Never tried with a real Minecraft server or with worlds made by the real game. All tests used worlds of a writer of our own and a pretended server. The new layout (26.1 and later) is built from public
  descriptions of it. **Make a backup before you use this on a world that matters.**
- In the new layout the time of day can only be changed while the server runs, and game rules while it is off only when the file has the form we know.
- The picture works for chunks of 1.18 and later, and not in the Nether. The regions are shown everywhere.
- Large biomes, amplified and flat are set in `server.properties`. A plugin or data pack that makes worlds itself may not care.
- Plugins that manage several worlds (Multiverse and others) keep lists of their own. Rename, delete and reset do not change those.
- A world that is not in use can still be open in a running server through a plugin or mod. From outside nobody can tell, so with plugins or mods on the
  server it has to be off for renaming, copying, downloading, clearing, resetting, deleting and bringing back, whichever world it is. Without them you may choose.
- Copying goes file by file through the node; a world with very many files takes its time.

## What leaves your panel

Uploads and downloads go straight between the browser and your node, as those of the file manager do.

For a world from a link, the panel itself asks the address that was typed in, with the name `Bloxent-Worlds/1.1`. The file passes through the
panel to the node. Two downloads run at once, further ones wait. The owner can turn this off in the settings of Worlds.

## Remove it

    php artisan worlds:forget
    blx remove worlds

The first line deletes what was kept in `.worlds`, the maps and the history. Bring back what you still want before. Worlds in their places are not touched. When parts of a world got stuck and may exist nowhere else, it
lists them and stops; `--also-stuck` deletes them, too. If you
leave it out while something is kept, the removal is refused and names the command. With nothing kept, `blx remove worlds` takes the tables along.

## Tests

    python tests/worlds.py samples && php tests/units.php samples     reading and writing, archives, chunks
    php tests/ask.php "<server>"                                       rights and wrong input on every route, inside a panel
    php tests/run.php "<server>"                                       everything for real, on a server of its own with tests/server.py
    php tests/audit.php "<server>"                                     what must never happen: only copies deleted, "deleted" that is not true
    php tests/cut.php "<server>"                                       every job broken at every change it makes, every byte compared afterwards
    php tests/full.php "<server>"                                      a disk that is really full
    php tests/closed.php "<server>"                                    the file manager must not reach `.worlds`, also with Trash installed
    php tests/link.php "<server>" <base> <private base> [part]        a world from a link, against a file server with honest and hostile answers

`audit.php` plays the part of Trash and needs a panel without it.

`link.php` needs `link-server.py` beside the panel, with files made by `link-files.py`, reachable over an address the panel takes for public
and that never leaves the machine (a Docker network with 11.x addresses) and over a private one. Its part `rebind` also needs `link-dns.py`
as the name server of the panel, a name whose answer changes: the panel has to stay with the address it checked.

## Build it yourself

    blx dev

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
