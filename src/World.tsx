import { useQuery } from '@tanstack/react-query';
import { Button, CopyOnClick, DropdownMenu, DropdownMenuItem } from '@pterodactyl/sdk';
import { ChevronDown } from 'lucide-react';
import type { ReactNode } from 'react';
import { api, full, type Part, type Sizes, type World } from './api';
import type { Shared } from './Page';
import { ago, bytes, count, dimensionName, exactly, useWords } from './words';

export function WorldCard({ world, shared }: { world: World; shared: Shared }) {
    const { t, locale, dir } = useWords();
    const { data, busy, ask, show, server } = shared;
    const { facts } = world;
    const { can } = data;
    const java = world.layout !== 'bedrock';
    const sizes = useQuery({ queryKey: ['worldx', server, 'sizes', world.folder], queryFn: () => api.sizes(server, world.folder), staleTime: 300_000, retry: false, enabled: java });
    const own = facts?.name && facts.name !== world.folder && world.layout !== 'bedrock' ? facts.name : null;
    const parts = (['nether', 'end', 'players'] as Part[]).filter((part) => (part === 'players' ? (sizes.data?.players ?? 0) > 0 : world.dimensions.includes(part)));
    const closed = data.download_closed;
    const more = java && (can.change || can.download || closed || can.delete);
    const items: ReactNode[] = [];
    if (can.change)
        items.push(
            <DropdownMenuItem key='rename' onClick={() => ask({ what: 'rename', world })}>
                {t('do.rename')}
            </DropdownMenuItem>,
            <DropdownMenuItem key='copy' disabled={full(data)} description={full(data) ? <span dir={dir}>{t('full_short', { num: data.worlds.length, most: data.most })}</span> : undefined} onClick={() => ask({ what: 'copy', world })}>
                {t('do.copy')}
            </DropdownMenuItem>
        );
    if (can.download || closed)
        items.push(
            <DropdownMenuItem key='pack' disabled={closed} description={closed ? <span dir={dir}>{t('download_closed')}</span> : undefined} onClick={() => ask({ what: 'pack', world })}>
                {t('do.pack')}
            </DropdownMenuItem>
        );
    if (can.delete) {
        for (const part of parts)
            items.push(
                <DropdownMenuItem key={part} onClick={() => ask({ what: 'reset', world, part })}>
                    {t(`do.reset_${part}`)}
                </DropdownMenuItem>
            );
        if (!world.active)
            items.push(
                <DropdownMenuItem key='delete' danger onClick={() => ask({ what: 'delete', world })}>
                    {t('do.delete')}
                </DropdownMenuItem>
            );
    }

    return (
        <section className={`worldx-box worldx-world${world.active ? ' worldx-world-active' : ''}`} aria-label={world.folder}>
            <header className='worldx-world-head'>
                <div className='worldx-world-names'>
                    <h2 className='worldx-world-name'>
                        <bdi>{java ? world.folder : (facts?.name ?? world.folder)}</bdi>
                    </h2>
                    {world.active && (
                        <p className='worldx-world-state'>
                            <span aria-hidden className={`worldx-dot${data.state === 'running' ? ' worldx-dot-on' : ''}`} />
                            {t(data.state === 'running' ? 'active_running' : 'active_off')}
                        </p>
                    )}
                    {own && <p className='worldx-quiet'>{t('own_name', { name: `\u2068${own}\u2069` })}</p>}
                    {!java && <p className='worldx-quiet'>{t('bedrock')}</p>}
                </div>
                <div className='worldx-actions'>
                    {java && !world.active && can.switch && facts && (
                        <Button isSecondary disabled={busy} onClick={() => ask({ what: 'switch', world })}>
                            {t('do.switch')}
                        </Button>
                    )}
                    {java && facts && (
                        <Button color='grey' isSecondary onClick={() => show({ what: 'settings', world: world.folder })}>
                            {t('do.settings')}
                        </Button>
                    )}
                    {java && data.map && (
                        <Button color='grey' isSecondary onClick={() => show({ what: 'map', world: world.folder })}>
                            {t('do.map')}
                        </Button>
                    )}
                    {!java && (can.download || closed) && (
                        <Button color='grey' isSecondary disabled={busy || closed} onClick={() => ask({ what: 'pack', world })}>
                            {t('do.pack')}
                        </Button>
                    )}
                    {more && items.length > 0 && !busy && (
                        <DropdownMenu
                            triggerClassName='worldx-more'
                            className='worldx-menu'
                            triggerContent={
                                <>
                                    {t('more')}
                                    <ChevronDown aria-hidden size={16} />
                                </>
                            }
                        >
                            {items}
                        </DropdownMenu>
                    )}
                </div>
            </header>
            {!java && closed && <p className='worldx-quiet'>{t('download_closed')}</p>}
            {world.fits && <p className='worldx-quiet worldx-fit'>{t(world.active && (world.fits === 'carry' || world.fits === 'keep') ? `fit.active_${world.fits}` : `fit.${world.fits}`)}</p>}
            {facts ? (
                <dl className='worldx-facts'>
                    <Fact name={t('facts.version')}>
                        {facts.version ? <bdi>{facts.version}</bdi> : t('unknown')}
                        {!world.active && (world.against === 'newer' || world.against === 'older') && <small className={world.against === 'newer' ? 'worldx-warn' : undefined}>{t(`against.${world.against}`)}</small>}
                    </Fact>
                    <Fact name={t('facts.played')}>{facts.played ? <time dateTime={new Date(facts.played * 1000).toISOString()} title={exactly(facts.played * 1000, locale)}>{ago(facts.played * 1000, locale)}</time> : t('unknown')}</Fact>
                    <Fact name={t('facts.mode')}>
                        {facts.mode ? t(`modes.${facts.mode}`) : t('unknown')}
                        {facts.hardcore && <small>{t('facts.hardcore')}</small>}
                    </Fact>
                    <Fact name={t('facts.difficulty')}>{facts.difficulty ? t(`difficulties.${facts.difficulty}`) : t('unknown')}</Fact>
                    <Fact name={t('facts.seed')}>
                        {facts.seed ? (
                            <CopyOnClick text={facts.seed}>
                                <button type='button' className='worldx-seed' dir='ltr' title={t('copy_seed')}>
                                    {facts.seed}
                                </button>
                            </CopyOnClick>
                        ) : (
                            t('unknown')
                        )}
                        {facts.flat && <small>{t('types.flat')}</small>}
                    </Fact>
                </dl>
            ) : (
                <p className='worldx-note' role='status'>
                    {t('damaged')}
                </p>
            )}
            {java && <Space sizes={sizes.data} failed={sizes.isError} dimensions={world.dimensions} />}
        </section>
    );
}

function Fact({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className='worldx-fact'>
            <dt>{name}</dt>
            <dd>{children}</dd>
        </div>
    );
}

/** How the size is spread, as one bar with a part for each dimension. */
function Space({ sizes, failed, dimensions }: { sizes?: Sizes; failed: boolean; dimensions: string[] }) {
    const { t, locale } = useWords();
    if (failed) return <p className='worldx-quiet'>{t('size.failed')}</p>;
    if (!sizes) return <p className='worldx-quiet worldx-counting'>{t('size.counting')}</p>;
    const all = dimensions.map((name) => ({ name, ...(sizes.dimensions[name] ?? { size: 0, regions: 0, old: 0, old_size: 0 }) })).filter((one) => one.size > 0);
    const rest = Math.max(0, sizes.total - all.reduce((sum, one) => sum + one.size, 0));
    const old = all.reduce((sum, one) => sum + one.old, 0);
    const share = (size: number) => `${Math.max(0.6, (100 * size) / Math.max(1, sizes.total))}%`;
    return (
        <div className='worldx-space'>
            <div className='worldx-bar' aria-hidden>
                {all.map((one, index) => (
                    <span key={one.name} className={`worldx-share worldx-share-${Math.min(index, 3)}`} style={{ flexBasis: share(one.size) }} />
                ))}
                {rest > 0 && <span className='worldx-share worldx-share-rest' style={{ flexBasis: share(rest) }} />}
            </div>
            <ul className='worldx-shares'>
                <li className='worldx-total'>{t(sizes.whole ? 'size.total' : 'size.at_least', { size: bytes(sizes.total) })}</li>
                {all.map((one, index) => (
                    <li key={one.name}>
                        <span aria-hidden className={`worldx-key worldx-share-${Math.min(index, 3)}`} />
                        <bdi>{dimensionName(t, one.name)}</bdi> <span className='worldx-number'>{bytes(one.size)}</span>
                    </li>
                ))}
                {rest > 0 && (
                    <li>
                        <span aria-hidden className='worldx-key worldx-share-rest' />
                        {t('size.rest')} <span className='worldx-number'>{bytes(rest)}</span>
                    </li>
                )}
            </ul>
            {(old > 0 || sizes.players > 0) && (
                <p className='worldx-quiet'>
                    {sizes.players > 0 && <span>{t('size.players', { count: count(sizes.players, locale) })}</span>}
                    {old > 0 && <span>{t('size.old', { count: count(old, locale), size: bytes(all.reduce((sum, one) => sum + one.old_size, 0)) })}</span>}
                </p>
            )}
        </div>
    );
}
