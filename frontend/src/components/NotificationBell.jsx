import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { notificationsApi } from '../api/notifications';

const SEVERITY_STYLES = {
    success: 'bg-emerald-500',
    error: 'bg-red-500',
    warning: 'bg-amber-500',
    info: 'bg-indigo-500',
};

const formatNotifTime = (isoStr, timeZone = 'Asia/Kolkata') => {
    if (!isoStr) return '';
    const d = new Date(isoStr);
    if (Number.isNaN(d.getTime())) return '';
    return new Intl.DateTimeFormat(undefined, {
        timeZone,
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(d);
};

export default function NotificationBell({ timezone = 'Asia/Kolkata' }) {
    const [open, setOpen] = useState(false);
    const [filter, setFilter] = useState('all');
    const panelRef = useRef(null);
    const navigate = useNavigate();
    const qc = useQueryClient();

    useEffect(() => {
        const handleClickOutside = (e) => {
            if (panelRef.current && !panelRef.current.contains(e.target)) {
                setOpen(false);
            }
        };
        if (open) {
            document.addEventListener('mousedown', handleClickOutside);
        }
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, [open]);

    const { data, isLoading } = useQuery({
        queryKey: ['notifications', filter],
        queryFn: () => notificationsApi.list(filter === 'unread' ? { unread: 1, limit: 30 } : { limit: 30 }),
        refetchInterval: 30000,
    });

    const items = data?.data || [];
    const unreadCount = data?.unread_count || 0;

    const invalidate = () => qc.invalidateQueries({ queryKey: ['notifications'] });

    const markReadMut = useMutation({
        mutationFn: (id) => notificationsApi.markRead(id),
        onSuccess: invalidate,
    });

    const markAllMut = useMutation({
        mutationFn: () => notificationsApi.markAllRead(),
        onSuccess: invalidate,
    });

    const removeMut = useMutation({
        mutationFn: (id) => notificationsApi.remove(id),
        onSuccess: invalidate,
    });

    const handleItemClick = (item) => {
        if (!item.read_at) {
            markReadMut.mutate(item.id);
        }
        setOpen(false);
        if (item.action_url) {
            if (item.action_url.startsWith('http')) {
                window.open(item.action_url, '_blank', 'noopener,noreferrer');
            } else {
                navigate(item.action_url);
            }
        }
    };

    return (
        <div className="relative" ref={panelRef}>
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-label="Notifications"
                className="relative flex h-9 w-9 items-center justify-center rounded-full text-gray-600 transition hover:bg-gray-100 hover:text-gray-900"
            >
                <svg className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.9}>
                    <path strokeLinecap="round" strokeLinejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                </svg>
                {unreadCount > 0 && (
                    <span className="absolute -right-0.5 -top-0.5 flex min-w-[18px] items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-bold leading-[18px] text-white shadow-sm">
                        {unreadCount > 99 ? '99+' : unreadCount}
                    </span>
                )}
            </button>

            {open && (
                <div className="fixed inset-x-3 top-14 z-50 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-96">
                    <div className="flex items-center justify-between border-b border-gray-100 px-4 py-3">
                        <div className="flex items-center gap-2">
                            <span className="text-sm font-semibold text-gray-900">Notifications</span>
                            {unreadCount > 0 && (
                                <span className="rounded-full bg-red-50 px-2 py-0.5 text-[11px] font-semibold text-red-700">
                                    {unreadCount} new
                                </span>
                            )}
                        </div>
                        <div className="flex items-center gap-2 text-xs">
                            <button
                                type="button"
                                onClick={() => setFilter(filter === 'all' ? 'unread' : 'all')}
                                className="rounded-md border border-gray-200 px-2 py-0.5 font-medium text-gray-600 hover:bg-gray-50"
                            >
                                {filter === 'all' ? 'Unread only' : 'Show all'}
                            </button>
                            {unreadCount > 0 && (
                                <button
                                    type="button"
                                    disabled={markAllMut.isPending}
                                    onClick={() => markAllMut.mutate()}
                                    className="font-medium text-indigo-600 hover:text-indigo-800 disabled:opacity-50"
                                >
                                    Mark all read
                                </button>
                            )}
                        </div>
                    </div>

                    <div className="max-h-96 overflow-y-auto divide-y divide-gray-100">
                        {isLoading ? (
                            <div className="p-6 text-center text-xs text-gray-500">Loading notifications…</div>
                        ) : items.length === 0 ? (
                            <div className="p-6 text-center text-xs text-gray-500">
                                {filter === 'unread' ? 'No unread notifications.' : 'No notifications yet.'}
                            </div>
                        ) : (
                            items.map((item) => {
                                const dotColor = SEVERITY_STYLES[item.severity] || SEVERITY_STYLES.info;
                                const isUnread = !item.read_at;
                                return (
                                    <div
                                        key={item.id}
                                        className={`group flex items-start gap-3 px-4 py-3 text-left transition hover:bg-gray-50 ${
                                            isUnread ? 'bg-indigo-50/40' : 'bg-white'
                                        }`}
                                    >
                                        <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${dotColor}`} />
                                        <button
                                            type="button"
                                            onClick={() => handleItemClick(item)}
                                            className="min-w-0 flex-1 text-left"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <p className={`truncate text-xs ${isUnread ? 'font-semibold text-gray-900' : 'font-medium text-gray-700'}`}>
                                                    {item.title}
                                                </p>
                                                <span className="shrink-0 text-[10px] text-gray-400">
                                                    {formatNotifTime(item.created_at, timezone)}
                                                </span>
                                            </div>
                                            {item.body && (
                                                <p className="mt-0.5 line-clamp-2 text-xs text-gray-600">{item.body}</p>
                                            )}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => removeMut.mutate(item.id)}
                                            aria-label="Dismiss notification"
                                            className="shrink-0 rounded p-1 text-gray-400 opacity-0 transition hover:bg-gray-200 hover:text-gray-700 group-hover:opacity-100"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                );
                            })
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
