const STYLES = {
    draft: 'bg-gray-100 text-gray-700',
    scheduled: 'bg-blue-50 text-blue-700',
    queued: 'bg-amber-50 text-amber-900',
    sending: 'bg-amber-50 text-amber-900',
    sent: 'bg-green-50 text-green-800',
    failed: 'bg-red-50 text-red-700',
    issued: 'bg-blue-50 text-blue-700',
    partially_paid: 'bg-amber-50 text-amber-900',
    paid: 'bg-green-50 text-green-800',
    void: 'bg-gray-200 text-gray-600 line-through',
    accepted: 'bg-green-50 text-green-800',
    declined: 'bg-red-50 text-red-700',
    invoiced: 'bg-gray-100 text-gray-700',
    overdue: 'bg-red-50 text-red-700',
};

export default function StatusBadge({ status }) {
    return <span className={`whitespace-nowrap rounded-md px-2 py-0.5 text-xs font-medium capitalize ${STYLES[status] ?? STYLES.draft}`}>{String(status).replace('_', ' ')}</span>;
}
