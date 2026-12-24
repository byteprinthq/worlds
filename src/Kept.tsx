import { Button } from '@pterodactyl/sdk';
import { full, type Job } from './api';
import type { Shared } from './Page';
import { sentence } from './Progress';
import { ago, apart, count, dimensionName, exactly, stopped, useWords } from './words';

/** What was taken away and can come back. */
export function Kept({ shared }: { shared: Shared; onChange: () => void }) {
    const { t, locale } = useWords();
    const { data, busy, ask } = shared;
    return (
        <section className='worldx-part' aria-labelledby='worldx-kept'>
            <h2 id='worldx-kept'>{t('kept')}</h2>
            <p className='worldx-quiet'>{t('kept_text')}</p>
            <ul className='worldx-box worldx-rows'>
                {data.kept.map((one) => (
                    <li key={one.id}>
                        <div className='worldx-row-text'>
                            <strong>{t(`keeps.${one.kind}`, { name: apart(one.world), part: one.part ? dimensionName(t, one.part) : '', count: count(one.count, locale) })}</strong>
                            <span className='worldx-quiet'>
                                <time dateTime={one.at} title={exactly(one.at, locale)}>
                                    {t('by', { name: apart(one.by), when: ago(one.at, locale, t('just_now')) })}
                                </time>{' '}
                                {one.until && t('gone_when', { when: ago(one.until, locale) })}
                            </span>
                            {data.can.change && one.kind === 'delete' && full(data) && <span className='worldx-why'>{t('full_short', { num: data.worlds.length, most: data.most })}</span>}
                        </div>
                        <div className='worldx-actions'>
                            {data.can.change && (
                                <Button color='grey' isSecondary disabled={busy || (one.kind === 'delete' && full(data))} onClick={() => ask({ what: 'back', kept: one })}>
                                    {t('go.back')}
                                </Button>
                            )}
                            {data.can.delete && (
                                <Button color='grey' isSecondary disabled={busy} onClick={() => ask({ what: 'forget', kept: one })}>
                                    {t('go.forget')}
                                </Button>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** What could not be put back. It stays until somebody decides. */
export function Stuck({ shared }: { shared: Shared }) {
    const { t, locale } = useWords();
    const { data, busy, ask } = shared;
    return (
        <section className='worldx-part' aria-labelledby='worldx-stuck'>
            <h2 id='worldx-stuck'>{t('stuck')}</h2>
            <p className='worldx-quiet'>{t('stuck_text')}</p>
            <ul className='worldx-box worldx-rows worldx-stuck'>
                {data.stuck.map((one) => (
                    <li key={one.id}>
                        <div className='worldx-row-text'>
                            <strong>{t(`failed.${one.kind}`, { name: apart(one.world), to: '', part: one.part ? dimensionName(t, one.part) : '', count: '' })}</strong>
                            {one.why && <span>{stopped(t, one.why, one.detail)}</span>}
                            <time className='worldx-quiet' dateTime={one.at} title={exactly(one.at, locale)}>
                                {t('by', { name: apart(one.by), when: ago(one.at, locale, t('just_now')) })}
                            </time>
                        </div>
                        <div className='worldx-actions'>
                            {data.can.change && (
                                <Button color='grey' isSecondary disabled={busy} onClick={() => ask({ what: 'mend', stuck: one })}>
                                    {t(one.half ? 'go.tidy' : 'go.mend')}
                                </Button>
                            )}
                            {data.can.delete && !one.half && (
                                <Button color='grey' isSecondary disabled={busy} onClick={() => ask({ what: 'drop', stuck: one })}>
                                    {t('go.drop')}
                                </Button>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

export function History({ history }: { history: Job[] }) {
    const { t, locale } = useWords();
    return (
        <details className='worldx-part worldx-history'>
            <summary>{t('history')}</summary>
            <ul className='worldx-box worldx-rows'>
                {history.map((job) => (
                    <li key={job.id}>
                        <div className='worldx-row-text'>
                            <span>{job.note === 'mended' ? t('mended', { name: apart(job.world) }) : job.status === 'done' ? sentence(t, 'did', job, locale) : sentence(t, 'failed', job, locale)}</span>
                            <span className='worldx-quiet'>
                                {job.note && job.note !== 'mended' && <>{stopped(t, job.note, job.detail)} </>}
                                <time dateTime={job.at} title={exactly(job.at, locale)}>
                                    {t('by', { name: apart(job.by), when: ago(job.at, locale, t('just_now')) })}
                                </time>
                            </span>
                        </div>
                    </li>
                ))}
            </ul>
        </details>
    );
}
