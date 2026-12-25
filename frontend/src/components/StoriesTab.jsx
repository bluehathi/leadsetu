import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import StoryDrawer from './StoryDrawer';
import { useMe } from '../hooks/useMe';
import Icon, { PLATFORM_LABELS, PlatformIcon } from './icons';
import { EmptyState, FilterPill, IconButton, PRODUCTION_STAGE_META, StageBadge } from './studio';

const PRODUCTION_STAGES = Object.entries(PRODUCTION_STAGE_META).map(([id, meta]) => ({ id, label: meta.label }));

const fmtMetric = (val) => (val === null || val === undefined ? 'n/a' : Number(val).toLocaleString());

const PLATFORMS = ['instagram', 'facebook', 'youtube'];
const PAGE_SIZE = 25;
const NOT_POSTED = 'Not posted';

// Stages that still need work, as opposed to published, on hold or dropped.
const ACTIVE_STAGES = ['script', 'voiceover', 'video', 'thumbnail', 'ready'];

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

    const [stageFilter, setStageFilter] = useState(null);
    const [page, setPage] = useState(1);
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
        const counts = { all: 0, active: 0 };
        PRODUCTION_STAGES.forEach((s) => { counts[s.id] = 0; });
        stories.forEach((s) => {
            if (brandFilter && String(s.social_brand_id) !== String(brandFilter)) return;
            counts.all += 1;
            const st = s.production_stage || 'script';
            if (counts[st] !== undefined) counts[st] += 1;
            if (ACTIVE_STAGES.includes(st)) counts.active += 1;
        });
        return counts;
    }, [stories, brandFilter]);

    // Until a stage is picked, open on the work in progress, or on everything if there is none.
    const stage = stageFilter ?? (stageCounts.active > 0 || stageCounts.all === 0 ? 'active' : 'all');

    const filteredStories = useMemo(() => {
        const q = search.trim().toLowerCase();
        const list = stories.filter((s) => {
            if (brandFilter && String(s.social_brand_id) !== String(brandFilter)) return false;
            const st = s.production_stage || 'script';
            if (stage === 'active' ? !ACTIVE_STAGES.includes(st) : stage !== 'all' && st !== stage) return false;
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
    }, [stories, brandFilter, stage, seriesFilter, labelFilter, missingPlatformFilter, sortBy, search]);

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
        return { text: NOT_POSTED, cls: 'text-gray-500' };
    };

    const hasFilters = Boolean(search.trim() || seriesFilter || labelFilter || missingPlatformFilter);
    const pageCount = Math.max(1, Math.ceil(filteredStories.length / PAGE_SIZE));
    const currentPage = Math.min(page, pageCount);
    const pageStories = filteredStories.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE);
    const showBrand = !brandFilter && brands.length > 1;

    // Every filter change starts again from the first page.
    const change = (setter) => (value) => {
        setter(value);
        setPage(1);
    };
    const openStory = (id) => {
        setActiveStoryId(id);
        setDrawerOpen(true);
    };

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2">
                <div className="relative min-w-44 flex-1 sm:max-w-xs">
                    <Icon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => change(setSearch)(e.target.value)}
                        aria-label="Search stories"
                        placeholder="Search stories…"
                        className="control w-full pl-9"
                    />
                </div>
                {seriesOptions.length > 0 && (
                    <select value={seriesFilter} onChange={(e) => change(setSeriesFilter)(e.target.value)} aria-label="Series" className="control max-w-44">
                        <option value="">All series</option>
                        {seriesOptions.map((s) => (
                            <option key={s} value={s}>{s}</option>
                        ))}
                    </select>
                )}
                {labelOptions.length > 0 && (
                    <select value={labelFilter} onChange={(e) => change(setLabelFilter)(e.target.value)} aria-label="Label" className="control max-w-36">
                        <option value="">All labels</option>
                        {labelOptions.map((l) => (
                            <option key={l} value={l}>#{l}</option>
                        ))}
                    </select>
                )}
                <select
                    value={missingPlatformFilter}
                    onChange={(e) => {
                        change(setMissingPlatformFilter)(e.target.value);
                        // This filter only ever matches published stories.
                        if (e.target.value) setStageFilter('published');
                    }}
                    aria-label="Published but missing on"
                    className="control"
                >
                    <option value="">Published, missing on…</option>
                    <option value="instagram">Missing on Instagram</option>
                    <option value="facebook">Missing on Facebook</option>
                    <option value="youtube">Missing on YouTube</option>
                </select>
                <select value={sortBy} onChange={(e) => change(setSortBy)(e.target.value)} aria-label="Sort" className="control">
                    <option value="newest">Newest first</option>
                    <option value="total_views">Most views</option>
                </select>
                {canManage && (
                    <button type="button" onClick={() => openStory(null)} className="btn btn-primary ml-auto">
                        <Icon name="plus" />New story
                    </button>
                )}
            </div>

            <div role="group" aria-label="Stage" className="flex gap-1 overflow-x-auto pb-1 lg:flex-wrap lg:pb-0">
                <FilterPill active={stage === 'active'} onClick={() => change(setStageFilter)('active')} count={stageCounts.active}>In progress</FilterPill>
                <FilterPill active={stage === 'all'} onClick={() => change(setStageFilter)('all')} count={stageCounts.all}>All</FilterPill>
                {PRODUCTION_STAGES.map((ps) => (
                    <FilterPill key={ps.id} active={stage === ps.id} onClick={() => change(setStageFilter)(ps.id)} count={stageCounts[ps.id]} dot={PRODUCTION_STAGE_META[ps.id].dot}>
                        {ps.label}
                    </FilterPill>
                ))}
            </div>

            {filteredStories.length === 0 ? (
                <EmptyState icon="film" title={stories.length === 0 ? 'No stories yet' : 'No stories match in this stage'}>
                    {stories.length === 0 && 'Create a story to manage one video across Instagram, Facebook, and YouTube.'}
                    {stories.length > 0 && stage !== 'all' && (
                        <button type="button" onClick={() => change(setStageFilter)('all')} className="link">
                            {hasFilters ? 'Search all stages' : 'Show all stages'}
                        </button>
                    )}
                </EmptyState>
            ) : (
                <div className="card overflow-hidden">
                    <table className="w-full table-fixed text-left text-sm">
                        <thead className="hidden border-b border-gray-200 text-xs text-gray-500 lg:table-header-group">
                            <tr>
                                <th className="px-4 py-2.5 font-medium">Story</th>
                                <th className="w-28 px-2 py-2.5 font-medium">Stage</th>
                                {PLATFORMS.map((plat) => (
                                    <th key={plat} className="w-[6.5rem] px-2 py-2.5 font-medium">{PLATFORM_LABELS[plat]}</th>
                                ))}
                                <th className="w-20 px-2 py-2.5 text-right font-medium">Views</th>
                                <th className="w-[4.5rem] px-2 py-2.5 text-right font-medium">Likes</th>
                                <th className="w-12 py-2.5"><span className="sr-only">Drive folder</span></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-200">
                            {pageStories.map((story) => {
                                const chips = PLATFORMS.map((plat) => ({ plat, ...formatPlatformChip(story, plat) }));
                                const meta = [showBrand && story.brand?.name, story.series, ...(story.labels || []).map((l) => `#${l}`)].filter(Boolean).join(' · ');
                                return (
                                    <tr key={story.id} className="relative transition hover:bg-gray-50">
                                        <td className="px-4 py-2.5">
                                            <button
                                                type="button"
                                                onClick={() => openStory(story.id)}
                                                title={story.title}
                                                className="block w-full truncate text-left font-medium text-gray-900 after:absolute after:inset-0"
                                            >
                                                {story.title}
                                            </button>
                                            <p className="truncate text-xs text-gray-500" title={story.notes || undefined}>
                                                <span className="tabular-nums">S#{story.id}</span>
                                                {meta && ` · ${meta}`}
                                                {story.notes && ` · ${story.notes}`}
                                            </p>
                                            <div className="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs lg:hidden">
                                                <StageBadge stage={story.production_stage || 'script'} />
                                                {chips.filter((c) => c.text !== NOT_POSTED).map((c) => (
                                                    <span key={c.plat} className={`inline-flex items-center gap-1 ${c.cls}`}>
                                                        <PlatformIcon platform={c.plat} className="h-3.5 w-3.5" />{c.text}
                                                    </span>
                                                ))}
                                                {story.total_views > 0 && <span className="text-gray-500">{fmtMetric(story.total_views)} views</span>}
                                                {story.total_likes > 0 && <span className="text-gray-500">{fmtMetric(story.total_likes)} likes</span>}
                                            </div>
                                        </td>
                                        <td className="hidden px-2 py-2.5 lg:table-cell"><StageBadge stage={story.production_stage || 'script'} /></td>
                                        {chips.map((c) => (
                                            <td key={c.plat} className={`hidden px-2 py-2.5 text-xs lg:table-cell ${c.cls}`}>
                                                {c.text === NOT_POSTED ? <span title={NOT_POSTED}><span aria-hidden="true">–</span><span className="sr-only">{NOT_POSTED}</span></span> : c.text}
                                            </td>
                                        ))}
                                        <td className="hidden px-2 py-2.5 text-right tabular-nums lg:table-cell">{fmtMetric(story.total_views)}</td>
                                        <td className="hidden px-2 py-2.5 text-right tabular-nums lg:table-cell">{fmtMetric(story.total_likes)}</td>
                                        <td className="w-12 pr-2 text-right">
                                            {story.drive_folder_id && (
                                                <a
                                                    href={`https://drive.google.com/drive/folders/${story.drive_folder_id}`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    title="Open Drive folder"
                                                    aria-label={`Open Drive folder for ${story.title}`}
                                                    className="btn btn-icon btn-ghost relative z-[1]"
                                                >
                                                    <Icon name="folder" />
                                                </a>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    {pageCount > 1 && (
                        <div className="flex items-center justify-between gap-3 border-t border-gray-200 px-4 py-2 text-xs text-gray-600">
                            <span className="tabular-nums">
                                {(currentPage - 1) * PAGE_SIZE + 1}–{Math.min(currentPage * PAGE_SIZE, filteredStories.length)} of {filteredStories.length}
                            </span>
                            <span className="flex items-center gap-1">
                                <IconButton icon="chevronLeft" label="Previous page" disabled={currentPage === 1} onClick={() => setPage(currentPage - 1)} />
                                <span className="tabular-nums">Page {currentPage} of {pageCount}</span>
                                <IconButton icon="chevronRight" label="Next page" disabled={currentPage === pageCount} onClick={() => setPage(currentPage + 1)} />
                            </span>
                        </div>
                    )}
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
                    onViewPost={(postId) => navigate(`/social/contents/${postId}`)}
                    onEditPost={(postId) => navigate(`/social/contents/${postId}`)}
                />
            )}
        </div>
    );
}
