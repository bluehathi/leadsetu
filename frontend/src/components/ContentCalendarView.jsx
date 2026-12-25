import { useMemo, useState } from 'react';
import Icon, { PlatformIcon } from './icons';
import { IconButton } from './studio';

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const DEFAULT_TIMEZONE = 'Asia/Kolkata';

const toWorkspaceDateKey = (dateInput, timeZone = DEFAULT_TIMEZONE) => {
    const d = dateInput instanceof Date ? dateInput : new Date(dateInput);
    if (Number.isNaN(d.getTime())) return null;
    return new Intl.DateTimeFormat('en-CA', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(d);
};

const formatWorkspaceTime = (dateInput, timeZone = DEFAULT_TIMEZONE) => {
    const d = new Date(dateInput);
    if (Number.isNaN(d.getTime())) return '';
    return new Intl.DateTimeFormat('en-IN', {
        timeZone,
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(d);
};

export default function ContentCalendarView({ contents, bestTimes = null, timezone = DEFAULT_TIMEZONE, onSelectItem, onRetryItem, canManage = false, isRetrying = false }) {
    const [cursor, setCursor] = useState(() => {
        const d = new Date();
        return new Date(d.getFullYear(), d.getMonth(), 1);
    });

    const year = cursor.getFullYear();
    const month = cursor.getMonth();
    const firstDay = new Date(year, month, 1).getDay();
    const daysInMonth = new Date(year, month + 1, 0).getDate();

    const itemsByDate = useMemo(() => {
        const map = {};
        contents.forEach((item) => {
            const rawDate = item.scheduled_at || item.published_at;
            if (!rawDate) return;
            const key = toWorkspaceDateKey(rawDate, timezone);
            if (!key) return;
            if (!map[key]) map[key] = [];
            map[key].push(item);
        });
        return map;
    }, [contents, timezone]);

    const todayKey = toWorkspaceDateKey(new Date(), timezone);

    const cells = [];
    for (let i = 0; i < firstDay; i++) cells.push(null);
    for (let day = 1; day <= daysInMonth; day++) cells.push(day);
    while (cells.length % 7) cells.push(null);

    const monthLabel = cursor.toLocaleString('default', { month: 'long', year: 'numeric' });
    const unscheduledCount = contents.filter((c) => !c.scheduled_at && !c.published_at).length;
    const topDays = useMemo(() => {
        const list = bestTimes?.by_day || [];
        return new Set(list.slice(0, 2).map((d) => d.day_index));
    }, [bestTimes]);
    const topSlots = bestTimes?.top_slots || [];

    return (
        <div className="card p-4 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 className="text-xl font-semibold text-gray-900">{monthLabel}</h3>
                    {unscheduledCount > 0 && (
                        <p className="text-xs text-gray-500">
                            {unscheduledCount} unscheduled idea(s) or draft(s). Set a schedule date to place them on the calendar.
                        </p>
                    )}
                </div>
                <div className="flex items-center gap-1">
                    <IconButton icon="chevronLeft" label="Previous month" onClick={() => setCursor(new Date(year, month - 1, 1))} />
                    <button
                        type="button"
                        onClick={() => {
                            const d = new Date();
                            setCursor(new Date(d.getFullYear(), d.getMonth(), 1));
                        }}
                        className="btn btn-sm btn-secondary"
                    >
                        Today
                    </button>
                    <IconButton icon="chevronRight" label="Next month" onClick={() => setCursor(new Date(year, month + 1, 1))} />
                </div>
            </div>

            <div className="-mx-2 overflow-x-auto px-2">
                <div className="min-w-[640px] space-y-1">
                    <div className="grid grid-cols-7 gap-1 text-center text-xs font-semibold text-gray-500">
                {DAYS.map((d, idx) => (
                    <div key={d} className="py-1 flex items-center justify-center gap-1">
                        <span>{d}</span>
                        {topDays.has(idx) && <Icon name="star" className="h-3.5 w-3.5 text-amber-600" title="Top performing day" />}
                    </div>
                ))}
            </div>

            <div className="grid grid-cols-7 gap-px overflow-hidden rounded-lg border border-gray-200 bg-gray-200">
                {cells.map((day, idx) => {
                    if (!day) {
                        return <div key={`empty-${idx}`} className="min-h-32 bg-gray-50" />;
                    }
                    const key = `${year}-${String(month + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
                    const dayItems = itemsByDate[key] || [];
                    const isToday = key === todayKey;

                    return (
                        <div
                            key={key}
                            className={`min-h-32 p-1.5 ${
                                isToday ? 'bg-indigo-50' : 'bg-white'
                            }`}
                        >
                            <div className={`mb-1 text-right text-xs font-semibold ${isToday ? 'text-indigo-700' : 'text-gray-500'}`}>
                                {day}
                            </div>
                            <div className="space-y-1">
                                {dayItems.map((item) => (
                                    <div
                                        key={item.id}
                                        className={`flex w-full items-center gap-1 rounded-md px-1.5 py-1 text-xs ${
                                            item.publish_error
                                                ? 'bg-red-50'
                                                : 'bg-gray-100 hover:bg-gray-200'
                                        }`}
                                    >
                                        <button
                                            type="button"
                                            onClick={() => onSelectItem(item)}
                                            title={`${item.title} (${item.status}${
                                                item.scheduled_at || item.published_at
                                                    ? ` · ${formatWorkspaceTime(item.scheduled_at || item.published_at, timezone)} (${timezone})`
                                                    : ''
                                            })${item.publish_error ? ` · Failed: ${item.publish_error}` : ''}`}
                                            className="flex min-w-0 flex-1 items-center gap-1 text-left"
                                        >
                                            <PlatformIcon platform={item.platform} className="h-3.5 w-3.5" />
                                            {item.publish_error && <Icon name="alert" className="h-3.5 w-3.5 text-red-600" title="Publish failed" />}
                                            {['queued', 'publishing', 'retrying'].includes(item.publish_state) && (
                                                <Icon name="clock" className="h-3.5 w-3.5 text-indigo-600" title={item.publish_state} />
                                            )}
                                            {!item.publish_error && item.status === 'published' && (
                                                <Icon name="check" className="h-3.5 w-3.5 text-green-700" title="Published" />
                                            )}
                                            <span className="truncate text-gray-800">{item.title}</span>
                                        </button>
                                        {item.publish_error && item.publish_state !== 'needs_review' && canManage && onRetryItem && (
                                            <button
                                                type="button"
                                                disabled={isRetrying}
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    onRetryItem(item);
                                                }}
                                                title="Retry publish now"
                                                className="btn btn-sm btn-primary shrink-0"
                                            >
                                                Retry
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    );
                })}
                    </div>
                </div>
            </div>
            {topSlots.length > 0 && (
                <p className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-600">
                    <span className="font-medium text-gray-900">
                        Best posting slots {bestTimes?.timezone ? `(${bestTimes.timezone})` : ''}{bestTimes?.sample_size > 0 ? `, from ${bestTimes.sample_size} posts` : ', strategy defaults'}
                    </span>
                    {topSlots.slice(0, 4).map((slot, i) => (
                        <span key={`${slot.label}-${i}`}>
                            {slot.label}
                            {slot.avg_views > 0 && `, ${slot.avg_views.toLocaleString()} avg views`}
                        </span>
                    ))}
                </p>
            )}
        </div>
    );
}
