import { useState } from 'react';

const kept = new Map();

// useState that survives leaving a view and coming back, until the page is reloaded.
export function useKeptState(key, initial) {
    const [value, setValue] = useState(() => (kept.has(key) ? kept.get(key) : initial));
    const set = (next) => {
        const resolved = typeof next === 'function' ? next(value) : next;
        kept.set(key, resolved);
        setValue(resolved);
    };
    return [value, set];
}
