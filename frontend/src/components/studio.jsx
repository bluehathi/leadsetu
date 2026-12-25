import Icon, { PLATFORM_LABELS, PlatformIcon } from './icons';

// Shared building blocks for the Growth Studio screens.

const TONES = {
    neutral: 'bg-gray-100 text-gray-700',
    accent: 'bg-indigo-50 text-indigo-700',
    success: 'bg-green-50 text-green-800',
    warning: 'bg-amber-50 text-amber-900',
    danger: 'bg-red-50 text-red-700',
};

export function Badge({ tone = 'neutral', icon, title, className = '', children }) {
    return (
        <span title={title} className={`inline-flex items-center gap-1 whitespace-nowrap rounded-md px-1.5 py-0.5 text-xs font-medium ${TONES[tone]} ${className}`}>
            {icon && <Icon name={icon} className="h-3.5 w-3.5" />}{children}
        </span>
    );
}

export function PlatformTag({ platform, children, className = '' }) {
    return (
        <span className={`inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-medium text-gray-700 ${className}`}>
            <PlatformIcon platform={platform} decorative className="h-4 w-4" />{children ?? PLATFORM_LABELS[platform] ?? platform}
        </span>
    );
}

export function Avatar({ src, name, platform, className = 'h-10 w-10' }) {
    return (
        <span className={`relative inline-flex shrink-0 ${className}`}>
            {src
                ? <img src={src} alt="" className="h-full w-full rounded-full border border-gray-200 object-cover" />
                : <span className="flex h-full w-full items-center justify-center rounded-full bg-gray-100 text-sm font-semibold text-gray-600">{(name || '?').trim().charAt(0).toUpperCase()}</span>}
            {platform && (
                <span className="absolute -bottom-0.5 -right-1 flex h-[18px] w-[18px] items-center justify-center rounded-full bg-white">
                    <PlatformIcon platform={platform} className="h-3.5 w-3.5" />
                </span>
            )}
        </span>
    );
}

export const PRODUCTION_STAGE_META = {
    script: { label: 'Script', icon: 'doc', dot: 'bg-gray-400' },
    voiceover: { label: 'Voiceover', icon: 'mic', dot: 'bg-sky-500' },
    video: { label: 'Video', icon: 'film', dot: 'bg-blue-600' },
    thumbnail: { label: 'Thumbnail', icon: 'image', dot: 'bg-amber-500' },
    ready: { label: 'Ready', icon: 'check', dot: 'bg-green-500' },
    published: { label: 'Published', icon: 'globe', dot: 'bg-green-700' },
    hold: { label: 'On hold', icon: 'pause', dot: 'bg-yellow-400' },
    dropped: { label: 'Dropped', icon: 'close', dot: 'bg-red-500' },
};

export function StageBadge({ stage }) {
    const meta = PRODUCTION_STAGE_META[stage] || PRODUCTION_STAGE_META.script;
    return (
        <span className="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-medium text-gray-700">
            <span className={`h-2 w-2 rounded-full ${meta.dot}`} />{meta.label}
        </span>
    );
}

export const scoreTone = (score) => (score >= 80 ? 'success' : score >= 50 ? 'warning' : 'danger');

export function IconButton({ icon, label, danger = false, className = '', ...props }) {
    return (
        <button type="button" title={label} aria-label={label} {...props} className={`btn btn-icon ${danger ? 'btn-danger' : 'btn-ghost'} ${className}`}>
            <Icon name={icon} />
        </button>
    );
}

const NOTICE = {
    info: ['border-blue-200 bg-blue-50 text-blue-900', 'clock'],
    success: ['border-green-200 bg-green-50 text-green-900', 'check'],
    warning: ['border-amber-200 bg-amber-50 text-amber-900', 'alert'],
    danger: ['border-red-200 bg-red-50 text-red-800', 'alert'],
};

export function Notice({ tone = 'info', icon, actions, onDismiss, className = '', children, ...props }) {
    const [cls, defaultIcon] = NOTICE[tone];
    return (
        <div {...props} className={`flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border px-3 py-2 text-xs ${cls} ${className}`}>
            <Icon name={icon || defaultIcon} />
            <div className="min-w-0 flex-1 break-words">{children}</div>
            {actions && <div className="flex flex-wrap items-center gap-1.5">{actions}</div>}
            {onDismiss && <button type="button" onClick={onDismiss} aria-label="Dismiss" className="rounded p-0.5 opacity-70 hover:opacity-100"><Icon name="close" /></button>}
        </div>
    );
}

export function EmptyState({ icon = 'folder', title, children }) {
    return (
        <div className="card px-6 py-12 text-center">
            <Icon name={icon} className="mx-auto h-6 w-6 text-gray-400" />
            <p className="mt-3 text-sm font-medium text-gray-900">{title}</p>
            {children && <div className="mx-auto mt-1 max-w-md text-sm text-gray-500">{children}</div>}
        </div>
    );
}

// Small on/off group, e.g. List | Calendar.
export function Segmented({ options, value, onChange, label, className = '' }) {
    return (
        <div role="group" aria-label={label} className={`inline-flex rounded-lg bg-gray-200/70 p-0.5 ${className}`}>
            {options.map((o) => (
                <button key={o.id || 'all'} type="button" onClick={() => onChange(o.id)} aria-pressed={value === o.id}
                    className={`inline-flex min-h-8 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-xs font-medium transition ${value === o.id ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900'}`}>
                    {o.platform && <PlatformIcon platform={o.platform} decorative className="h-3.5 w-3.5" />}
                    {o.icon && <Icon name={o.icon} className="h-3.5 w-3.5" />}
                    {o.label}
                </button>
            ))}
        </div>
    );
}

// Filter with a count, used for stage rows.
export function FilterPill({ active, onClick, count, dot, tone, icon, children }) {
    const idle = tone === 'danger' ? 'text-red-700 hover:bg-red-50' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900';
    const on = tone === 'danger' ? 'bg-red-50 text-red-800 ring-1 ring-inset ring-red-300' : 'bg-indigo-50 text-indigo-800 ring-1 ring-inset ring-indigo-200';
    return (
        <button type="button" onClick={onClick} aria-pressed={active}
            className={`inline-flex min-h-8 items-center gap-1.5 whitespace-nowrap rounded-lg px-2.5 text-xs font-medium transition ${active ? on : idle}`}>
            {dot && <span className={`h-2 w-2 rounded-full ${dot}`} />}
            {icon && <Icon name={icon} className="h-3.5 w-3.5" />}
            {children}
            {count !== undefined && <span className="tabular-nums opacity-70">{count}</span>}
        </button>
    );
}

export function Stat({ label, value, hint }) {
    return (
        <div className="min-w-0">
            <div className="text-xs text-gray-500">{label}</div>
            <div className="mt-0.5 truncate text-sm font-semibold tabular-nums text-gray-900">{value}</div>
            {hint && <div className="truncate text-xs text-gray-500">{hint}</div>}
        </div>
    );
}
