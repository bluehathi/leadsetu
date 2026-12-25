import Icon from './icons';
import { Button, Pagination, inputClass } from './ui';

// Generic list screen: search box, table, pagination, row actions.
export default function ResourceTable({ title, columns, state, canCreate, canEdit, canDelete, rowEditable = () => true, rowDeletable = () => true, rowActions, toolbar, headerActions, onCreate, onEdit, onDelete }) {
    const { list, search, setSearch, setPage } = state;
    const rows = list.data?.data ?? [];

    return (
        <div>
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">{title}</h1>
                <div className="flex flex-wrap gap-2">{headerActions}{canCreate && <Button onClick={onCreate}><Icon name="plus" />New</Button>}</div>
            </div>
            <div className="relative mb-4 w-full sm:max-w-xs">
                <Icon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                <input className={`${inputClass} pl-9`} aria-label={`Search ${title}`} placeholder="Search…" value={search}
                    onChange={(e) => setSearch(e.target.value)} />
            </div>
            {toolbar}
            {list.isError && <p className="text-sm text-red-600">Could not load data.</p>}
            <div className="card overflow-x-auto">
                <table className="w-full text-left text-sm">
                    <thead className="border-b">
                        <tr>
                            {columns.map((c) => <th key={c.label} className="px-4 py-2.5">{c.label}</th>)}
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr key={row.id} className="border-b last:border-0">
                                {columns.map((c, i) => <td key={c.label} className={`px-4 py-3 ${i === 0 ? 'font-medium text-gray-900' : 'text-gray-700'}`}>{c.render(row) ?? '—'}</td>)}
                                <td className="space-x-1 whitespace-nowrap px-4 py-2 text-right">
                                    {rowActions?.(row)}
                                    {canEdit && rowEditable(row) && <button className="btn btn-sm btn-ghost" onClick={() => onEdit(row)}>Edit</button>}
                                    {canDelete && rowDeletable(row) && <Button variant="danger" className="btn-sm" onClick={() => onDelete(row)}>Delete</Button>}
                                </td>
                            </tr>
                        ))}
                        {!list.isLoading && rows.length === 0 && (
                            <tr><td className="px-4 py-12 text-center text-gray-500" colSpan={columns.length + 1}>Nothing here yet.</td></tr>
                        )}
                    </tbody>
                </table>
            </div>
            <Pagination meta={list.data?.meta} onPage={setPage} />
        </div>
    );
}
