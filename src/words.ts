import { bytesToString, http, httpErrorToHuman, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { stopOf } from './api';

export type Say = (key: string, values?: Record<string, string | number>) => string;
type Words = { [key: string]: string | Words };

const GROUP = 'ext-worlds::ui';

async function load(language: string): Promise<Words> {
    const { data } = await http.get<Record<string, Record<string, Words>>>('/locales/locale.json', { params: { locale: language, namespace: GROUP } });
    const words = data[language]?.[GROUP];
    // While the panel is being rebuilt it may answer with nothing. That must not stay: asked again.
    if (words?.title === undefined) throw new Error('no words');
    return words;
}

function find(words: Words | undefined, key: string): string | undefined {
    const found = key.split('.').reduce<string | Words | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), words);
    return typeof found === 'string' ? found : undefined;
}

/**
 * The words of resources/lang/<language>/ui.php. For any language but English the panel asks its own route for two at once ("ar+en"), and that
 * route refuses. Then people would read the names of the words, so in that case each language is asked for by itself.
 */
export function useWords() {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    // Until the panel has its words it gives back their names. Then nothing is said rather than those.
    const missing = panel('title') === 'title';
    const language = locale.slice(0, 2).toLowerCase();
    const { data, isError, refetch } = useQuery({
        queryKey: ['worldx', 'words', language],
        queryFn: () => Promise.all([load(language).catch(() => ({})), load('en')]),
        enabled: missing && ready,
        retry: 4,
        retryDelay: 1500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const own: Say = (key, values = {}) =>
        data ? (find(data[0], key) ?? find(data[1], key) ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => String(values[name] ?? all)) : '';
    const t: Say = missing ? own : panel;
    // The panel itself always reads from left to right, so the page says how its own words run.
    const dir = language === 'ar' ? ('rtl' as const) : undefined;
    const waiting = missing && !data;
    // Nothing is drawn while there are no words. When they do not come at all, the page says so and can ask again.
    const [fault, again] = LOST[language] ?? LOST.en!;
    const words = { silent: waiting && !isError, lost: waiting && isError ? { fault, again, retry: () => void refetch() } : null };
    return { t, locale, dir, ...words, problem: (error: unknown) => problem(t, error) };
}

function problem(t: Say, error: unknown): string {
    const found = stopOf(error);
    return found ? stopped(t, found.stop, found.detail) : httpErrorToHuman(error);
}

export const stopped = (t: Say, stop: string, detail: string | null) => t(`stops.${stop}`, { detail: apart(detail ?? '') });

/** A name inside a sentence of another direction stays in one piece. */
export const apart = (name: string) => `\u2068${name}\u2069`;

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** "3 hours ago" or "in 3 days", in the language of the reader. */
export function ago(date: string | number, locale: string, now?: string): string {
    const seconds = (new Date(date).getTime() - Date.now()) / 1000;
    if (Math.abs(seconds) < 60 && now) return now;
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['second', 0];
    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(size ? (seconds > 0 ? Math.round(seconds / size) : Math.trunc(seconds / size)) : 0, unit);
}
export const exactly = (date: string | number, locale: string) => new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(date));
export const count = (number: number, locale: string) => new Intl.NumberFormat(locale).format(number);

/** Said when the words themselves do not come, so they cannot be among them: the fault and the button. */
const LOST: Record<string, [string, string]> = {
    en: ['The words of this page could not be loaded.', 'Try again'],
    ar: ['تعذّر تحميل نصوص هذه الصفحة.', 'حاول مرة أخرى'],
    de: ['Die Texte dieser Seite konnten nicht geladen werden.', 'Erneut versuchen'],
    fr: ['Les textes de cette page n’ont pas pu être chargés.', 'Réessayer'],
    es: ['No se han podido cargar los textos de esta página.', 'Reintentar'],
    ru: ['Не удалось загрузить тексты этой страницы.', 'Повторить'],
    zh: ['无法加载此页面的文字。', '重试'],
};

/** "14 days", with the right form of the word in every language. */
export const days = (number: number, locale: string) => new Intl.NumberFormat(locale, { style: 'unit', unit: 'day', unitDisplay: 'long' }).format(number);

/** Overworld, Nether, End, or the name another dimension has. */
export function dimensionName(t: Say, name: string): string {
    return ['overworld', 'nether', 'end', 'players'].includes(name) ? t(`dimensions.${name}`) : name.replace(/^minecraft:/, '');
}

/** A size reads from left to right in every language. */
export const bytes = (size: number) => `\u2066${bytesToString(size)}\u2069`;
