import { useEffect, useRef, useState } from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, PageHeading, ServerContentBlock, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { api, full, type Job, type PageData } from './api';
import { Ask, type Question } from './Ask';
import { History, Kept, Stuck } from './Kept';
import { Map } from './Map';
import { Outcome, Progress } from './Progress';
import { Settings } from './Settings';
import { useWords } from './words';
import { WorldCard } from './World';
import { useStep } from './step';
import Credit from './Credit';

export interface Shared {
    server: string;
    data: PageData;
    /** Something is being done: nothing else can begin. */
    busy: boolean;
    ask: (question: Question) => void;
    show: (view: View) => void;
}
export type View = { what: 'list' } | { what: 'settings' | 'map'; world: string };

export default function Page() {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, dir, silent, lost, problem } = useWords();
    const client = useQueryClient();
    const [view, setView] = useStep<View>({ what: 'list' }, (one) => (one.what === 'list' ? '' : `${one.what}-${one.world}`), (name) => {
        const [, what, world] = /^(settings|map)-(.+)$/.exec(name) ?? [];
        return world ? { what: what as 'settings' | 'map', world } : undefined;
    });
    const [question, setQuestion] = useState<Question | null>(null);
    const top = useRef<HTMLDivElement>(null);

    const page = useQuery({ queryKey: ['worldx', uuid, 'page'], queryFn: () => api.page(uuid), placeholderData: keepPreviousData, refetchInterval: 60_000 });
    const running = page.data?.job ?? null;
    // Another person may have begun something, so this is asked now and then even when nothing goes on here.
    const now = useQuery({ queryKey: ['worldx', uuid, 'now'], queryFn: () => api.now(uuid), enabled: page.data !== undefined, refetchInterval: (query) => (query.state.data?.job ? 2000 : 15_000) });
    const job: Job | null = now.data && now.dataUpdatedAt > page.dataUpdatedAt ? now.data.job : running;
    const history = now.data && now.dataUpdatedAt > page.dataUpdatedAt ? now.data.history : (page.data?.history ?? []);

    // When something is over, everything may be different.
    const last = useRef<number | null>(null);
    // Until the list has been read again it shows how things were: nothing can be begun from it then.
    const [ended, setEnded] = useState(0);
    const settling = page.isFetching && page.dataUpdatedAt < ended;
    useEffect(() => {
        if (last.current !== null && last.current !== job?.id) {
            setEnded(Date.now());
            void client.invalidateQueries({ queryKey: ['worldx', uuid] });
        }
        last.current = job?.id ?? null;
    }, [job?.id, client, uuid]);

    const refresh = () => client.invalidateQueries({ queryKey: ['worldx', uuid] });
    const show = (next: View) => {
        setView(next);
        top.current?.scrollIntoView({ block: 'start' });
    };

    const data = page.data;
    const world = view.what === 'list' ? undefined : data?.worlds.find((one) => one.folder === view.world);
    const shared: Shared | null = data ? { server: uuid, data, busy: job !== null || settling, ask: setQuestion, show } : null;
    const empty = data?.worlds.length === 0;
    // How making the world went is said once, not a second time below.
    const told = history[0]?.kind === 'create' && history[0].note === 'not_made' && history[0].to === data?.active && Date.now() - new Date(history[0].finished ?? 0).getTime() < 600_000;

    if (silent || lost)
        return (
            <ServerContentBlock title={document.title}>
                <div dir={dir} className='worldx-page'>
                    {lost ? (
                        <div role='alert' className='worldx-box worldx-trouble'>
                            <p>{lost.fault}</p>
                            <Button color='grey' isSecondary onClick={lost.retry}>
                                {lost.again}
                            </Button>
                        </div>
                    ) : (
                        <div className='worldx-wait'>
                            <Spinner size='large' />
                        </div>
                    )}
                </div>
            </ServerContentBlock>
        );

    return (
        <ServerContentBlock title={t('title')}>
            <div ref={top} dir={dir} className='worldx-page'>
                <PageHeading
                    title={t('title')}
                    description={t('about')}
                    actions={
                        data?.can.change && view.what === 'list' ? (
                            <div className='worldx-actions'>
                                <Button color='grey' isSecondary disabled={job !== null || settling || full(data)} onClick={() => setQuestion({ what: 'import' })}>
                                    {t('do.import')}
                                </Button>
                                {data.can.switch && data.can.power && (
                                    <Button disabled={job !== null || settling || full(data)} onClick={() => setQuestion({ what: 'create' })}>
                                        {t('do.create')}
                                    </Button>
                                )}
                            </div>
                        ) : undefined
                    }
                />
                {page.isPending ? (
                    <div className='worldx-wait' role='status'>
                        <Spinner size='large' />
                        <span>{t('reading')}</span>
                    </div>
                ) : !data || !shared ? (
                    <Trouble text={problem(page.error)} again={() => void page.refetch()} />
                ) : (
                    <>
                        {job ? <Progress job={job} server={uuid} can={data.can} onChange={() => void now.refetch()} /> : history[0] && (view.what === 'list' || (view.what === 'map' && ['look', 'trim'].includes(history[0].kind))) && <Outcome job={history[0]} server={uuid} id={identifier} data={data} onAsk={setQuestion} />}
                        {view.what === 'list' && data.stuck.length > 0 && <Stuck shared={shared} />}
                        {world && view.what === 'settings' ? (
                            <Settings key={world.folder} world={world} shared={shared} />
                        ) : world && view.what === 'map' ? (
                            <Map key={world.folder} world={world} shared={shared} />
                        ) : (
                            <>
                                {empty ? (
                                    <div className='worldx-box worldx-empty'>
                                        <h2>{t('empty')}</h2>
                                        <p>{t(data.state === 'offline' ? 'empty_off' : 'empty_on', { name: data.active })}</p>
                                    </div>
                                ) : (
                                    <>
                                        {!job && !settling && !told && !data.worlds.some((one) => one.active) && (
                                            <p className='worldx-note' role='status'>
                                                {t(data.state === 'offline' ? 'active_missing' : 'active_waiting', { name: `\u2068${data.active}\u2069` })}
                                            </p>
                                        )}
                                        {data.most > 0 && (
                                            <p className={full(data) ? 'worldx-note worldx-full' : 'worldx-quiet'}>{t(full(data) ? 'of_full' : 'of_limit', { num: data.worlds.length, most: data.most })}</p>
                                        )}
                                        <div className='worldx-list' aria-busy={settling}>
                                            {data.worlds.map((one) => (
                                                <WorldCard key={one.folder} world={one} shared={shared} />
                                            ))}
                                        </div>
                                    </>
                                )}
                                {data.kept.length > 0 && <Kept shared={shared} onChange={refresh} />}
                                {history.some((one) => one.kind !== 'look') && <History history={history.filter((one) => one.kind !== 'look')} />}
                            </>
                        )}
                    </>
                )}
                {question && data && (
                    <Ask
                        question={question}
                        server={uuid}
                        data={data}
                        onClose={() => setQuestion(null)}
                        onStarted={(begun) => {
                            setQuestion(null);
                            // Seen at once, not only when the page has been read again.
                            if (begun) client.setQueryData(['worldx', uuid, 'now'], { job: begun, history });
                            show(view.what === 'map' ? view : { what: 'list' });
                            void refresh();
                        }}
                    />
                )}
            </div>
            <Credit />
        </ServerContentBlock>
    );
}

export function Trouble({ text, again }: { text: string; again: () => void }) {
    const { t } = useWords();
    return (
        <div role='alert' className='worldx-box worldx-trouble'>
            <p>{text}</p>
            <Button color='grey' isSecondary onClick={again}>
                {t('again')}
            </Button>
        </div>
    );
}
