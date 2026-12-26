import { http } from '@pterodactyl/sdk';

export type Difficulty = 'peaceful' | 'easy' | 'normal' | 'hard';
export type Mode = 'survival' | 'creative' | 'adventure' | 'spectator';
export type Weather = 'clear' | 'rain' | 'thunder';
export type Part = 'nether' | 'end' | 'players';

export interface Facts {
    name: string | null;
    version: string | null;
    /** Text, because a browser cannot count so far. */
    seed: string | null;
    played: number | null;
    difficulty: Difficulty | null;
    mode: Mode | null;
    hardcore: boolean;
    spawn: [number, number, number] | null;
    time: number | null;
    weather: Weather | null;
    rules: Record<string, boolean | number>;
    flat: boolean;
    /** What can be changed while the server is off. */
    open: string[];
}
export interface World {
    folder: string;
    layout: 'new' | 'old' | 'split' | 'bedrock';
    folders: string[];
    dimensions: string[];
    active: boolean;
    against: 'same' | 'older' | 'newer' | 'unknown';
    /** The software of the server does not read this world as it is arranged, or may not. Null: it does. */
    fits: 'carry' | 'keep' | 'apart' | 'unknown' | null;
    /** Null when level.dat is damaged. */
    facts: Facts | null;
}
export interface Job {
    id: number;
    kind: 'create' | 'switch' | 'rename' | 'copy' | 'pack' | 'import' | 'link' | 'delete' | 'reset' | 'trim' | 'back' | 'look';
    world: string;
    status: 'running' | 'done' | 'failed' | 'cancelled';
    step: string;
    steps: string[];
    percent: number;
    note: string | null;
    detail: string | null;
    by: string;
    at: string;
    finished: string | null;
    cancel: boolean;
    cancelling: boolean;
    part: string | null;
    /** What kind of thing was brought back. */
    of: Kept['kind'] | null;
    to: string | null;
    before: string | null;
    count: number | null;
    archive: { size: number | null; until: string } | null;
    /** A download: bytes there, bytes in all, and whether it waits for others. */
    got: number | null;
    size: number | null;
    waiting: boolean;
    /** Several worlds in one archive, and where it lies. */
    choose: { worlds: string[]; folder: string | null; file: string } | null;
}
export interface Kept {
    id: number;
    kind: 'delete' | 'reset' | 'trim' | 'settings' | 'back';
    world: string;
    part: string | null;
    count: number;
    by: string;
    at: string;
    until: string | null;
}
export interface Can {
    view: boolean;
    switch: boolean;
    change: boolean;
    delete: boolean;
    download: boolean;
    power: boolean;
    console: boolean;
}
/** Work that could not be put back. What it moved may exist nowhere else. */
export interface Stuck {
    id: number;
    kind: Job['kind'];
    world: string;
    part: string | null;
    why: string | null;
    /** Only an unfinished copy has to go; nothing was moved. */
    half: boolean;
    detail: string | null;
    by: string;
    at: string;
}
export interface PageData {
    state: string;
    version: string | null;
    active: string;
    worlds: World[];
    can: Can;
    /** Plugins or mods are there, and one of them could have further worlds open. */
    plugins: boolean;
    trash: boolean;
    /** Days until what was taken away is deleted for good. 0: never by itself. */
    keep: { days: number; trash: number | null };
    map: boolean;
    /** Whether worlds may be fetched from a link. */
    links: boolean;
    archives: { name: string; size: number }[];
    limits: { upload: number; archive: number; chosen: number };
    download_closed: boolean;
    /** How many worlds the plan of this server allows; 0 is any number. */
    most: number;
    job: Job | null;
    history: Job[];
    kept: Kept[];
    stuck: Stuck[];
}
export interface Sizes {
    total: number;
    /** False: there are so many folders that this is only a part. */
    whole: boolean;
    dimensions: Record<string, { size: number; regions: number; old: number; old_size: number }>;
    players: number;
}
export interface Wishes {
    difficulty?: Difficulty;
    mode?: Mode;
    hardcore?: boolean;
    time?: number;
    weather?: Weather;
    spawn?: number[];
    rules?: Record<string, boolean | number>;
}
/** x, z, bytes, ticks somebody was there (-1: not sure), always stays. */
export type RegionFacts = [number, number, number, number, boolean];
export interface MapData {
    files: number;
    read: number;
    seen: boolean;
    most: number;
    refused: string | null;
    limits: number[];
    regions: RegionFacts[];
    picture: string | null;
}

const at = (server: string, path = '') => `/api/client/servers/${server}/extensions/worlds${path}`;
const patient = { timeout: 60_000 };
const post = async (server: string, path: string, body: object = {}) => (await http.post<{ job: Job }>(at(server, path), body, patient)).data;

export const api = {
    page: async (server: string) => (await http.get<PageData>(at(server), patient)).data,
    now: async (server: string) => (await http.get<{ job: Job | null; history: Job[] }>(at(server, '/now'))).data,
    sizes: async (server: string, world: string) => (await http.get<Sizes>(at(server, '/sizes'), { ...patient, params: { world } })).data,
    post,
    settings: async (server: string, world: string, wishes: Wishes) => (await http.post<{ by: 'file' | 'console' }>(at(server, '/settings'), { world, ...wishes }, patient)).data,
    link: async (server: string, job: number) => (await http.get<{ url: string }>(at(server, `/packs/${job}`))).data.url,
    upload: async (server: string) => (await http.post<{ url: string; folder: string }>(at(server, '/upload'))).data,
    forget: async (server: string, kept: number) => void (await http.delete(at(server, `/kept/${kept}`), patient)),
    drop: async (server: string, job: number) => void (await http.delete(at(server, `/stuck/${job}`), patient)),
    map: async (server: string, world: string, dimension: string) => (await http.get<MapData>(at(server, '/map'), { ...patient, params: { world, dimension } })).data,
    picture: async (server: string, world: string, dimension: string) =>
        (await http.get<Blob>(at(server, '/map/picture'), { ...patient, params: { world, dimension }, responseType: 'blob' })).data,
};

/** Sends a file straight to the node, as the file manager of the panel does. */
export function send(url: string, folder: string, file: File, name: string, onPercent: (percent: number) => void, signal: AbortSignal): Promise<void> {
    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        const body = new FormData();
        body.append('files', file, name);
        request.upload.onprogress = (event) => event.lengthComputable && onPercent((100 * event.loaded) / event.total);
        request.onload = () => (request.status < 300 ? resolve() : reject(new Error('upload')));
        request.onerror = () => reject(new Error('upload'));
        request.onabort = () => reject(new DOMException('', 'AbortError'));
        signal.addEventListener('abort', () => request.abort());
        request.open('POST', `${url}&directory=${encodeURIComponent(folder)}`);
        request.send(body);
    });
}

/** The word our own answers carry when something cannot be done; the languages have a sentence for each. */
/** No place for one more world. */
export const full = (data: PageData) => data.most > 0 && data.worlds.length >= data.most;

export function stopOf(error: unknown): { stop: string; detail: string } | null {
    const data = (error as { response?: { data?: { stop?: unknown; detail?: unknown } } } | null)?.response?.data;
    return typeof data?.stop === 'string' ? { stop: data.stop, detail: typeof data.detail === 'string' ? data.detail : '' } : null;
}

/** The same rule as on the server, so that the form can say it before it is sent. */
const taken = ['plugins', 'mods', 'config', 'logs', 'libraries', 'versions', 'cache', 'crash-reports', 'worlds', 'dimensions', 'datapacks', 'resourcepacks', 'bundler', 'debug', 'defaultconfigs', 'kubejs', 'scripts', 'world-containers'];
export const LONGEST = 48;
/** What is wrong with a name, or null. The panel looks again. */
export function wrongName(name: string): 'signs' | 'long' | 'ends' | 'wrong' | null {
    if (/[^A-Za-z0-9_ -]/.test(name)) return 'signs';
    if (name.length > LONGEST) return 'long';
    if (/^[ -]|[ -]$/.test(name)) return 'ends';
    return taken.includes(name.toLowerCase()) || /_(nether|the_end)$/i.test(name) ? 'wrong' : null;
}
export const goodName = (name: string) => name !== '' && wrongName(name) === null;
/** "Lost Harbour (1.2)" becomes "Lost Harbour 1-2", a name that is allowed. */
export const madeName = (name: string) =>
    name
        .normalize('NFKD')
        .replace(/[()[\]{}'"!]+/g, '')
        .replace(/[^A-Za-z0-9_ -]+/g, '-')
        .replace(/-+/g, '-')
        .replace(/ +/g, ' ')
        .slice(0, LONGEST)
        .replace(/^[ -]+|[ -]+$/g, '');
