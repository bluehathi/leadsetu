import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import StoryDrawer from './StoryDrawer';
import { useMe } from '../hooks/useMe';
import Icon, { PlatformIcon } from './icons';
import { EmptyState, PRODUCTION_STAGE_META, StageBadge } from './studio';

const PRODUCTION_STAGES = Object.entries(PRODUCTION_STAGE_META).map(([id, meta]) => ({ id, label: meta.label }));

const fmtMetric = (val) => (val === null || val === undefined ? 'n/a' : Number(val).toLocaleString());

const stageMeta = (stage) => PRODUCTION_STAGES.find((s) => s.id === stage) || PRODUCTION_STAGES[0];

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
        const st = story.platform_statuses?.[platform];
        if (st === 'live') return { text: 'Live', cls: 'font-medium text-green-800' };
        if (st === 'failed') return { text: 'Failed', cls: 'font-medium text-red-700' };
        if (st === 'scheduled') {
            const p = (story.posts || []).find((x) => x.platform === platform && x.status === 'scheduled');
            if (p?.scheduled_at) {
                const t = new Intl.DateTimeFormat(undefined, { timeZone: workspaceTz, timeStyle: 'short' }).format(
                    new Date(p.scheduled_at)
                );
                return { text: `Scheduled ${t}`, cls: 'font-medium text-indigo-700' };
            }
            return { text: 'Scheduled', cls: 'font-medium text-indigo-700' };
        }
        if (st === 'draft') return { text: 'Draft', cls: 'text-gray-700' };
        return { text: 'Not posted', cls: 'text-gray-500' };
    };

    const visibleStages = stageFilter === 'all' ? PRODUCTION_STAGES : PRODUCTION_STAGES.filter((s) => s.id === stageFilter);

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2">
                <div className="relative min-w-44 flex-1 sm:max-w-xs">
                    <Icon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        aria-label="Search stories"
                        placeholder="Search stories, series, labels…"
                        className="control w-full pl-9"
                    />
                </div>
                <select value={stageFilter} onChange={(e) => setStageFilter(e.target.value)} aria-label="Stage" className="control">
                    <option value="all">All stages ({stageCounts.all})</option>
                    {PRODUCTION_STAGES.map((ps) => (
                        <option key={ps.id} value={ps.id}>{ps.label} ({stageCounts[ps.id] ?? 0})</option>
                    ))}
                </select>
                {seriesOptions.length > 0 && (
                    <select value={seriesFilter} onChange={(e) => setSeriesFilter(e.target.value)} aria-label="Series" className="control max-w-36">
                        <option value="">All series</option>
                        {seriesOptions.map((s) => (
                            <option key={s} value={s}>{s}</option>
                        ))}
                    </select>
                )}
                {labelOptions.length > 0 && (
                    <select value={labelFilter} onChange={(e) => setLabelFilter(e.target.value)} aria-label="Label" className="control max-w-36">
                        <option value="">All labels</option>
                        {labelOptions.map((l) => (
                            <option key={l} value={l}>#{l}</option>
                        ))}
                    </select>
                )}
                <select value={missingPlatformFilter} onChange={(e) => setMissingPlatformFilter(e.target.value)} aria-label="Published but missing on" className="control">
                    <option value="">Published, missing on…</option>
                    <option value="instagram">Missing on Instagram</option>
                    <option value="facebook">Missing on Facebook</option>
                    <option value="youtube">Missing on YouTube</option>
                </select>
                <select value={sortBy} onChange={(e) => setSortBy(e.target.value)} aria-label="Sort" className="control">
                    <option value="newest">Newest first</option>
                    <option value="total_views">Most views</option>
                </select>
                {canManage && (
                    <button
                        type="button"
                        onClick={() => {
                            setActiveStoryId(null);
                            setDrawerOpen(true);
                        }}
                        className="btn btn-primary ml-auto"
                    >
                        <Icon name="plus" />New story
                    </button>
                )}
            </div>

            {filteredStories.length === 0 ? (
                <EmptyState icon="film" title={stories.length === 0 ? 'No stories yet' : 'No stories match these filters'}>
                    {stories.length === 0 && 'Create a story to manage one video across Instagram, Facebook, and YouTube.'}
                </EmptyState>
            ) : (
                <div className="-mx-4 overflow-x-auto px-4 pb-3 lg:-mx-7 lg:px-7">
                    <div className="flex items-start gap-3">
                        {visibleStages.map((stage) => {
                            const column = filteredStories.filter((s) => stageMeta(s.production_stage || 'script').id === stage.id);
                            // Empty stages stay visible as a narrow column so the pipeline order is always clear.
                            if (column.length === 0) {
                                return (
                                    <div key={stage.id} className="w-28 shrink-0 rounded-xl border border-dashed border-gray-300 px-3 py-2.5">
                                        <StageBadge stage={stage.id} />
                                        <p className="mt-1 text-xs text-gray-500">Empty</p>
                                    </div>
                                );
                            }
                            return (
                                <section key={stage.id} aria-label={stage.label} className={`shrink-0 rounded-xl bg-gray-200/60 p-2 ${visibleStages.length === 1 ? 'w-full' : 'w-72'}`}>
                                    <header className="flex items-center justify-between px-1.5 pb-2 pt-0.5">
                                        <StageBadge stage={stage.id} />
                                        <span className="text-xs tabular-nums text-gray-600">{column.length}</span>
                                    </header>
                                    <div className={visibleStages.length === 1 ? 'grid gap-2 sm:grid-cols-2 xl:grid-cols-3' : 'space-y-2'}>
                                        {column.map((story) => (
                                            <div key={story.id} className="relative rounded-lg border border-gray-200 bg-white p-3 transition hover:border-gray-400">
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setActiveStoryId(story.id);
                                                        setDrawerOpen(true);
                                                    }}
                                                    className="block w-full text-left text-sm font-medium leading-snug text-gray-900 after:absolute after:inset-0 after:rounded-lg"
                                                >
                                                    {story.title}
                                                </button>
                                                <p className="mt-1 text-xs text-gray-500">
                                                    {[story.brand?.name, story.series].filter(Boolean).join(' · ')} <span className="tabular-nums">S#{story.id}</span>
                                                </p>
                                                {story.notes && <p className="mt-1.5 line-clamp-2 text-xs text-gray-600">{story.notes}</p>}
                                                {(story.labels || []).length > 0 && (
                                                    <p className="mt-1.5 text-xs text-gray-500">{story.labels.map((l) => `#${l}`).join(' ')}</p>
                                                )}
                                                <ul className="mt-2.5 space-y-1 border-t border-gray-200 pt-2.5">
                                                    {['instagram', 'facebook', 'youtube'].map((plat) => {
                                                        const chip = formatPlatformChip(story, plat);
                                                        return (
                                                            <li key={plat} className="flex items-center gap-2 text-xs">
                                                                <PlatformIcon platform={plat} className="h-3.5 w-3.5" />
                                                                <span className={chip.cls}>{chip.text}</span>
                                                            </li>
                                                        );
                                                    })}
                                                </ul>
                                                {(story.platforms_live?.length > 0 || story.total_views !== null || story.total_likes !== null) && (
                                                    <p className="mt-2.5 flex gap-4 text-xs text-gray-500">
                                                        <span>Views <strong className="font-semibold tabular-nums text-gray-900">{fmtMetric(story.total_views)}</strong></span>
                                                        <span>Likes <strong className="font-semibold tabular-nums text-gray-900">{fmtMetric(story.total_likes)}</strong></span>
                                                    </p>
                                                )}
                                                {story.drive_folder_id && (
                                                    <a
                                                        href={`https://drive.google.com/drive/folders/${story.drive_folder_id}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="link relative z-[1] mt-2 inline-flex items-center gap-1 text-xs"
                                                    >
                                                        <Icon name="folder" className="h-3.5 w-3.5" />Open Drive folder
                                                    </a>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                </section>
                            );
                        })}
                    </div>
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
