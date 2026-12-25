import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import StoryDrawer from './StoryDrawer';
import { useMe } from '../hooks/useMe';

const PRODUCTION_STAGES = [
    { id: 'script', label: '📝 Script', badge: 'bg-slate-100 text-slate-700' },
    { id: 'voiceover', label: '🎙️ Voiceover', badge: 'bg-violet-100 text-violet-800' },
    { id: 'video', label: '🎬 Video', badge: 'bg-blue-100 text-blue-800' },
    { id: 'thumbnail', label: '🖼️ Thumbnail', badge: 'bg-amber-100 text-amber-800' },
    { id: 'ready', label: '✅ Ready', badge: 'bg-green-100 text-green-800' },
    { id: 'published', label: '🚀 Published', badge: 'bg-emerald-100 text-emerald-800' },
    { id: 'hold', label: '⏸️ Hold', badge: 'bg-yellow-100 text-yellow-800' },
    { id: 'dropped', label: '🗑️ Dropped', badge: 'bg-red-100 text-red-700' },
];

const fmtMetric = (val) => (val === null || val === undefined ? 'not available' : Number(val).toLocaleString());

const stageMeta = (stage) => PRODUCTION_STAGES.find((s) => s.id === stage) || PRODUCTION_STAGES[0];

const platformBadge = (platform) =>
    platform === 'youtube'
        ? 'bg-red-100 text-red-700'
        : platform === 'facebook'
            ? 'bg-blue-100 text-blue-700'
            : 'bg-pink-100 text-pink-700';

export default function StoriesTab({
    stories = [],
    brands = [],
    accounts = [],
    brandFilter = '',
    setBrandFilter = null,
    canManage = false,
    onSaved,
}) {
    const navigate = useNavigate();
    const { data: me } = useMe();
    const workspaceTz = me?.workspace?.timezone || 'Asia/Kolkata';

    const [stageFilter, setStageFilter] = useState('all');
    const [seriesFilter, setSeriesFilter] = useState('');
    const [labelFilter, setLabelFilter] = useState('');
    const [missingPlatformFilter, setMissingPlatformFilter] = useState('');
    const [sortBy, setSortBy] = useState('newest');
    const [search, setSearch] = useState('');
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [activeStoryId, setActiveStoryId] = useState(null);

    const seriesOptions = useMemo(
        () => [...new Set(stories.map((s) => s.series).filter(Boolean))].sort(),
        [stories]
    );
    const labelOptions = useMemo(
        () => [...new Set(stories.flatMap((s) => s.labels || []).filter(Boolean))].sort(),
        [stories]
    );

    const stageCounts = useMemo(() => {
        const counts = { all: 0 };
        PRODUCTION_STAGES.forEach((s) => { counts[s.id] = 0; });
        stories.forEach((s) => {
            if (brandFilter && String(s.social_brand_id) !== String(brandFilter)) return;
            counts.all += 1;
            const st = s.production_stage || 'script';
            if (counts[st] !== undefined) counts[st] += 1;
        });
        return counts;
    }, [stories, brandFilter]);

    const filteredStories = useMemo(() => {
        const q = search.trim().toLowerCase();
        const list = stories.filter((s) => {
            if (brandFilter && String(s.social_brand_id) !== String(brandFilter)) return false;
            if (stageFilter !== 'all' && (s.production_stage || 'script') !== stageFilter) return false;
            if (seriesFilter && s.series !== seriesFilter) return false;
            if (labelFilter && !(s.labels || []).includes(labelFilter)) return false;
            if (missingPlatformFilter) {
                if ((s.production_stage || '') !== 'published') return false;
                if ((s.platforms_live || []).includes(missingPlatformFilter)) return false;
            }
            if (
                q &&
                !`${s.title} ${s.series || ''} ${(s.labels || []).join(' ')} ${s.notes || ''} ${s.brand?.name || ''}`
                    .toLowerCase()
                    .includes(q)
            ) {
                return false;
            }
            return true;
        });
        if (sortBy === 'total_views') {
            return [...list].sort((a, b) => (b.total_views ?? -1) - (a.total_views ?? -1));
        }
        return list;
    }, [stories, brandFilter, stageFilter, seriesFilter, labelFilter, missingPlatformFilter, sortBy, search]);

    const formatPlatformChip = (story, platform) => {
        const short = platform === 'instagram' ? 'IG' : platform === 'facebook' ? 'FB' : 'YT';
        const st = story.platform_statuses?.[platform];
        if (st === 'live') return { text: `${short}: live`, cls: 'bg-green-50 text-green-700' };
        if (st === 'failed') return { text: `${short}: failed`, cls: 'bg-red-50 text-red-700' };
        if (st === 'scheduled') {
            const p = (story.posts || []).find((x) => x.platform === platform && x.status === 'scheduled');
            if (p?.scheduled_at) {
                const t = new Intl.DateTimeFormat(undefined, { timeZone: workspaceTz, timeStyle: 'short' }).format(
                    new Date(p.scheduled_at)
                );
                return { text: `${short}: scheduled ${t}`, cls: 'bg-blue-50 text-blue-700' };
            }
            return { text: `${short}: scheduled`, cls: 'bg-blue-50 text-blue-700' };
        }
        if (st === 'draft') return { text: `${short}: draft`, cls: platformBadge(platform) };
        return { text: `${short}: not posted`, cls: 'bg-gray-100 text-gray-500' };
    };

    return (
        <div className="space-y-4">
            {/* Toolbar */}
            <div className="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Search stories, series, labels…"
                            className="w-56 rounded-lg border border-gray-200 px-3 py-1.5 text-xs focus:border-indigo-500 focus:outline-none"
                        />
                        {brands.length > 0 && setBrandFilter && (
                            <select
                                value={brandFilter}
                                onChange={(e) => setBrandFilter(e.target.value)}
                                className="rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs text-gray-700"
                            >
                                <option value="">All Brands</option>
                                {brands.map((b) => (
                                    <option key={b.id} value={b.id}>{b.name}</option>
                                ))}
                            </select>
                        )}
                        {seriesOptions.length > 0 && (
                            <select
                                value={seriesFilter}
                                onChange={(e) => setSeriesFilter(e.target.value)}
                                className="rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs text-gray-700"
                            >
                                <option value="">All Series</option>
                                {seriesOptions.map((s) => (
                                    <option key={s} value={s}>{s}</option>
                                ))}
                            </select>
                        )}
                        {labelOptions.length > 0 && (
                            <select
                                value={labelFilter}
                                onChange={(e) => setLabelFilter(e.target.value)}
                                className="rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs text-gray-700"
                            >
                                <option value="">All Labels</option>
                                {labelOptions.map((l) => (
                                    <option key={l} value={l}>#{l}</option>
                                ))}
                            </select>
                        )}
                        <select
                            value={missingPlatformFilter}
                            onChange={(e) => setMissingPlatformFilter(e.target.value)}
                            className="rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs text-gray-700"
                        >
                            <option value="">Published missing on…</option>
                            <option value="instagram">Missing on Instagram</option>
                            <option value="facebook">Missing on Facebook</option>
                            <option value="youtube">Missing on YouTube</option>
                        </select>
                        <select
                            value={sortBy}
                            onChange={(e) => setSortBy(e.target.value)}
                            className="rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs text-gray-700"
                        >
                            <option value="newest">Sort: Newest</option>
                            <option value="total_views">Sort: Most Views</option>
                        </select>
                    </div>
                    {canManage && (
                        <button
                            type="button"
                            onClick={() => {
                                setActiveStoryId(null);
                                setDrawerOpen(true);
                            }}
                            className="rounded-xl bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700"
                        >
                            + New Story
                        </button>
                    )}
                </div>

                {/* Stage filters */}
                <div className="flex flex-wrap items-center gap-1.5 border-t border-gray-100 pt-2.5">
                    <span className="mr-1 text-[11px] font-semibold text-gray-400">Stage:</span>
                    <button
                        type="button"
                        onClick={() => setStageFilter('all')}
                        className={`rounded-lg px-2.5 py-1 text-[11px] font-medium transition ${
                            stageFilter === 'all' ? 'bg-gray-800 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                        }`}
                    >
                        All ({stageCounts.all})
                    </button>
                    {PRODUCTION_STAGES.map((ps) => (
                        <button
                            key={ps.id}
                            type="button"
                            onClick={() => setStageFilter(ps.id)}
                            className={`rounded-lg px-2.5 py-1 text-[11px] font-medium transition ${
                                stageFilter === ps.id
                                    ? 'bg-indigo-600 text-white shadow-sm'
                                    : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                            }`}
                        >
                            {ps.label} ({stageCounts[ps.id] ?? 0})
                        </button>
                    ))}
                </div>
            </div>

            {/* Story Cards */}
            {filteredStories.length === 0 ? (
                <div className="rounded-2xl border border-gray-200 bg-white p-10 text-center text-sm text-gray-500 shadow-sm">
                    {stories.length === 0
                        ? 'No stories yet. Create a story to manage one video across Instagram, Facebook, and YouTube.'
                        : 'No stories match the current filters.'}
                </div>
            ) : (
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                    {filteredStories.map((story) => (
                        <button
                            key={story.id}
                            type="button"
                            onClick={() => {
                                setActiveStoryId(story.id);
                                setDrawerOpen(true);
                            }}
                            className="w-full rounded-2xl border border-gray-200 bg-white p-4 text-left shadow-sm transition hover:border-indigo-300 hover:shadow"
                        >
                            <div className="flex flex-wrap items-center gap-1.5">
                                <span className="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-700">
                                    S#{story.id}
                                </span>
                                <span className={`rounded px-2 py-0.5 text-[11px] font-medium ${stageMeta(story.production_stage || 'script').badge}`}>
                                    {stageMeta(story.production_stage || 'script').label}
                                </span>
                                {story.brand?.name && (
                                    <span className="rounded bg-gray-100 px-2 py-0.5 text-[10px] text-gray-600">
                                        {story.brand.name}
                                    </span>
                                )}
                                {story.series && (
                                    <span className="rounded bg-violet-50 px-2 py-0.5 text-[10px] font-medium text-violet-700">
                                        {story.series}
                                    </span>
                                )}
                                {(story.labels || []).map((lbl) => (
                                    <span key={lbl} className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600">
                                        #{lbl}
                                    </span>
                                ))}
                            </div>

                            <div className="mt-2 truncate text-sm font-semibold text-gray-900">
                                {story.title}
                            </div>

                            {story.notes && (
                                <p className="mt-1 line-clamp-2 text-xs text-gray-500">
                                    {story.notes}
                                </p>
                            )}

                            {(story.platforms_live?.length > 0 || story.total_views !== null || story.total_likes !== null) && (
                                <div className="mt-2 flex flex-wrap gap-3 text-[11px] text-gray-600">
                                    <span>Views: <strong>{fmtMetric(story.total_views)}</strong></span>
                                    <span>Likes: <strong>{fmtMetric(story.total_likes)}</strong></span>
                                </div>
                            )}

                            <div className="mt-3 flex flex-wrap items-center gap-1.5">
                                {['instagram', 'facebook', 'youtube'].map((plat) => {
                                    const chip = formatPlatformChip(story, plat);
                                    return (
                                        <span key={plat} className={`rounded px-2 py-0.5 text-[11px] font-medium ${chip.cls}`}>
                                            {chip.text}
                                        </span>
                                    );
                                })}
                                {story.drive_folder_id && (
                                    <a
                                        href={`https://drive.google.com/drive/folders/${story.drive_folder_id}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        onClick={(e) => e.stopPropagation()}
                                        className="ml-auto rounded border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 hover:bg-amber-100"
                                    >
                                        📁 Open Drive ↗
                                    </a>
                                )}
                            </div>
                        </button>
                    ))}
                </div>
            )}

            {drawerOpen && (
                <StoryDrawer
                    storyId={activeStoryId}
                    brands={brands}
                    accounts={accounts}
                    defaultBrandId={brandFilter}
                    canManage={canManage}
                    workspaceTz={workspaceTz}
                    onClose={() => setDrawerOpen(false)}
                    onSaved={() => onSaved?.()}
                    onViewPost={(postId) => {
                        setDrawerOpen(false);
                        navigate(`/social/contents/${postId}`);
                    }}
                    onEditPost={(postId) => {
                        setDrawerOpen(false);
                        navigate(`/social/contents/${postId}`);
                    }}
                />
            )}
        </div>
    );
}
