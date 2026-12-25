import Icon from './icons';

const BUTTON = { primary: 'btn-primary', secondary: 'btn-secondary', danger: 'btn-danger' };

export const Button = ({ variant = 'primary', className = '', ...props }) => (
    <button {...props} className={`btn ${BUTTON[variant] ?? 'btn-secondary'} ${className}`} />
);

// `group` renders a div (not a label) for fields that contain their own labels, e.g. checkbox lists.
export const Field = ({ label, error, children, group = false }) => {
    const Wrapper = group ? 'div' : 'label';
    return (
    <Wrapper className="block text-sm">
        <span className="field-label">{label}</span>
        {children}
        {error && <span className="mt-1 block text-xs text-red-600">{error}</span>}
    </Wrapper>
    );
};

export const inputClass = 'control w-full';

// Standard white surface used for panels and stat tiles.
export const cardClass = 'card';

export function Modal({ title, onClose, children }) {
    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/45 p-4" onClick={onClose}>
            <div className="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl bg-white p-5 shadow-2xl sm:p-6" role="dialog" aria-modal="true" aria-label={typeof title === 'string' ? title : undefined} onClick={(e) => e.stopPropagation()}>
                <div className="mb-5 flex items-start justify-between gap-3">
                    <h2 className="text-lg font-semibold">{title}</h2>
                    <button type="button" onClick={onClose} aria-label="Close" className="btn btn-icon btn-ghost -mr-1.5 -mt-1"><Icon name="close" /></button>
                </div>
                {children}
            </div>
        </div>
    );
}

export function Pagination({ meta, onPage }) {
    if (!meta || meta.last_page <= 1) return null;
    return (
        <div className="mt-4 flex flex-wrap items-center justify-between gap-2 text-sm text-gray-600">
            <span>Page {meta.current_page} of {meta.last_page} ({meta.total} total)</span>
            <span className="flex items-center gap-2">
                <Button variant="secondary" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>Previous</Button>
                <Button variant="secondary" disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>Next</Button>
            </span>
        </div>
    );
}
