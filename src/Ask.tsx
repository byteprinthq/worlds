import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button, Checkbox, Dialog, Input, Select, Switch, toast } from '@pterodactyl/sdk';
import { api, full, goodName, LONGEST, madeName, send, wrongName, stopOf, type Difficulty, type Job, type Kept, type Mode, type PageData, type Part, type Stuck, type World } from './api';
import { apart, bytes, count, days, dimensionName, useWords } from './words';

export type Question =
    | { what: 'create' }
    | { what: 'import' }
    | { what: 'pick'; job: Job }
    | { what: 'switch' | 'rename' | 'copy' | 'pack' | 'delete'; world: World }
    | { what: 'reset'; world: World; part: Part }
    | { what: 'trim'; world: World; dimension: string; limit: number; regions: [number, number][]; size: number }
    | { what: 'back' | 'forget'; kept: Kept }
    | { what: 'mend' | 'drop'; stuck: Stuck };

interface Props {
    question: Question;
    server: string;
    data: PageData;
    onClose: () => void;
    onStarted: (job: Job | null) => void;
}

export const difficulties: Difficulty[] = ['peaceful', 'easy', 'normal', 'hard'];
export const modes: Mode[] = ['survival', 'creative', 'adventure', 'spectator'];
const types = ['normal', 'flat', 'large', 'amplified'] as const;
const dangerous = ['delete', 'reset', 'trim', 'forget', 'drop'];

/** Every question looks the same: what is going to happen, what can be chosen, and one button that says it. */
export function Ask({ question, server, data, onClose, onStarted }: Props) {
    const { t, locale, dir, problem } = useWords();
    const form = useId();
    const { what } = question;
    // As it is now: the list may have been read again since the button was pressed.
    const world = 'world' in question ? (data.worlds.find((one) => one.folder === question.world.folder) ?? question.world) : undefined;
    const kept = 'kept' in question ? question.kept : undefined;
    const stuck = 'stuck' in question ? question.stuck : undefined;
    const on = data.state !== 'offline';
    const active = world ? world.active : kept ? kept.world === data.active : what === 'create' || false;
    const names = data.worlds.map((one) => one.folder.toLowerCase());
    const fresh = (wanted: string) => {
        const base = madeName(wanted) || 'world';
        for (let n = 1; ; n++) {
            const name = n === 1 ? base : `${base.slice(0, 44)}-${n}`;
            if (goodName(name) && !names.includes(name.toLowerCase())) return name;
            if (n > 99) return '';
        }
    };

    const [name, setName] = useState(() => (what === 'rename' ? world!.folder : what === 'copy' ? fresh(`${world!.folder} copy`) : question.what === 'pick' ? fresh(question.job.to ?? question.job.world) : ''));
    const [seed, setSeed] = useState('');
    const [type, setType] = useState<(typeof types)[number]>('normal');
    const [structures, setStructures] = useState(true);
    const [hardcore, setHardcore] = useState(false);
    const [difficulty, setDifficulty] = useState<Difficulty>('normal');
    const [mode, setMode] = useState<Mode>('survival');
    const [source, setSource] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [link, setLink] = useState('');
    const choices = question.what === 'pick' ? (question.job.choose?.worlds ?? []) : [];
    const [chosenWorld, setChosenWorld] = useState(choices[0] ?? '');
    const [percent, setPercent] = useState<number | null>(null);
    const newer = what === 'switch' && world!.against === 'newer';
    const older = what === 'switch' && world!.against === 'older';
    const [sure, setSure] = useState(false);
    const fits = what === 'switch' ? world!.fits : null;
    // Before files are arranged for other software, the world as it is stays as a world of its own.
    const mustKeep = fits === 'carry' || fits === 'keep';
    const [agreed, setAgreed] = useState(false);
    const [first, setFirst] = useState((older || mustKeep) && data.can.change && !full(data));
    const [firstName, setFirstName] = useState(() => (what === 'switch' ? fresh(`${world!.folder} ${world!.facts?.version ?? 'before'}`) : ''));
    const [pause, setPause] = useState(false);
    const [busy, setBusy] = useState(false);
    /** What comes back is not as it was put away; the person has to know that. */
    const [altered, setAltered] = useState<string | null>(null);
    const [failed, setFailed] = useState<string | null>(null);
    const upload = useRef<AbortController | null>(null);
    useEffect(() => () => upload.current?.abort(), []);

    const naming = what === 'create' || what === 'import' || what === 'pick' || what === 'rename' || what === 'copy';
    const wrong = (text: string) => {
        const why = wrongName(text);
        if (why) return t(`name_${why}`, { signs: [...new Set(text.match(/[^A-Za-z0-9_ -]/gu))].slice(0, 8).join(' '), count: count(text.length, locale), most: count(LONGEST, locale) });
        return names.includes(text.toLowerCase()) && !(what === 'rename' && text === world?.folder) ? t('name_taken') : null;
    };
    // What the disk gets back, or what a copy takes.
    const counts = ['delete', 'copy', 'pack'].includes(what) && world?.layout !== 'bedrock';
    const sizes = useQuery({ queryKey: ['worldx', server, 'sizes', world?.folder], queryFn: () => api.sizes(server, world!.folder), staleTime: 300_000, retry: false, enabled: counts });
    const nameTrouble = naming && name !== '' ? wrong(name) : null;

    // These always need the server to be off, and with plugins or mods all of them do: nobody can tell which worlds those hold open. Otherwise the person decides.
    const free = ['import', 'pick', 'forget', 'mend', 'drop'].includes(what);
    const must = on && !free && (what === 'create' || what === 'switch' || active || data.plugins);
    const may = on && !must && !free;
    const stops = must || (may && pause && data.can.power);
    const blocked = must && !data.can.power;
    const tooLarge = file !== null && file.size > data.limits.upload;
    const chosen = data.archives.find((one) => one.name === source);
    const tooLargeThere = chosen !== undefined && chosen.size > data.limits.chosen;
    const wrongFile = file !== null && !/\.(zip|tar\.gz|tgz)$/i.test(file.name);
    // A link does not travel through the browser, so what the node takes from one does not count for it.
    const linkTakesMore = data.links && data.limits.chosen > data.limits.upload;
    const limits = { size: bytes(data.limits.upload), most: bytes(data.limits.chosen) };
    const ready =
        !blocked &&
        (!naming || (name !== '' && !nameTrouble && !(what === 'rename' && name === world!.folder))) &&
        (what !== 'import' || (link.trim() !== '' ? /^https?:\/\/[^\s]+$/i.test(link.trim()) : source ? !tooLargeThere : file !== null && !tooLarge && !wrongFile)) &&
        ((!newer && altered === null) || sure) &&
        (!first || (firstName !== '' && !wrong(firstName))) &&
        (!mustKeep || first) &&
        (fits !== 'apart' || agreed);

    const pick = (next: File | null) => {
        setFile(next);
        if (next) {
            setSource('');
            setLink('');
        }
        if (next && (name === '' || !file || name === fresh(bare(file.name)))) setName(fresh(bare(next.name)));
    };

    /** The name of the file at the end of the address is a first guess for the name of the world. */
    const typed = (next: string) => {
        setLink(next);
        if (next === '') return;
        setSource('');
        setFile(null);
        const guess = (value: string) => {
            const last = /\/([^/?#]+)\.(?:zip|tar\.gz|tgz)(?:[?#]|$)/i.exec(value)?.[1];
            if (!last) return '';
            try {
                return fresh(decodeURIComponent(last));
            } catch {
                return fresh(last);
            }
        };
        const now = guess(next.trim());
        if (now && (name === '' || name === guess(link.trim()))) setName(now);
    };

    const start = async () => {
        const about = { world: world?.folder, stop: stops };
        switch (question.what) {
            case 'create':
                return api.post(server, '/create', { name, seed: seed.trim() || null, type, structures, hardcore, difficulty: hardcore ? 'hard' : difficulty, mode });
            case 'import': {
                if (link.trim() !== '') return api.post(server, '/link', { url: link.trim(), name });
                if (source) return api.post(server, '/import', { file: source, name });
                const { url, folder } = await api.upload(server);
                upload.current = new AbortController();
                // The node keeps the name, so it gets a plain one.
                const plain = `world${/\.zip$/i.test(file!.name) ? '.zip' : '.tar.gz'}`;
                setPercent(0);
                await send(url, folder, file!, plain, setPercent, upload.current.signal);
                return api.post(server, '/import', { folder, file: plain, name });
            }
            case 'pick': {
                const about = question.job.choose!;
                return api.post(server, '/import', { folder: about.folder, file: about.file, name, pick: chosenWorld });
            }
            case 'switch':
                return api.post(server, '/switch', { world: world!.folder, newer: sure, copy: first ? firstName : undefined, apart: agreed });
            case 'rename':
            case 'copy':
                return api.post(server, `/${question.what}`, { ...about, name });
            case 'reset':
                return api.post(server, '/reset', { ...about, part: question.part });
            case 'trim':
                return api.post(server, '/trim', { ...about, dimension: question.dimension, limit: question.limit, regions: question.regions });
            case 'back':
                return api.post(server, `/kept/${question.kept.id}`, { stop: stops, anyway: altered !== null });
            case 'forget':
                return api.forget(server, question.kept.id);
            case 'mend':
                return api.post(server, `/stuck/${question.stuck.id}`);
            case 'drop':
                return api.drop(server, question.stuck.id);
            default:
                return api.post(server, `/${question.what}`, about);
        }
    };

    const go = async () => {
        if (!ready || busy) return;
        setBusy(true);
        setFailed(null);
        try {
            const said = await start();
            if (what === 'forget' || what === 'drop') toast.success(t('forgotten'));
            onStarted(said?.job ?? null);
        } catch (error) {
            if (stopOf(error)?.stop === 'altered') setAltered(problem(error));
            else if ((error as Error).name !== 'AbortError') setFailed((error as Error).message === 'upload' ? t('upload_failed') : problem(error));
            setBusy(false);
            setPercent(null);
        }
    };

    const values = {
        name: apart(world?.folder ?? kept?.world ?? stuck?.world ?? ''),
        now: `"${apart(data.active)}"`,
        part: 'part' in question ? dimensionName(t, question.part) : 'dimension' in question ? dimensionName(t, question.dimension) : kept?.part ? dimensionName(t, kept.part) : '',
        count: 'regions' in question ? count(question.regions.length, locale) : '',
        size: 'size' in question ? bytes(question.size) : '',
        what: kept ? t(`things.${kept.kind}`, { name: apart(kept.world), part: kept.part ? dimensionName(t, kept.part) : '' }) : '',
    };
    const binned = what === 'delete' && data.trash;
    const stay = binned ? (data.keep.trash ?? 0) : data.keep.days;
    const keeps = ['delete', 'reset', 'trim'].includes(what) ? t(binned ? (stay ? 'keep_trash' : 'keep_trash_always') : stay ? 'keep_days' : 'keep_always', { days: days(stay, locale) }) : null;
    const versions = { version: apart(world?.facts?.version ?? ''), server: apart(data.version ?? '') };
    const text = what === 'delete' ? (data.trash ? 'ask.delete_trash' : 'ask.delete_text') : what === 'back' ? `ask.back_${kept!.kind}` : what === 'reset' ? `ask.reset_${(question as { part: Part }).part}` : `ask.${what === 'mend' && stuck!.half ? 'tidy' : what}_text`;

    const word = what === 'mend' && stuck!.half ? 'tidy' : what;
    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={t(`ask.${word}`, values)}>
            <form
                id={form}
                dir={dir}
                className='worldx-form'
                onSubmit={(event) => {
                    event.preventDefault();
                    void go();
                }}
            >
                <div className='worldx-form-text'>
                    <p>{t(text, values)}</p>
                    {sizes.isLoading && <p className='worldx-counting'>{t('size.counting')}</p>}
                    {counts && sizes.data && <p>{t(sizes.data.whole ? 'size_is' : 'size.at_least', { size: bytes(sizes.data.total) })}</p>}
                    {keeps && <p>{keeps}</p>}
                </div>

                {what === 'import' && (
                    <>
                        <Field label={t('file')} note={t(linkTakesMore ? 'file_note_link' : 'file_note', limits)} trouble={tooLarge ? t(linkTakesMore ? 'file_large_link' : 'file_large', limits) : wrongFile ? t('file_wrong') : null}>
                            {(id, note) => (
                                <label className={`worldx-file${file ? ' worldx-file-set' : ''}`}>
                                    <input id={id} type='file' accept='.zip,.gz,.tgz' aria-describedby={note} disabled={busy} onChange={(event) => pick(event.target.files?.[0] ?? null)} />
                                    <bdi>{file ? file.name : t('file_choose')}</bdi>
                                    {file && <span className='worldx-number'>{bytes(file.size)}</span>}
                                </label>
                            )}
                        </Field>
                        {data.archives.length > 0 && !file && link === '' && (
                            <Field label={t('file_there')}>
                                {(id) => (
                                    <Select
                                        id={id}
                                        value={source}
                                        disabled={busy}
                                        onChange={(value) => {
                                            setSource(String(value));
                                            if (value && name === '') setName(fresh(bare(String(value))));
                                        }}
                                        options={[{ value: '', label: t('file_none') }, ...data.archives.map((one) => ({ value: one.name, label: `\u2068${one.name}\u2069 (${bytes(one.size)})${one.size > data.limits.chosen ? `, ${t('archive_large')}` : ''}`, textLabel: one.name, disabled: one.size > data.limits.chosen }))]}
                                    />
                                )}
                            </Field>
                        )}
                    </>
                )}

                {what === 'import' && data.links && !file && !source && (
                    <Field label={t('link')} note={t('link_note')} trouble={link.trim() !== '' && !/^https?:\/\/[^\s]+$/i.test(link.trim()) ? t('link_wrong') : null}>
                        {(id, note) => <Input id={id} aria-describedby={note} type='url' value={link} maxLength={2000} autoComplete='off' spellCheck={false} disabled={busy} dir='ltr' placeholder='https://example.com/world.zip' onChange={(event) => typed(event.currentTarget.value)} />}
                    </Field>
                )}

                {what === 'pick' && (
                    <fieldset className='worldx-choices'>
                        <legend>{t('pick_which')}</legend>
                        {choices.map((one) => (
                            <label key={one} className='worldx-choice'>
                                <input type='radio' name={`${form}-world`} checked={chosenWorld === one} disabled={busy} onChange={() => setChosenWorld(one)} />
                                <span>
                                    <strong>
                                        <bdi dir='ltr'>{one.slice(one.lastIndexOf('/') + 1)}</bdi>
                                    </strong>
                                    {one.includes('/') && (
                                        <small>
                                            <bdi dir='ltr'>{one}</bdi>
                                        </small>
                                    )}
                                </span>
                            </label>
                        ))}
                    </fieldset>
                )}

                {naming && (
                    <Field label={t('name')} note={t('name_note')} trouble={nameTrouble}>
                        {(id, note) => <Input id={id} aria-describedby={note} aria-invalid={nameTrouble !== null} value={name} maxLength={200} autoComplete='off' spellCheck={false} disabled={busy} dir='ltr' onChange={(event) => setName(event.currentTarget.value)} />}
                    </Field>
                )}

                {what === 'create' && (
                    <>
                        <Field label={t('seed')} note={t('seed_note')}>
                            {(id, note) => <Input id={id} aria-describedby={note} value={seed} maxLength={64} autoComplete='off' spellCheck={false} dir='ltr' onChange={(event) => setSeed(event.currentTarget.value)} />}
                        </Field>
                        <fieldset className='worldx-choices'>
                            <legend>{t('type')}</legend>
                            {types.map((one) => (
                                <label key={one} className='worldx-choice'>
                                    <input type='radio' name={`${form}-type`} checked={type === one} onChange={() => setType(one)} />
                                    <span>
                                        <strong>{t(`types.${one}`)}</strong>
                                        <small>{t(`types.${one}_text`)}</small>
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                        <div className='worldx-two'>
                            <Field label={t('facts.mode')}>{(id) => <Select id={id} value={mode} onChange={(value) => setMode(value as Mode)} options={modes.map((one) => ({ value: one, label: t(`modes.${one}`) }))} />}</Field>
                            <Field label={t('facts.difficulty')}>
                                {(id) => <Select id={id} value={hardcore ? 'hard' : difficulty} disabled={hardcore} onChange={(value) => setDifficulty(value as Difficulty)} options={difficulties.map((one) => ({ value: one, label: t(`difficulties.${one}`) }))} />}
                            </Field>
                        </div>
                        <Switch checked={structures} onChange={setStructures} label={t('structures')} description={t('structures_note')} controlPosition='end' />
                        <Switch checked={hardcore} onChange={setHardcore} label={t('facts.hardcore')} description={t('hardcore_note')} controlPosition='end' />
                    </>
                )}

                {what === 'import' && !file && data.archives.some((one) => one.size > data.limits.chosen) && <p className='worldx-note'>{t('archive_too_large', { size: bytes(data.limits.chosen) })}</p>}

                {newer && (
                    <div className='worldx-alarm'>
                        <p>{t('newer_text', versions)}</p>
                        <label className='worldx-check'>
                            <Checkbox checked={sure} onChange={setSure} />
                            <span>{t('newer_sure')}</span>
                        </label>
                    </div>
                )}
                {older && <p className='worldx-note'>{t('older_text', versions)}</p>}
                {fits && <p className='worldx-note worldx-fit'>{t(`fit.${fits}`)}</p>}
                {mustKeep && (!data.can.change || full(data)) && <p className='worldx-note'>{t('fit.needs_copy')}</p>}
                {fits === 'apart' && (
                    <label className='worldx-check'>
                        <Checkbox checked={agreed} onChange={setAgreed} />
                        <span>{t('fit.apart_sure')}</span>
                    </label>
                )}
                {what === 'switch' && world!.against === 'unknown' && <p className='worldx-note'>{t(!world!.facts?.version ? 'unknown_world' : !data.version ? 'unknown_server' : 'unknown_text', versions)}</p>}
                {what === 'switch' && data.can.change && (
                    <>
                        <Switch checked={first} onChange={setFirst} disabled={full(data) || mustKeep} label={t('copy_first')} description={full(data) ? t('full_short', { num: data.worlds.length, most: data.most }) : t('copy_first_note')} controlPosition='end' />
                        {first && (
                            <Field label={t('copy_name')} trouble={firstName !== '' ? wrong(firstName) : null}>
                                {(id, note) => <Input id={id} aria-describedby={note} value={firstName} maxLength={200} autoComplete='off' spellCheck={false} dir='ltr' onChange={(event) => setFirstName(event.currentTarget.value)} />}
                            </Field>
                        )}
                    </>
                )}

                {altered && (
                    <div className='worldx-alarm' role='alert'>
                        <p>{altered}</p>
                        <label className='worldx-check'>
                            <Checkbox checked={sure} onChange={setSure} />
                            <span>{t('altered_sure')}</span>
                        </label>
                    </div>
                )}
                {may && data.can.power && <Switch checked={pause} onChange={setPause} label={t('pause')} description={t('pause_note')} controlPosition='end' />}
                {must && !active && what !== 'create' && what !== 'switch' && <p className='worldx-note'>{t('pause_plugins')}</p>}
                {blocked ? (
                    <p className='worldx-alarm' role='alert'>
                        {t('no_power')}
                    </p>
                ) : stops ? (
                    <p className='worldx-note'>{t(what === 'create' ? 'restarts' : 'stops_server')}</p>
                ) : (
                    what === 'create' && <p className='worldx-note'>{t('starts')}</p>
                )}
                {percent !== null && (
                    <div className='worldx-sending' role='status'>
                        <div className='worldx-track' aria-hidden>
                            <span style={{ transform: `scaleX(${percent / 100})` }} />
                        </div>
                        {t(percent < 100 ? 'sending' : 'checking', { percent: Math.floor(percent) })}
                    </div>
                )}
                {failed && (
                    <p className='worldx-alarm' role='alert'>
                        {failed}
                    </p>
                )}
            </form>
            <Dialog.Footer>
                <Button.Text
                    className='worldx-plain'
                    disabled={busy && percent === null}
                    onClick={() => {
                        upload.current?.abort();
                        onClose();
                    }}
                >
                    {t('cancel')}
                </Button.Text>
                <Button type='submit' form={form} className='worldx-plain' color={dangerous.includes(what) ? 'red' : undefined} disabled={!ready} isLoading={busy}>
                    {t(`go.${what === 'import' && link.trim() !== '' ? 'link' : word}`)}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

const bare = (name: string) => name.replace(/\.(zip|tar\.gz|tgz)$/i, '');

export function Field({ label, note, trouble, children }: { label: string; note?: string; trouble?: string | null; children: (id: string, note?: string) => ReactNode }) {
    const id = useId();
    const below = trouble ?? note;
    return (
        <div className='worldx-field'>
            <label htmlFor={id}>{label}</label>
            {children(id, below ? `${id}-note` : undefined)}
            {below && (
                <small id={`${id}-note`} className={trouble ? 'worldx-wrong' : undefined}>
                    {below}
                </small>
            )}
        </div>
    );
}
