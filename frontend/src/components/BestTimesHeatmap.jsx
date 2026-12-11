import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { socialApi } from '../api/social';

const DAYS = [
    { idx: 1, label: 'Mon' },
    { idx: 2, label: 'Tue' },
    { idx: 3, label: 'Wed' },
    { idx: 4, label: 'Thu' },
    { idx: 5, label: 'Fri' },
    { idx: 6, label: 'Sat' },
    { idx: 0, label: 'Sun' },
];

export default function BestTimesHeatmap({ brandFilter, platformFilter }) {
    const [hovered, setHovered] = useState(null);

    const { data, isLoading } = useQuery({
        queryKey: ['social-best-posting-times', brandFilter, platformFilter],
        queryFn: () =>
            socialApi.getBestPostingTimes({
                ...(brandFilter ? { brand_id: brandFilter } : {}),
                ...(platformFilter ? { platform: platformFilter } : {}),
            }),
    });

    const slots = data?.slots ?? [];
    const topSlots = data?.top_slots ?? [];

    if (isLoading) {
        return <div className="rounded-2xl border border-gray-200 bg-white p-4 text-xs text-gray-500 shadow-sm">Loading Best Posting Times heatmap…</div>;
    }

    if (slots.length === 0) {
        return null;
    }

    const slotMap = new Map();
    for (const s of slots) {
        slotMap.set(`${s.day_index}_${s.hour}`, s);
    }

    const maxMedian = Math.max(1, ...slots.map((s) => Number(s.median_views ?? s.avg_views ?? 0)));
    const activeHours = Array.from(new Set(slots.map((s) => s.hour))).sort((a, b) => a - b);
    const hoursToShow = activeHours.length > 0 ? activeHours : Array.from({ length: 24 }, (_, i) => i);

    const cellColor = (slot) => {
        if (!slot) return 'bg-gray-50 border-gray-100 text-gray-300';
        const val = slot.median_views ?? 0;
        if (val <= 0) {
            return slot.median_engagement > 0
                ? 'bg-indigo-100 border-indigo-200 text-indigo-800'
                : 'bg-gray-100 border-gray-200 text-gray-500';
        }
        const ratio = val / maxMedian;
        if (ratio >= 0.75) return 'bg-indigo-600 border-indigo-700 text-white';
        if (ratio >= 0.5) return 'bg-indigo-400 border-indigo-500 text-white';
        if (ratio >= 0.25) return 'bg-indigo-200 border-indigo-300 text-indigo-900';
        return 'bg-indigo-50 border-indigo-100 text-indigo-800';
    };

    return (
        <div className="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 className="text-sm font-semibold text-gray-900">Best Posting Times Heatmap (Median)</h3>
                    <p className="text-xs text-gray-500">
                        Based on {data.sample_size} historical posts ({data.timezone || 'Asia/Kolkata'})
                    </p>
                </div>
                {topSlots.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="text-[11px] font-medium text-gray-500">Top:</span>
                        {topSlots.slice(0, 3).map((s) => (
                            <span
                                key={s.label}
                                className="rounded-full bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-700"
                            >
                                ★ {s.label}
                                {s.median_views !== null ? ` (${s.median_views.toLocaleString()})` : ''}
                            </span>
                        ))}
                    </div>
                )}
            </div>

            <div className="overflow-x-auto">
                <div className="min-w-[540px] space-y-1">
                    <div className="grid gap-1" style={{ gridTemplateColumns: `48px repeat(${hoursToShow.length}, minmax(30px, 1fr))` }}>
                        <div />
                        {hoursToShow.map((h) => (
                            <div key={h} className="text-center text-[10px] font-medium text-gray-500">
                                {String(h).padStart(2, '0')}h
                            </div>
                        ))}
                    </div>
                    {DAYS.map((d) => (
                        <div
                            key={d.idx}
                            className="grid items-center gap-1"
                            style={{ gridTemplateColumns: `48px repeat(${hoursToShow.length}, minmax(30px, 1fr))` }}
                        >
                            <div className="text-xs font-semibold text-gray-600">{d.label}</div>
                            {hoursToShow.map((h) => {
                                const slot = slotMap.get(`${d.idx}_${h}`);
                                return (
                                    <button
                                        key={`${d.idx}-${h}`}
                                        type="button"
                                        onMouseEnter={() => slot && setHovered(slot)}
                                        onClick={() => slot && setHovered(slot)}
                                        className={`h-7 rounded border text-[10px] font-semibold transition ${cellColor(slot)}`}
                                        title={
                                            slot
                                                ? `${d.label} ${String(h).padStart(2, '0')}:00 · Median views: ${
                                                      slot.median_views !== null ? slot.median_views.toLocaleString() : 'N/A'
                                                  } · Posts: ${slot.sample_size}`
                                                : `${d.label} ${String(h).padStart(2, '0')}:00 · No posts`
                                        }
                                    >
                                        {slot ? slot.sample_size : ''}
                                    </button>
                                );
                            })}
                        </div>
                    ))}
                </div>
            </div>

            {hovered && (
                <div className="rounded-lg border border-indigo-100 bg-indigo-50/70 px-3 py-1.5 text-xs text-indigo-900">
                    <strong>{hovered.label || `${hovered.day} ${hovered.time_label}`}</strong>:{' '}
                    {hovered.median_views !== null
                        ? `${hovered.median_views.toLocaleString()} median views`
                        : 'Views N/A'}{' '}
                    · {hovered.median_engagement.toLocaleString()} median engagement · {hovered.sample_size} post(s)
                </div>
            )}
        </div>
    );
}
