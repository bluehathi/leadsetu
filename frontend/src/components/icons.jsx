// Stroke icons on a 24x24 grid, keyed by name.
const PATHS = {
    home: 'M3 12l9-9 9 9M5 10v10h5v-6h4v6h5V10',
    target: 'M12 21a9 9 0 100-18 9 9 0 000 18zm0-5a4 4 0 100-8 4 4 0 000 8z',
    doc: 'M7 3h7l5 5v13H7V3zm7 0v5h5M10 13h6M10 17h6',
    receipt: 'M6 3h12v18l-3-2-3 2-3-2-3 2V3zm3 5h6m-6 4h6',
    box: 'M3 7l9-4 9 4v10l-9 4-9-4V7zm9 4v10M3 7l9 4 9-4',
    building: 'M4 21V5l8-2v18M12 9h8v12M4 21h16M8 8h1m-1 4h1m-1 4h1',
    user: 'M12 12a4 4 0 100-8 4 4 0 000 8zm-7 9a7 7 0 0114 0',
    list: 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
    mail: 'M3 6h18v12H3V6zm0 0l9 7 9-7',
    trend: 'M3 17l6-6 4 4 8-8M15 7h6v6',
    users: 'M9 11a4 4 0 100-8 4 4 0 000 8zm-7 10a7 7 0 0114 0m1-10a3 3 0 100-6m3 16a6 6 0 00-4-5.6',
    shield: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z',
    key: 'M15 7a4 4 0 11-3.9 4.9L4 19v2h3v-2h2v-2h2l1.9-1.9A4 4 0 0115 7z',
    clock: 'M12 21a9 9 0 100-18 9 9 0 000 18zm0-14v5l3 2',
    sliders: 'M4 7h9m4 0h3M4 17h3m4 0h9M15 9a2 2 0 100-4 2 2 0 000 4zM9 19a2 2 0 100-4 2 2 0 000 4z',
    briefcase: 'M4 8h16v11H4V8zm5 0V5h6v3M4 13h16',
    server: 'M4 5h16v6H4V5zm0 8h16v6H4v-6zm3-5h.01M7 16h.01',
    menu: 'M4 6h16M4 12h16M4 18h16',
    logout: 'M10 4H5v16h5M15 8l4 4-4 4M19 12H9',
    plus: 'M12 5v14M5 12h14',
    close: 'M6 6l12 12M18 6L6 18',
    check: 'M5 12.5l4.5 4.5L19 7.5',
    chevronDown: 'M7 10l5 5 5-5',
    chevronUp: 'M7 14l5-5 5 5',
    chevronLeft: 'M14 7l-5 5 5 5',
    chevronRight: 'M10 7l5 5-5 5',
    external: 'M14 4h6v6M20 4l-9 9M18 14v6H4V6h6',
    refresh: 'M20 11a8 8 0 00-14.5-3.5L4 9M4 4v5h5M4 13a8 8 0 0014.5 3.5L20 15M20 20v-5h-5',
    search: 'M11 18a7 7 0 100-14 7 7 0 000 14zm5-2l5 5',
    edit: 'M4 20h4L19 9l-4-4L4 16v4zM13 7l4 4',
    trash: 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5',
    copy: 'M9 9h11v11H9V9zM15 9V4H4v11h5',
    share: 'M12 15V4M8 8l4-4 4 4M5 12v8h14v-8',
    comment: 'M4 5h16v11h-8l-5 4v-4H4V5z',
    eye: 'M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12zM12 15a3 3 0 100-6 3 3 0 000 6z',
    like: 'M7 11v9H4v-9h3zm0 0l4-8c1.5 0 2.5 1 2.5 2.5L13 9h6a1.5 1.5 0 011.5 1.8l-1.4 7.5A2 2 0 0117 20H7',
    repost: 'M4 12V8h13M14 5l3 3-3 3M20 12v4H7M10 19l-3-3 3-3',
    folder: 'M3 6h6l2 2h10v11H3V6z',
    film: 'M4 5h16v14H4V5zm4 0v14m8-14v14M4 10h4m-4 4.5h4m8-4.5h4m-4 4.5h4',
    image: 'M4 5h16v14H4V5zm0 11l5-5 4 4 2-2 5 5M15 9.5h.01',
    calendar: 'M4 6h16v14H4V6zm0 5h16M8 3v5M16 3v5',
    note: 'M5 4h14v10l-5 6H5V4zm9 16v-6h5M8 9h8M8 13h3',
    alert: 'M12 4l9 16H3l9-16zm0 6v4m0 3h.01',
    lock: 'M6 11h12v9H6v-9zm2 0V8a4 4 0 018 0v3',
    unlock: 'M6 11h12v9H6v-9zm2 0V8a4 4 0 017.5-2',
    flask: 'M9 3h6M10 3v6l-5 9a2 2 0 002 3h10a2 2 0 002-3l-5-9V3M8 14h8',
    sparkle: 'M12 4l1.8 6.2L20 12l-6.2 1.8L12 20l-1.8-6.2L4 12l6.2-1.8L12 4z',
    bulb: 'M9 18h6M10 21h4M12 3a6 6 0 00-3.5 10.9V16h7v-2.1A6 6 0 0012 3z',
    channels: 'M12 13a1.5 1.5 0 100-3 1.5 1.5 0 000 3zM8 15.5a5.5 5.5 0 010-8M16 7.5a5.5 5.5 0 010 8M5 18.5a10 10 0 010-14M19 4.5a10 10 0 010 14',
    chart: 'M4 20V4M4 20h16M8 16v-4M12 16V8M16 16v-6',
    mic: 'M12 15a3 3 0 003-3V6a3 3 0 00-6 0v6a3 3 0 003 3zM6 11a6 6 0 0012 0M12 17v4',
    pause: 'M9 6v12M15 6v12',
    globe: 'M12 21a9 9 0 100-18 9 9 0 000 18zM3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18',
    star: 'M12 4l2.5 5.2 5.5.8-4 4 1 5.7-5-2.7-5 2.7 1-5.7-4-4 5.5-.8L12 4z',
    play: 'M8 5l11 7-11 7V5z',
    pin: 'M9 4h6l-1 6 3 3H7l3-3-1-6zM12 13v7',
    tag: 'M4 4h8l8 8-8 8-8-8V4zm4 4h.01',
};

export default function Icon({ name, className = 'h-4 w-4', title }) {
    return (
        <svg viewBox="0 0 24 24" className={`shrink-0 ${className}`} fill="none" stroke="currentColor" strokeWidth="1.75"
            strokeLinecap="round" strokeLinejoin="round" role={title ? 'img' : undefined} aria-hidden={title ? undefined : true}>
            {title && <title>{title}</title>}
            <path d={PATHS[name]} />
        </svg>
    );
}

export const PLATFORM_LABELS = { youtube: 'YouTube', instagram: 'Instagram', facebook: 'Facebook' };

const PLATFORM_MARKS = {
    youtube: { color: '#e02020', body: <><rect x="1.5" y="5" width="21" height="14" rx="4" fill="currentColor" /><path d="M10 9l5.2 3L10 15V9z" fill="#fff" /></> },
    instagram: { color: '#cf2e74', body: <g fill="none" stroke="currentColor" strokeWidth="2.2"><rect x="3" y="3" width="18" height="18" rx="5.5" /><circle cx="12" cy="12" r="4.2" /><circle cx="17" cy="7" r=".6" fill="currentColor" strokeWidth="1.2" /></g> },
    facebook: { color: '#1766d9', body: <><circle cx="12" cy="12" r="10.5" fill="currentColor" /><path d="M13.3 22.4V14h2.7l.5-3.2h-3.2V8.9c0-1 .4-1.7 1.8-1.7h1.5V4.5c-.5-.1-1.3-.2-2.2-.2-2.5 0-4 1.5-4 4.2v2.3H7.7V14h2.7v8.4h2.9z" fill="#fff" /></> },
};

// Brand mark for a platform; the only place platform colours are used.
export function PlatformIcon({ platform, className = 'h-4 w-4', decorative = false }) {
    const mark = PLATFORM_MARKS[platform];
    if (!mark) return <Icon name="globe" className={className} />;
    return (
        <svg viewBox="0 0 24 24" className={`shrink-0 ${className}`} style={{ color: mark.color }}
            role={decorative ? undefined : 'img'} aria-hidden={decorative || undefined} aria-label={decorative ? undefined : PLATFORM_LABELS[platform]}>
            {mark.body}
        </svg>
    );
}
