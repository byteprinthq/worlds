import { useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Button, Input, NumberInput, Select, Switch, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { ArrowLeft } from 'lucide-react';
import { api, type Difficulty, type Mode, type Weather, type Wishes, type World } from './api';
import { Field, difficulties, modes } from './Ask';
import type { Shared } from './Page';
import { apart, useWords } from './words';
import { sure } from './step';

/** The rules people change most, by the names they had and have. */
const usual: Record<string, string> = {
    keepinventory: 'keep_inventory',
    keep_inventory: 'keep_inventory',
    mobgriefing: 'mob_griefing',
    mob_griefing: 'mob_griefing',
    dodaylightcycle: 'advance_time',
    advance_time: 'advance_time',
    doweathercycle: 'advance_weather',
    advance_weather: 'advance_weather',
    domobspawning: 'spawn_mobs',
    spawn_mobs: 'spawn_mobs',
    pvp: 'pvp',
    doimmediaterespawn: 'immediate_respawn',
    immediate_respawn: 'immediate_respawn',
    playerssleepingpercentage: 'players_sleeping_percentage',
    players_sleeping_percentage: 'players_sleeping_percentage',
    randomtickspeed: 'random_tick_speed',
    random_tick_speed: 'random_tick_speed',
};
const known = (name: string): string | undefined => usual[name.replace(/^minecraft:/, '').toLowerCase()];
const readable = (name: string) => {
    const text = name
        .replace(/^minecraft:/, '')
        .replace(/_/g, ' ')
        .replace(/([a-z])([A-Z])/g, '$1 $2')
        .toLowerCase();
    return text.charAt(0).toUpperCase() + text.slice(1);
};
const times = [
    [1000, 'day'],
    [6000, 'noon'],
    [13000, 'night'],
    [18000, 'midnight'],
] as const;

export function Settings({ world, shared }: { world: World; shared: Shared }) {
    const { t, problem } = useWords();
    const client = useQueryClient();
    const { data, busy, server } = shared;
    const facts = world.facts!;
    const [wishes, setWishes] = useState<Wishes>({});
    const [saved, setSaved] = useState<Wishes>({});
    const [search, setSearch] = useState('');
    const [sending, setSending] = useState(false);
    const live = data.state === 'running';
    const off = data.state === 'offline';
    const why = !data.can.change ? 'settings_right' : off ? null : !world.active ? 'settings_other' : !live ? 'settings_wait' : !data.can.console ? 'settings_console' : null;
    const locked = why !== null || busy;
    const open = (what: string) => !locked && (off ? facts.open.includes(what) : what !== 'hardcore');
    // What was sent counts until the server has written it down.
    const now = { ...facts, ...saved, rules: { ...facts.rules, ...saved.rules } };
    const wish = (next: Wishes) => setWishes((all) => ({ ...all, ...next }));
    const [x, y, z] = wishes.spawn ?? now.spawn ?? [0, 64, 0];
    const place = (at: number, value: number | null) => wish({ spawn: [x, y, z].map((one, n) => (n === at ? (value ?? 0) : one)) });
    const changes = Object.keys(wishes).filter((key) => key !== 'rules').length + Object.keys(wishes.rules ?? {}).length;
    useNavigationBlocker(changes > 0, { confirm: sure(t('leave_page')) });

    const save = async () => {
        setSending(true);
        try {
            const { by } = await api.settings(server, world.folder, wishes);
            toast.success(t(by === 'file' ? 'saved_file' : 'saved_console'));
            setSaved({ ...saved, ...wishes, rules: { ...saved.rules, ...wishes.rules } });
            setWishes({});
            void client.invalidateQueries({ queryKey: ['worldx', server, 'page'] });
        } catch (error) {
            toast.error(problem(error));
        }
        setSending(false);
    };

    const all = Object.entries(facts.rules);
    const wanted = search.trim().toLowerCase().replace(/[ _]+/g, '');
    const shown = all
        .filter(([name]) => !wanted || (name + (known(name) ? t(`rules.${known(name)}`) : '')).toLowerCase().replace(/[ _]+/g, '').includes(wanted))
        .sort(([a], [b]) => Number(known(b) !== undefined) - Number(known(a) !== undefined) || a.localeCompare(b));
    const setRule = (name: string, value: boolean | number) =>
        setWishes((before) => {
            const { [name]: _, ...rest } = before.rules ?? {};
            const rules = value === now.rules[name] ? rest : { ...rest, [name]: value };
            const { rules: __, ...others } = before;
            return Object.keys(rules).length ? { ...others, rules } : others;
        });

    return (
        <div className='worldx-view'>
            <Back shared={shared} title={t('settings_of', { name: apart(world.folder) })} />
            <p className={why ? 'worldx-note' : 'worldx-quiet'} role={why ? 'status' : undefined}>
                {t(why ?? (off ? 'settings_off' : 'settings_live'))}
            </p>
            <form
                className='worldx-settings'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (changes) void save();
                }}
            >
                <section className='worldx-box worldx-grid'>
                    <Field label={t('facts.difficulty')}>
                        {(id) => <Select id={id} value={wishes.difficulty ?? now.difficulty} disabled={!open('difficulty')} onChange={(value) => wish({ difficulty: value as Difficulty })} options={difficulties.map((one) => ({ value: one, label: t(`difficulties.${one}`) }))} />}
                    </Field>
                    <Field label={t('default_mode')} note={t('default_mode_note')}>
                        {(id) => <Select id={id} value={wishes.mode ?? now.mode} disabled={!open('mode')} onChange={(value) => wish({ mode: value as Mode })} options={modes.map((one) => ({ value: one, label: t(`modes.${one}`) }))} />}
                    </Field>
                    <Field label={t('time')} note={off && !facts.open.includes('time') ? t('time_closed') : undefined}>
                        {(id) => (
                            <Select
                                id={id}
                                value={wishes.time ?? ''}
                                disabled={!open('time')}
                                onChange={(value) => (value === '' ? setWishes(({ time: _, ...rest }) => rest) : wish({ time: Number(value) }))}
                                options={[{ value: '', label: t('as_it_is') }, ...times.map(([value, name]) => ({ value, label: t(`times.${name}`) }))]}
                            />
                        )}
                    </Field>
                    <Field label={t('weather')}>
                        {(id) => <Select id={id} value={wishes.weather ?? now.weather} disabled={!open('weather')} onChange={(value) => wish({ weather: value as Weather })} options={(['clear', 'rain', 'thunder'] as Weather[]).map((one) => ({ value: one, label: t(`weathers.${one}`) }))} />}
                    </Field>
                    <fieldset className='worldx-spawn'>
                        <legend>{t('spawn')}</legend>
                        <div>
                            {(['X', 'Y', 'Z'] as const).map((axis, n) => (
                                <label key={axis}>
                                    <span>{axis}</span>
                                    <NumberInput aria-label={`${t('spawn')} ${axis}`} value={[x, y, z][n]} min={n === 1 ? -2032 : -29_999_984} max={n === 1 ? 2031 : 29_999_984} disabled={!open('spawn')} onValueChange={(value) => place(n, value)} />
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <div className='worldx-wide'>
                        <Switch checked={wishes.hardcore ?? now.hardcore ?? false} onChange={(value) => wish({ hardcore: value })} disabled={!open('hardcore')} label={t('facts.hardcore')} description={t(live ? 'hardcore_off' : 'hardcore_note')} controlPosition='end' />
                    </div>
                </section>
                <section className='worldx-part' aria-labelledby='worldx-rules'>
                    <h2 id='worldx-rules'>{t('game_rules')}</h2>
                    {all.length === 0 ? (
                        <p className='worldx-quiet'>{t('rules_none')}</p>
                    ) : (
                        <>
                            <Input type='search' aria-label={t('rules_search')} placeholder={t('rules_search')} value={search} onChange={(event) => setSearch(event.currentTarget.value)} />
                            {shown.length === 0 ? (
                                <p className='worldx-quiet'>{t('rules_missing')}</p>
                            ) : (
                                <ul className='worldx-box worldx-rows worldx-rules'>
                                    {shown.map(([name]) => {
                                        const value = wishes.rules?.[name] ?? now.rules[name];
                                        const changed = wishes.rules?.[name] !== undefined;
                                        const label = known(name) ? t(`rules.${known(name)}`) : readable(name);
                                        return (
                                            <li key={name} className={changed ? 'worldx-changed' : undefined}>
                                                <div className='worldx-row-text'>
                                                    <span lang={known(name) ? undefined : 'en'}>{label}</span>
                                                    <bdi className='worldx-id' dir='ltr'>
                                                        {name}
                                                    </bdi>
                                                </div>
                                                {typeof value === 'boolean' ? (
                                                    <Switch checked={value} disabled={!open('rules')} aria-label={label} onChange={(next) => setRule(name, next)} />
                                                ) : (
                                                    <div className='worldx-rule-number'>
                                                        <NumberInput aria-label={label} value={value} min={-2_147_483_647} max={2_147_483_647} disabled={!open('rules')} onValueChange={(next) => next !== null && setRule(name, next)} />
                                                    </div>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </>
                    )}
                </section>
                {changes > 0 && (
                    <div className='worldx-savebar'>
                        <span className='worldx-number'>{t('changes', { count: changes })}</span>
                        <div className='worldx-actions'>
                            <Button color='grey' isSecondary disabled={sending} onClick={() => setWishes({})}>
                                {t('discard')}
                            </Button>
                            <Button type='submit' disabled={locked} isLoading={sending}>
                                {t('save')}
                            </Button>
                        </div>
                    </div>
                )}
            </form>
        </div>
    );
}

export function Back({ shared, title }: { shared: Shared; title: string }) {
    const { t } = useWords();
    return (
        <header className='worldx-view-head'>
            <button type='button' className='worldx-back' onClick={() => shared.show({ what: 'list' })}>
                <ArrowLeft aria-hidden size={18} className='worldx-turn' />
                {t('all_worlds')}
            </button>
            <h2>{title}</h2>
        </header>
    );
}
