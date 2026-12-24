import { useEffect, useMemo, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Spinner, toast } from '@pterodactyl/sdk';
import { api, type MapData, type RegionFacts, type World } from './api';
import { Trouble, type Shared } from './Page';
import { Back } from './Settings';
import { apart, bytes, count, dimensionName, stopped, useWords, type Say } from './words';

/** The world from above, and which parts nobody was in. */
export function Map({ world, shared }: { world: World; shared: Shared }) {
    const { t, locale, problem } = useWords();
    const client = useQueryClient();
    const { server, data, busy, ask } = shared;
    const [dimension, setDimension] = useState(world.dimensions[0] ?? 'overworld');
    const [limit, setLimit] = useState<number | null>(null);
    const [zoom, setZoom] = useState(1);
    const [starting, setStarting] = useState(false);
    const map = useQuery({ queryKey: ['worldx', server, 'map', world.folder, dimension], queryFn: () => api.map(server, world.folder, dimension) });
    const facts = map.data;
    const picture = usePicture(server, world.folder, dimension, facts?.picture ?? null);

    const read = async () => {
        setStarting(true);
        try {
            await api.post(server, '/look', { world: world.folder, dimension });
            await client.invalidateQueries({ queryKey: ['worldx', server] });
        } catch (error) {
            toast.error(problem(error));
        }
        setStarting(false);
    };
    const going = facts && limit !== null && !facts.refused ? facts.regions.filter(([, , , ticks, safe]) => ticks >= 0 && ticks <= limit && !safe) : [];
    const size = going.reduce((sum, one) => sum + one[2], 0);
    const missing = facts ? facts.files - facts.read : 0;

    return (
        <div className='worldx-view'>
            <Back shared={shared} title={t('map_of', { name: apart(world.folder) })} />
            {world.dimensions.length > 1 && (
                <div className='worldx-picks' role='group' aria-label={t('dimension')}>
                    {world.dimensions.map((one) => (
                        <button
                            key={one}
                            type='button'
                            className='worldx-pick'
                            aria-pressed={dimension === one}
                            onClick={() => {
                                setDimension(one);
                                setLimit(null);
                                setZoom(1);
                            }}
                        >
                            <bdi>{dimensionName(t, one)}</bdi>
                        </button>
                    ))}
                </div>
            )}
            {map.isPending ? (
                <div className='worldx-wait' role='status'>
                    <Spinner size='large' />
                </div>
            ) : !facts ? (
                <Trouble text={problem(map.error)} again={() => void map.refetch()} />
            ) : facts.files === 0 ? (
                <p className='worldx-box worldx-quiet'>{t('map_empty')}</p>
            ) : (
                <>
                    {missing > 0 && (
                        <div className='worldx-box worldx-unread'>
                            <p>{facts.files > facts.most ? stopped(t, 'many_regions', count(facts.most, locale)) : t(facts.seen ? 'map_changed' : 'map_unread', { count: count(missing, locale) })}</p>
                            {data.can.change && facts.files <= facts.most && (
                                <Button disabled={busy} isLoading={starting} onClick={() => void read()}>
                                    {t('map_read')}
                                </Button>
                            )}
                        </div>
                    )}
                    {facts.regions.length > 0 && (
                        <>
                            <Field facts={facts} picture={picture} limit={limit} zoom={zoom} setZoom={setZoom} />
                            {data.can.delete && (
                                <section className='worldx-box worldx-trim' aria-labelledby='worldx-trim'>
                                    <h3 id='worldx-trim'>{t('trim')}</h3>
                                    <p className='worldx-quiet'>{t('trim_text')}</p>
                                    {facts.refused ? (
                                        <p className='worldx-note'>{stopped(t, facts.refused, null)}</p>
                                    ) : (
                                        <>
                                            <div className='worldx-picks' role='group' aria-label={t('trim_who')}>
                                                {[null, ...facts.limits].map((one) => (
                                                    <button key={String(one)} type='button' className='worldx-pick' aria-pressed={limit === one} onClick={() => setLimit(one)}>
                                                        {one === null ? t('trim_off') : one === 0 ? t('trim_never') : t('trim_under', { count: one / 1200 })}
                                                    </button>
                                                ))}
                                            </div>
                                            {limit !== null && (
                                                <div className='worldx-trim-foot'>
                                                    <p className='worldx-number'>{going.length ? t('trim_found', { count: count(going.length, locale), size: bytes(size) }) : t('trim_none')}</p>
                                                    {going.length > 0 && (
                                                        <Button color='red' disabled={busy} onClick={() => ask({ what: 'trim', world, dimension, limit, regions: going.map((one): [number, number] => [one[0], one[1]]), size })}>
                                                            {t('go.trim')}
                                                        </Button>
                                                    )}
                                                </div>
                                            )}
                                        </>
                                    )}
                                </section>
                            )}
                        </>
                    )}
                </>
            )}
        </div>
    );
}

/** Fetched and not linked, so that the panel's own sign-in goes with it. */
function usePicture(server: string, world: string, dimension: string, key: string | null): string | null {
    const { data } = useQuery({ queryKey: ['worldx-picture', server, world, dimension, key], queryFn: () => api.picture(server, world, dimension), enabled: key !== null, staleTime: Infinity, gcTime: 60_000, retry: false });
    const [url, setUrl] = useState<string | null>(null);
    useEffect(() => {
        if (!data || key === null) return setUrl(null);
        const made = URL.createObjectURL(data);
        setUrl(made);
        return () => URL.revokeObjectURL(made);
    }, [data, key]);
    return url;
}

const stay = (t: Say, ticks: number, locale: string) => (ticks < 0 ? t('stay_unsure') : ticks === 0 ? t('stay_never') : ticks < 1200 ? t('stay_short') : ticks < 72_000 ? t('stay_minutes', { count: count(Math.floor(ticks / 1200), locale) }) : t('stay_hours', { count: count(Math.floor(ticks / 72_000), locale) }));

function Field({ facts, picture, limit, zoom, setZoom }: { facts: MapData; picture: string | null; limit: number | null; zoom: number; setZoom: (zoom: number) => void }) {
    const { t, locale } = useWords();
    const [at, setAt] = useState<RegionFacts | null>(null);
    const edge = useMemo(() => {
        const xs = facts.regions.map(([x]) => x);
        const zs = facts.regions.map(([, z]) => z);
        const min = (all: number[]) => all.reduce((a, b) => Math.min(a, b));
        const max = (all: number[]) => all.reduce((a, b) => Math.max(a, b));
        return { x: min(xs), z: min(zs), wide: max(xs) - min(xs) + 1, high: max(zs) - min(zs) + 1 };
    }, [facts.regions]);
    const gap = picture ? 0 : 0.06;
    const state = ([, , , ticks, safe]: RegionFacts) => (safe ? 'safe' : ticks < 0 ? 'unsure' : limit !== null && ticks <= limit ? 'goes' : 'stays');
    return (
        <section className='worldx-map'>
            <div className='worldx-map-frame' dir='ltr' tabIndex={0} role='region' aria-label={t('map')}>
                <div className='worldx-map-inner' style={{ aspectRatio: `${edge.wide} / ${edge.high}`, width: `min(${100 * zoom}%, ${(picture ? 34 * (edge.wide / edge.high) : Math.min(5 * edge.wide, 34 * (edge.wide / edge.high))) * zoom}rem)` }} onPointerLeave={() => setAt(null)}>
                    {picture && <img src={picture} alt={t('map_picture')} draggable={false} />}
                    <svg viewBox={`0 0 ${edge.wide} ${edge.high}`} preserveAspectRatio='none' aria-hidden className={picture ? 'worldx-over' : 'worldx-bare'} data-choosing={limit !== null}>
                        {facts.regions.map((one) => (
                            <rect key={`${one[0]}.${one[1]}`} x={one[0] - edge.x + gap} y={one[1] - edge.z + gap} width={1 - 2 * gap} height={1 - 2 * gap} rx={gap} className={`worldx-region worldx-region-${state(one)}${at === one ? ' worldx-region-at' : ''}`} onPointerEnter={() => setAt(one)} onPointerDown={() => setAt(one)} />
                        ))}
                    </svg>
                </div>
            </div>
            <div className='worldx-map-foot'>
                <p className='worldx-quiet worldx-number' role='status'>
                    {at ? t('map_at', { from: `\u2066${at[0] * 512}, ${at[1] * 512}\u2069`, to: `\u2066${at[0] * 512 + 511}, ${at[1] * 512 + 511}\u2069`, stay: stay(t, at[3], locale), size: bytes(at[2]) }) : t(picture ? 'map_hint' : 'map_plain')}
                </p>
                <div className='worldx-actions'>
                    <Button color='grey' isSecondary disabled={zoom <= 1} onClick={() => setZoom(zoom / 2)}>
                        {t('smaller')}
                    </Button>
                    <Button color='grey' isSecondary disabled={zoom >= 8} onClick={() => setZoom(zoom * 2)}>
                        {t('larger')}
                    </Button>
                </div>
            </div>
            <ul className='worldx-legend'>
                {limit !== null && (
                    <li>
                        <span aria-hidden className='worldx-key worldx-key-goes' />
                        {t('legend.goes')}
                    </li>
                )}
                <li>
                    <span aria-hidden className='worldx-key worldx-key-safe' />
                    {t('legend.safe')}
                </li>
                {facts.regions.some((one) => one[3] < 0) && (
                    <li>
                        <span aria-hidden className='worldx-key worldx-key-unsure' />
                        {t('legend.unsure')}
                    </li>
                )}
            </ul>
        </section>
    );
}
