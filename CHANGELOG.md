# Changelog

## 1.1.3

- Reading a large .zip takes next to no memory of the panel any more. On a panel with many extensions the background work could break off over one, and went on only minutes later

## 1.1.2

- Byteprint is called Bloxent now, and its command `byp` is `blx`. Only the name changes: your settings and your data stay as they are
- The line "Bloxent by Zrzur" stands on every page of this extension and has to stay: without it the extensions of Bloxent stop until it is back. The panel goes on, and nothing is deleted or sent
- A fingerprint of its own shows that the extension is ours

## 1.1.1

- The box to tick before a world of a newer version is opened can be seen well on dark looks
- At the bottom of the page stands whose work this is

## 1.1.0

- World from a link: in "Upload a world", paste the address of a .zip or .tar.gz. The panel loads it and sends it to the server, and it becomes a world like an uploaded one, with the progress on the page and a Cancel button
- Only public addresses are asked, also after every redirect, and the address (with any key in it) is written into no log
- A page of a map site is said to be a page, not a file
- An archive with several worlds is no longer refused: the page asks which one
- Too little space on the server is said before anything is unpacked
- The owner of the panel can turn fetching from a link off
- The Nether and the End of an older Paper world come along on Vanilla, Fabric, Quilt, Forge and NeoForge, as with Versions. Before, both began anew
- Security: an archive (uploaded or fetched) could carry a second name for a file, which the panel checked while the node unpacked the first one. So a file could end up outside the world, over files of the server. Now the names the node reads are the ones checked
- A server that fails during cleaning no longer holds up the cleaning of the others on its node

## 1.0.3

- Quieter in the background: nothing runs on the schedule of the panel while nothing is planned or waiting
- What asks a node runs in the queue of the panel, no longer inside its schedule: a node that is slow holds up no schedule of a server, and one that does not answer is left alone for a while

## 1.0.2

- The browser's back button leads from the settings and the map of a world back to the worlds instead of leaving the page, and a reload stays there.
- Settings that are not saved are no longer lost without a question.
- Every page of the panel starts faster: the addresses of Worlds are only read when somebody asks for them

## 1.0.1

- The sentence about the closed folder is in the language of the person

## 1.0.0

- A world arranged for other software than the server runs is said so, on its card and before it is used. Using a world of Paper on Vanilla, Fabric, Quilt, Forge or NeoForge (Minecraft 26.1 and newer) keeps a copy of it as it is and puts its files where the game looks; a world used on Paper is copied first, because Paper rearranges it
- Paper 26 keeps the seed, the game rules and the weather with the overworld, and difficulty, game mode and spawn in files of its own for each dimension: all of them are read and changed there.
- With Plans: open per game and egg; limits for the number of worlds, the size of uploads and downloading.
- First version: worlds with facts and sizes, new, switch, rename, copy, upload, download, delete, reset, settings, map, clearing unvisited regions, and a way back
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
