import { useEffect, useLayoutEffect, useRef } from 'react';
import { useLocation, useNavigationType } from 'react-router-dom';

const positions = new Map();

// Going back returns to where the page was scrolled; opening a new view starts at the top.
export function useStudioScroll() {
    const { key, pathname } = useLocation();
    const navigationType = useNavigationType();
    const current = useRef({ key, pathname });

    useLayoutEffect(() => {
        const changedView = current.current.pathname !== pathname;
        current.current = { key, pathname };
        if (!changedView) return undefined;
        const top = navigationType === 'POP' ? positions.get(key) ?? 0 : 0;
        window.scrollTo(0, top);
        // Again after the browser's own restore, which can run later than this effect.
        const frame = requestAnimationFrame(() => window.scrollTo(0, top));
        return () => cancelAnimationFrame(frame);
    }, [key, pathname, navigationType]);

    useEffect(() => {
        const save = () => positions.set(current.current.key, window.scrollY);
        window.addEventListener('scroll', save, { passive: true });
        return () => window.removeEventListener('scroll', save);
    }, []);
}
