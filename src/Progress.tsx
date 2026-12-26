import { useState } from 'react';
import { Button, toast } from '@pterodactyl/sdk';
import { api, type Can, type Job, type PageData } from './api';
import type { Question } from './Ask';
import { ago, apart, bytes, count, dimensionName, stopped, useWords, type Say } from './words';

const needs: Partial<Record<Job['kind'], keyof Can>> = { switch: 'switch', pack: 'download', delete: 'delete', reset: 'delete', trim: 'delete' };

/** The sentence for something that is done, was done or did not work. */
export function sentence(t: Say, form: 'doing' | 'did' | 'failed', job: Job, locale: string): string {
    const part = job.part ? dimensionName(t, job.part) : '';
    // With a note nobody has seen the world yet, so it is not called made.
    const open = form === 'did' && job.kind === 'create' && job.note !== null && job.note !== 'mended';
    return t(open ? 'did.create_open' : `${form}.${job.kind}`, {
        name: apart(job.world),
        what: t(`things.${job.of ?? 'back'}`, { name: apart(job.world), part }),
        to: apart(job.to ?? ''),
        part,
        count: job.count === null ? '' : count(job.count, locale),
    });
}

/** What goes on right now. It goes on without this page. */
export function Progress({ job, server, can, onChange }: { job: Job; server: string; can: Can; onChange: () => void }) {
    const { t, locale, problem } = useWords();
    const [busy, setBusy] = useState(false);
    const cancel = async () => {
        setBusy(true);
        try {
            await api.post(server, '/cancel');
        } catch (error) {
            toast.error(problem(error));
        }
        setBusy(false);
        onChange();
    };
    return (
        <section className='worldx-box worldx-progress' aria-live='polite'>
            <div className='worldx-progress-head'>
                <h2>{job.step === 'mend' ? t('mending', { name: apart(job.world) }) : sentence(t, 'doing', job, locale)}</h2>
                <span className='worldx-number'>{job.percent}%</span>
            </div>
            <div className='worldx-track' role='progressbar' aria-valuenow={job.percent} aria-valuemin={0} aria-valuemax={100} aria-label={t(`steps.${job.step}`)}>
                <span style={{ transform: `scaleX(${job.percent / 100})` }} />
            </div>
            <div className='worldx-progress-foot'>
                <p className='worldx-quiet'>
                    {job.cancelling ? t('cancelling') : <Doing job={job} />} {t('goes_on')}
                </p>
                {job.cancel && !job.cancelling && can[needs[job.kind] ?? 'change'] && (
                    <Button color='grey' isSecondary isLoading={busy} onClick={() => void cancel()}>
                        {t('cancel')}
                    </Button>
                )}
            </div>
        </section>
    );
}

/** The step in words. A download says how much is there, which is the only true measure of it. */
function Doing({ job }: { job: Job }) {
    const { t } = useWords();
    if (job.step !== 'fetch') return <>{t(`steps.${job.step}`)}</>;
    if (job.waiting) return <>{t('steps.fetch_wait')}</>;
    return <>{job.size ? t('fetched_of', { got: apart(bytes(job.got ?? 0)), size: apart(bytes(job.size)) }) : t('steps.fetch')}</>;
}

const KEY = 'worldx:read';

/** How the last thing went, with what one may want next. Stays until it is put away, at most a day. */
export function Outcome({ job, server, data, onAsk }: { job: Job; server: string; id: string; data: PageData; onAsk: (question: Question) => void }) {
    const { t, locale, problem } = useWords();
    const [away, setAway] = useState(() => {
        try {
            return Number(localStorage.getItem(`${KEY}:${server}`));
        } catch {
            return 0;
        }
    });
    const [busy, setBusy] = useState(false);
    // By its end and not by its number: something that got stuck can end a second time.
    const ended = job.finished ? new Date(job.finished).getTime() : 0;
    const age = Date.now() - ended;
    if (away >= ended || age > 86_400_000 || (job.kind === 'look' && job.status === 'done')) return null;

    const put = () => {
        setAway(ended);
        try {
            localStorage.setItem(`${KEY}:${server}`, String(ended));
        } catch {
            // Then it is only gone until the page is opened again.
        }
    };
    const download = async () => {
        setBusy(true);
        try {
            window.location.assign(await api.link(server, job.id));
        } catch (error) {
            toast.error(problem(error));
        }
        setBusy(false);
    };
    const mended = job.note === 'mended';
    // These say that something is not known yet, not that something broke.
    const good = job.status === 'done' && (!job.note || ['mended', 'not_made', 'slow_start', 'no_answer', 'choose'].includes(job.note));
    const next = job.kind === 'create' || job.kind === 'switch' ? job.before : job.kind === 'import' || job.kind === 'link' || job.kind === 'copy' ? job.to : null;
    const world = next ? data.worlds.find((one) => one.folder === next && !one.active && one.facts) : undefined;
    return (
        <section className={`worldx-box worldx-outcome${good || job.status === 'cancelled' ? '' : ' worldx-outcome-bad'}`} role='status'>
            <div className='worldx-outcome-text'>
                <h2>{job.status === 'cancelled' ? t('cancelled') : mended ? t('mended', { name: apart(job.world) }) : job.choose ? t('pick_title') : sentence(t, job.status === 'done' ? 'did' : 'failed', job, locale)}</h2>
                {job.choose && <p>{t('pick_text', { num: count(job.choose.worlds.length, locale) })}</p>}
                {job.note && !mended && !job.choose && job.status !== 'cancelled' && <p>{stopped(t, job.note, job.detail)}</p>}
                {job.status === 'failed' && !['stuck', 'dropped', 'bin_part'].includes(job.note ?? '') && <p className='worldx-quiet'>{t('as_before')}</p>}
                {job.status === 'done' && job.cancelling && <p>{t('cancel_late')}</p>}
                {job.archive && <p className='worldx-quiet'>{t('archive_until', { size: bytes(job.archive.size ?? 0), when: ago(job.archive.until, locale) })}</p>}
                <p className='worldx-quiet'>{t('by', { name: apart(job.by), when: ago(job.finished ?? job.at, locale, t('just_now')) })}</p>
            </div>
            <div className='worldx-actions'>
                {job.archive && data.can.download && (
                    <Button isLoading={busy} onClick={() => void download()}>
                        {t('download')}
                    </Button>
                )}
                {job.choose && data.can.change && (
                    <Button onClick={() => onAsk({ what: 'pick', job })}>{t('pick_button')}</Button>
                )}
                {world && data.can.switch && (
                    <Button isSecondary onClick={() => onAsk({ what: 'switch', world })}>
                        {t(job.kind === 'create' || job.kind === 'switch' ? 'go_back_to' : 'do.switch', { name: apart(world.folder) })}
                    </Button>
                )}
                <Button color='grey' isSecondary onClick={put}>
                    {t('close')}
                </Button>
            </div>
        </section>
    );
}
