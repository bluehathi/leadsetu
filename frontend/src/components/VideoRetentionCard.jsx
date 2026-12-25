import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { socialApi } from '../api/social';

function formatSec(sec) {
    if (sec == null) return '0:00';
    const s = Math.max(0, Math.round(sec));
    const m = Math.floor(s / 60);
    const rem = s % 60;
    return `${m}:${String(rem).padStart(2, '0')}`;
}

export default function VideoRetentionCard({ accountId, videoId, platform, durationSeconds }) {
    const qc = useQueryClient();
    const [hovered, setHovered] = useState(null);

    const { data, isLoading, isError, error } = useQuery({
        queryKey: ['social-video-retention', accountId, videoId],
        queryFn: () => socialApi.getVideoRetention(accountId, videoId, false, durationSeconds),
        enabled: Boolean(accountId && videoId && (platform === 'youtube' || platform === 'instagram')),
    });

    const refreshMut = useMutation({
        mutationFn: () => socialApi.getVideoRetention(accountId, videoId, true, durationSeconds),
        onSuccess: (fresh) => {
            qc.setQueryData(['social-video-retention', accountId, videoId], fresh);
        },
    });

    if (platform !== 'youtube' && platform !== 'instagram') {
        return null;
    }

    const points = data?.points ?? [];
    const drops = data?.biggest_drops ?? [];
    const dropSet = new Set(drops.map((d) => d.elapsed_ratio));
    const summary = data?.summary;

    // SVG chart geometry for YouTube retention curve
    const width = 760;
    const height = 220;
    const padL = 44;
    const padR = 16;
    const padT = 16;
    const padB = 28;
    const plotW = width - padL - padR;
    const plotH = height - padT - padB;

    const maxRatio = Math.max(1.0, ...points.map((p) => Number(p.watch_ratio || 0)));
    // Points read from a screenshot are not evenly spaced, so place them by time.
    const xFor = (idx) => padL + Math.min(1, Number(points[idx]?.elapsed_ratio || 0)) * plotW;
    const yFor = (val) => padT + plotH - (Math.max(0, Number(val || 0)) / maxRatio) * plotH;

    const linePath = points
        .map((p, i) => `${i === 0 ? 'M' : 'L'} ${xFor(i).toFixed(1)} ${yFor(p.watch_ratio).toFixed(1)}`)
        .join(' ');
    const areaPath =
        points.length > 0
            ? `${linePath} L ${xFor(points.length - 1).toFixed(1)} ${(padT + plotH).toFixed(1)} L ${xFor(0).toFixed(1)} ${(padT + plotH).toFixed(1)} Z`
            : '';

    return (
        <div className="rounded-xl border border-gray-200 bg-white p-5 shadow-sm space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <div className="flex items-center gap-2">
                        <h2 className="text-base font-semibold text-gray-900">
                            {platform === 'instagram' ? 'Reels Audience Retention' : 'Audience Retention Curve'}
                        </h2>
                        {data?.source && (
                            <span
                                className={`rounded px-2 py-0.5 text-[11px] font-medium ${
                                    data.source === 'live' ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-600'
                                }`}
                            >
                                {data.source === 'live' ? 'Live API' : 'DB Cache'}
                            </span>
                        )}
                    </div>
                    <p className="text-xs text-gray-500">
                        {platform === 'instagram'
                            ? 'How many people skip early, and how long the rest stay.'
                            : 'Second-by-second audience watch ratio (red markers = biggest drop-off seconds).'}
                        {data?.fetched_at ? ` · Synced ${new Date(data.fetched_at).toLocaleString()}` : ''}
                    </p>
                </div>
                <button
                    type="button"
                    onClick={() => refreshMut.mutate()}
                    disabled={refreshMut.isPending}
                    className="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-100 disabled:opacity-50"
                >
                    {refreshMut.isPending ? 'Syncing Retention…' : 'Refresh Retention'}
                </button>
            </div>

            {refreshMut.isError && (
                <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                    {refreshMut.error?.response?.data?.message || 'Failed to sync retention data.'}
                </div>
            )}

            {platform === 'instagram' && summary && (
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                            <div className="text-[11px] font-medium text-gray-500">Skipped in first 3s</div>
                            <div className="mt-1 text-xl font-bold text-gray-900">
                                {summary.reels_skip_rate !== null ? `${summary.reels_skip_rate}%` : '—'}
                            </div>
                            <div className="text-[11px] text-gray-400">Lower = stronger hook</div>
                        </div>
                        <div className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                            <div className="text-[11px] font-medium text-gray-500">Avg Watch Time</div>
                            <div className="mt-1 text-xl font-bold text-gray-900">
                                {summary.ig_reels_avg_watch_time_seconds !== null ? `${summary.ig_reels_avg_watch_time_seconds}s` : '—'}
                            </div>
                            <div className="text-[11px] text-gray-400">Per view average</div>
                        </div>
                        <div className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                            <div className="text-[11px] font-medium text-gray-500">Total Watch Time</div>
                            <div className="mt-1 text-xl font-bold text-gray-900">
                                {summary.ig_reels_video_view_total_time_seconds !== null
                                    ? `${Math.round(summary.ig_reels_video_view_total_time_seconds).toLocaleString()}s`
                                    : '—'}
                            </div>
                            <div className="text-[11px] text-gray-400">Includes replays</div>
                        </div>
                        <div className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                            <div className="text-[11px] font-medium text-gray-500">Avg % Watched</div>
                            <div className="mt-1 text-xl font-bold text-gray-900">
                                {summary.completion_ratio !== null ? `${(summary.completion_ratio * 100).toFixed(1)}%` : '—'}
                            </div>
                            <div className="text-[11px] text-gray-400">Avg watch / reel length</div>
                        </div>
                    </div>
            )}

            {isLoading ? (
                <div className="py-6 text-sm text-gray-500">Loading retention data…</div>
            ) : isError ? (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    {error?.response?.data?.message || 'Retention data is not available yet (YouTube typically publishes it 48h after upload).'}
                </div>
            ) : points.length === 0 ? (
                <p className="text-sm text-gray-500">
                    {data?.note || 'No YouTube retention curve available yet (YouTube Analytics typically has a 48–72 hour reporting lag).'}
                </p>
            ) : (
                <>
                    <div className="overflow-x-auto">
                        <svg viewBox={`0 0 ${width} ${height}`} className="w-full min-w-[520px] select-none">
                            {/* Horizontal grid lines */}
                            {[0, 0.25, 0.5, 0.75, 1].map((frac) => {
                                const val = maxRatio * frac;
                                const y = yFor(val);
                                return (
                                    <g key={frac}>
                                        <line x1={padL} y1={y} x2={width - padR} y2={y} stroke="#e5e7eb" strokeDasharray="3 3" />
                                        <text x={padL - 6} y={y + 3} textAnchor="end" fontSize="10" fill="#6b7280">
                                            {Math.round(val * 100)}%
                                        </text>
                                    </g>
                                );
                            })}

                            {/* Area + retention curve */}
                            <path d={areaPath} fill="rgba(79, 70, 229, 0.1)" />
                            <path d={linePath} fill="none" stroke="#4f46e5" strokeWidth="2.2" strokeLinejoin="round" />

                            {/* Biggest drop-off markers in red */}
                            {points.map((p, i) => {
                                if (!dropSet.has(p.elapsed_ratio)) return null;
                                const cx = xFor(i);
                                const cy = yFor(p.watch_ratio);
                                return (
                                    <g key={`drop-${p.elapsed_ratio}`}>
                                        <line
                                            x1={cx}
                                            y1={padT}
                                            x2={cx}
                                            y2={padT + plotH}
                                            stroke="#ef4444"
                                            strokeWidth="1.2"
                                            strokeDasharray="3 3"
                                        />
                                        <circle cx={cx} cy={cy} r="4.5" fill="#dc2626" stroke="#ffffff" strokeWidth="1.5" />
                                    </g>
                                );
                            })}

                            {/* Interactive hover targets */}
                            {points.map((p, i) => (
                                <circle
                                    key={p.elapsed_ratio}
                                    cx={xFor(i)}
                                    cy={yFor(p.watch_ratio)}
                                    r="6"
                                    fill="transparent"
                                    className="cursor-pointer"
                                    onMouseEnter={() => setHovered({ ...p, i })}
                                    onMouseLeave={() => setHovered(null)}
                                />
                            ))}

                            {/* X-axis labels */}
                            {[0, 0.25, 0.5, 0.75, 1].map((frac) => {
                                const idx = Math.min(points.length - 1, Math.round(frac * (points.length - 1)));
                                const pt = points[idx];
                                return (
                                    <text
                                        key={`x-${frac}`}
                                        x={xFor(idx)}
                                        y={height - 6}
                                        textAnchor="middle"
                                        fontSize="10"
                                        fill="#6b7280"
                                    >
                                        {formatSec(pt?.second)}
                                    </text>
                                );
                            })}
                        </svg>
                    </div>

                    {platform === 'instagram' && <p className="text-[11px] text-gray-500">{data?.note}</p>}

                    {hovered && (
                        <div className="rounded-lg border border-indigo-100 bg-indigo-50/70 px-3 py-1.5 text-xs text-indigo-900">
                            At <strong>{formatSec(hovered.second)}</strong> ({Math.round(hovered.elapsed_ratio * 100)}%):{' '}
                            <strong>{(hovered.watch_ratio * 100).toFixed(1)}%</strong> watching
                            {hovered.relative_performance !== null &&
                                ` · Relative performance: ${hovered.relative_performance.toFixed(2)}x`}
                        </div>
                    )}

                    {drops.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 pt-1">
                            <span className="text-xs font-semibold text-red-700">Biggest Drop Seconds:</span>
                            {drops.map((d) => (
                                <span
                                    key={`${d.second}-${d.elapsed_ratio}`}
                                    className="inline-flex items-center gap-1 rounded-full border border-red-200 bg-red-50 px-2.5 py-0.5 text-xs font-medium text-red-700"
                                >
                                    <span className="h-2 w-2 rounded-full bg-red-600" />
                                    {formatSec(d.second)} (−{(d.drop * 100).toFixed(1)}%)
                                </span>
                            ))}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
