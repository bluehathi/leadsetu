import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { socialApi } from '../api/social';

const FINDINGS = {
    weak_opening: ['Weak opening', 'bg-red-50 text-red-700', 'More people than usual skip in the first 3 seconds.'],
    loses_viewers_later: ['Loses viewers later', 'bg-amber-50 text-amber-800', 'The opening works, but people leave earlier than usual.'],
    holds_better_than_usual: ['Better than usual', 'bg-green-50 text-green-700', 'Holds viewers better than your other Reels.'],
    usual: ['Usual', 'bg-gray-100 text-gray-600', 'Close to your other Reels.'],
};
const show = (value, unit) => (value == null ? '—' : `${value}${unit}`);

/** Instagram Reels compared by how well they hold viewers. */
export default function ReelWatchTable({ accountId }) {
    const [days, setDays] = useState(30);
    const { data, isLoading, isError } = useQuery({
        queryKey: ['social-reel-watch', String(accountId), days],
        queryFn: () => socialApi.getReelWatch(accountId, days),
    });
    const reels = data?.reels ?? [];
    const usual = data?.usual;

    return (
        <div className="space-y-3 rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-base font-semibold text-gray-900">How Reels hold viewers</h2>
                    <p className="text-xs text-gray-500">
                        {usual && usual.skip_rate_3s == null && usual.percent_watched == null
                            ? `Comparisons appear once ${usual.min_reels_needed} Reels have watch data.`
                            : `Your usual: ${show(usual?.skip_rate_3s, '%')} skip early, ${show(usual?.avg_watch_seconds, 's')} watched (${show(usual?.percent_watched, '%')} of the Reel).`}
                    </p>
                </div>
                <select
                    aria-label="Period"
                    value={days}
                    onChange={(e) => setDays(Number(e.target.value))}
                    className="rounded-lg border px-2.5 py-1.5 text-xs"
                >
                    <option value={30}>Last 30 days</option>
                    <option value={90}>Last 90 days</option>
                    <option value={365}>Last year</option>
                </select>
            </div>
            {isLoading ? (
                <p className="text-sm text-gray-500">Loading watch data…</p>
            ) : isError ? (
                <p className="text-sm text-red-600">Could not load watch data.</p>
            ) : reels.length === 0 ? (
                <p className="text-sm text-gray-500">No watch data for this period. Reels appear about 48 hours after publishing.</p>
            ) : (
                <div className="overflow-x-auto rounded-lg border border-gray-100">
                    <table className="min-w-full divide-y divide-gray-100 text-sm">
                        <thead className="bg-gray-50 text-left text-xs font-medium text-gray-500">
                            <tr>
                                <th className="px-3 py-2">Reel</th>
                                <th className="px-3 py-2 text-right">Views</th>
                                <th className="px-3 py-2 text-right">Reposts</th>
                                <th className="px-3 py-2 text-right">Skipped in 3s</th>
                                <th className="px-3 py-2 text-right">Avg watched</th>
                                <th className="px-3 py-2 text-right">% watched</th>
                                <th className="px-3 py-2">Finding</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {reels.map((reel) => {
                                const [label, color, help] = FINDINGS[reel.finding] ?? [];
                                return (
                                    <tr key={reel.video_id} className="hover:bg-gray-50">
                                        <td className="max-w-xs px-3 py-2">
                                            <Link
                                                to={`/social/accounts/${accountId}/videos/${reel.video_id}/analytics`}
                                                className="line-clamp-2 font-medium text-indigo-700 hover:underline"
                                            >
                                                {reel.title || 'Untitled Reel'}
                                            </Link>
                                            <span className="text-xs text-gray-400">
                                                {new Date(reel.published_at).toLocaleDateString()}
                                                {reel.has_retention_graph ? ' · 📈 graph saved' : ''}
                                            </span>
                                        </td>
                                        <td className="px-3 py-2 text-right">{reel.views == null ? '—' : reel.views.toLocaleString()}</td>
                                        <td className="px-3 py-2 text-right">{reel.reposts == null ? '—' : reel.reposts.toLocaleString()}</td>
                                        <td className="px-3 py-2 text-right">{show(reel.skip_rate_3s, '%')}</td>
                                        <td className="whitespace-nowrap px-3 py-2 text-right">
                                            {show(reel.avg_watch_seconds, 's')}
                                            {reel.duration_seconds ? <span className="text-gray-400"> / {reel.duration_seconds}s</span> : ''}
                                        </td>
                                        <td className="px-3 py-2 text-right">{show(reel.percent_watched, '%')}</td>
                                        <td className="px-3 py-2">
                                            {label ? <span title={help} className={`whitespace-nowrap rounded px-2 py-0.5 text-xs font-medium ${color}`}>{label}</span> : '—'}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
