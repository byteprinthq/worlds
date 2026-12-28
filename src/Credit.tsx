import { useEffect, useState } from 'react';

/** Whose work this is, once at the bottom of a page. Where such a line is seen already (Roost has one on every page), this one stays away. The same file in every extension. */
export default function Credit() {
    const [said, setSaid] = useState(false);
    useEffect(() => {
        const others = [...document.querySelectorAll<HTMLElement>('a[href="https://zrzur.com"]')].filter((one) => !one.closest('[data-byteprint-credit]'));
        setSaid(others.some((one) => one.offsetParent !== null));
    }, []);
    if (said) return null;
    return (
        <p dir='ltr' data-byteprint-credit='' className='py-6 text-center text-xs text-muted-foreground'>
            Byteprint by{' '}
            <a href='https://zrzur.com' target='_blank' rel='noopener noreferrer' className='underline-offset-4 hover:text-foreground hover:underline'>
                Zrzur
            </a>{' '}
            &copy; 2026
        </p>
    );
}
