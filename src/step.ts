import { usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useCallback, useLayoutEffect, useRef, useState } from 'react';

const read = (hash = location.hash) => new URLSearchParams(hash.slice(1));

let held = false;
/**
 * The question before something typed is lost: `useNavigationBlocker(dirty, { confirm: sure(words) })`. After a "no" the browser stands
 * at the other address for a moment, until the panel has brought it back. Whoever looked just then would close the form after all.
 */
export const sure = (text: string) => () => {
    const yes = window.confirm(text);
    if (!yes) {
        const end = () => {
            held = false;
            clearTimeout(late);
            window.removeEventListener('popstate', end);
        };
        const late = setTimeout(end, 1000);
        held = true;
        window.addEventListener('popstate', end);
    }
    return yes;
};

/**
 * What is open on this page, kept in its address ("#open=new"): a link, a reload and the browser's back button lead there.
 * `go(name)` is a step the back button takes back; `go(name, true)` takes the place of the step before.
 */
export function useAddress(key = 'open'): readonly [string, (to: string, instead?: boolean) => void] {
    // The panel's location tells when the address changed, and only after a question about unsaved changes was answered.
    // Listening to the browser itself would close what is typed before anybody was asked.
    const { pathname } = usePanelLocation();
    // It tells so a moment before the browser has the new address: that is read right after.
    const [hash, setHash] = useState(location.hash);
    useLayoutEffect(() => {
        let here = true;
        const look = () => here && !held && setHash(location.hash);
        queueMicrotask(look);
        const later = held ? setTimeout(look, 1100) : undefined;
        return () => {
            clearTimeout(later);
            here = false;
        };
    });
    const navigate = usePanelNavigate();
    const go = useCallback(
        (to: string, instead = false) => {
            const all = read();
            if ((all.get(key) ?? '') === to) return;
            if (to) all.set(key, to);
            else all.delete(key);
            // Without the panel's fade between pages: it holds the whole page for a moment.
            void navigate({ to: pathname, search: Object.fromEntries(new URLSearchParams(location.search)), hash: all.toString(), replace: instead, resetScroll: false, viewTransition: false } as Parameters<typeof navigate>[0]);
        },
        [key, navigate, pathname],
    );
    return [read(hash).get(key) ?? '', go];
}
/**
 * A view inside a page as a step of the browser. `nameOf` gives a view its name in the address, "" for the first one; `viewOf` finds the
 * view for a name after a reload, when it can. Closing goes back the way one came.
 */
export function useStep<V>(home: V, nameOf: (view: V) => string, viewOf?: (name: string) => V | undefined, key = 'open'): readonly [V, (next: V) => void] {
    const [name, go] = useAddress(key);
    const [kept, setKept] = useState<{ name: string; view: V } | null>(null);
    const came = useRef(false);
    const show = (next: V) => {
        const to = nameOf(next);
        if (to) {
            setKept({ name: to, view: next });
            if (!name) came.current = true;
            go(to, name !== '');
        } else if (name && came.current) {
            came.current = false;
            history.back();
        } else go('', true);
    };
    return [!name ? home : kept?.name === name ? kept.view : (viewOf?.(name) ?? home), show];
}
