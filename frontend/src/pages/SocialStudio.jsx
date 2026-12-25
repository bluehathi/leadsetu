import { Suspense, useEffect, useState } from 'react';
import { Link, useLocation, useNavigate, useOutlet, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { socialApi } from '../api/social';
import ContentPlannerTab from '../components/ContentPlannerTab';
import StoriesTab from '../components/StoriesTab';
import GoogleDriveTab from '../components/GoogleDriveTab';
import BestTimesHeatmap from '../components/BestTimesHeatmap';
import { useMe } from '../hooks/useMe';
import { useStudioScroll } from '../hooks/useStudioScroll';
import Icon, { PLATFORM_LABELS, PlatformIcon } from '../components/icons';
import { Avatar, Badge, EmptyState, IconButton, Notice, PlatformTag, Stat, scoreTone } from '../components/studio';

const TABS = [
    { id: 'content', label: 'Planner', icon: 'calendar' },
    { id: 'stories', label: 'Stories', icon: 'film' },
    { id: 'ideas', label: 'Ideas', icon: 'bulb' },
    { id: 'accounts', label: 'Channels', icon: 'channels' },
    { id: 'keywords', label: 'Keywords', icon: 'search' },
    { id: 'competitors', label: 'Competitors', icon: 'users' },
    { id: 'drive', label: 'Google Drive', icon: 'folder' },
];

const PLATFORM_STRATEGY_DEFAULTS = {
    youtube: {
        goal: 'Search discovery & retention',
        cadence: '5x / week (Shorts + Long-form)',
        best_times: ['08:00', '18:00'],
        content_focus: 'Shorts + Search-driven videos',
        title_or_hook_rule: '35–70 chars, primary keyword front-loaded',
        default_tags: [],
        default_hashtags: ['#Shorts'],
        description_footer: '',
        default_first_comment: '',
        pin_first_comment: true,
    },
    instagram: {
        goal: 'Shares, saves & non-follower Reel reach',
        cadence: '1–2 Reels / day',
        best_times: ['09:00', '19:30'],
        content_focus: 'Reels + Carousels',
        title_or_hook_rule: '1–2 line scroll-stopping hook (15–60 chars)',
        default_tags: [],
        default_hashtags: [],
        description_footer: '',
        default_first_comment: '',
        pin_first_comment: true,
    },
    facebook: {
        goal: 'Conversations, shares & link clicks',
        cadence: '1–2 posts or Reels / day',
        best_times: ['10:00', '20:00'],
        content_focus: 'Reels + Story-led posts',
        title_or_hook_rule: 'Conversational / question-led hook',
        default_tags: [],
        default_hashtags: [],
        description_footer: '',
        default_first_comment: '',
        pin_first_comment: true,
    },
};

const EMPTY_ACCOUNT = {
    platform: 'youtube',
    account_name: '',
    handle: '',
    niche: '',
    followers_count: 0,
    views_count: 0,
    posts_count: 0,
    engagement_rate: 0,
};

const EMPTY_CONTENT = {
    social_account_id: '',
    platform: 'youtube',
    content_type: 'video',
    title: '',
    target_keyword: '',
    hook: '',
    description: '',
    first_comment: '',
    pin_first_comment: true,
    contains_ai_content: false,
    tagsText: '',
    hashtagsText: '',
    status: 'draft',
};

export default function SocialStudio() {
    const { can } = useMe();
    const qc = useQueryClient();
    const [searchParams, setSearchParams] = useSearchParams();
    const navigate = useNavigate();
    const location = useLocation();
    // A post or an analytics page opened from the studio. The section stays mounted underneath,
    // so its filters, page and open drawers are still there on the way back.
    const detail = useOutlet();
    useStudioScroll();
    const [tab, setTabState] = useState(
        searchParams.get('tab') || (location.pathname.startsWith('/social/contents/') ? 'content' : 'accounts')
    );
    const goBack = () => (location.key === 'default' ? navigate(`/social?tab=${tab}`) : navigate(-1));
    const setTab = (nextTab) => {
        setTabState(nextTab);
        if (detail) {
            navigate(`/social?tab=${nextTab}`);
            return;
        }
        const next = new URLSearchParams(searchParams);
        next.set('tab', nextTab);
        setSearchParams(next, { replace: true });
    };

    useEffect(() => {
        const urlTab = searchParams.get('tab');
        if (urlTab && urlTab !== tab) {
            setTabState(urlTab);
        }
    }, [searchParams]);
    const [connectMenuOpen, setConnectMenuOpen] = useState(false);
    const [brandFilter, setBrandFilter] = useState(() => localStorage.getItem('leadsetu_studio_brand') || '');
    const [brandModalOpen, setBrandModalOpen] = useState(false);
    const [editingBrand, setEditingBrand] = useState(null);
    const [brandForm, setBrandForm] = useState({ name: '', niche: '', made_for_kids: false, account_ids: [] });
    const [strategyAccount, setStrategyAccount] = useState(null);
    const [strategyForm, setStrategyForm] = useState(null);
    const [publishPrivacy, setPublishPrivacy] = useState({});
    const [publishError, setPublishError] = useState('');
    const [platformFilter, setPlatformFilter] = useState(() => localStorage.getItem('leadsetu_studio_platform') || '');

    useEffect(() => {
        try {
            localStorage.setItem('leadsetu_studio_brand', brandFilter || '');
            localStorage.setItem('leadsetu_studio_platform', platformFilter || '');
        } catch {
            // ignore storage errors
        }
    }, [brandFilter, platformFilter]);
    const [selectedAccountId, setSelectedAccountId] = useState('');
    const [oauthError, setOauthError] = useState(searchParams.get('oauth_error') || '');
    const connectedNotice = searchParams.get('connected');

    // Form states
    const [accountForm, setAccountForm] = useState(EMPTY_ACCOUNT);
    const [contentForm, setContentForm] = useState(EMPTY_CONTENT);
    const [compForm, setCompForm] = useState({
        platform: 'youtube',
        handle: '',
        channel_name: '',
        social_brand_id: '',
        social_account_id: '',
        auto_fetch: true,
        followers_count: 0,
        avg_views: 0,
        engagement_rate: 0,
        top_video_title: '',
    });
    const [compError, setCompError] = useState('');
    const [expandedCompId, setExpandedCompId] = useState(null);

    const invalidateAll = () => {
        qc.invalidateQueries({ queryKey: ['social-overview'] });
        qc.invalidateQueries({ queryKey: ['social-brands'] });
        qc.invalidateQueries({ queryKey: ['social-accounts'] });
        qc.invalidateQueries({ queryKey: ['social-contents'] });
        qc.invalidateQueries({ queryKey: ['social-stories'] });
        qc.invalidateQueries({ queryKey: ['social', 'stories'] });
        qc.invalidateQueries({ queryKey: ['social-keywords'] });
        qc.invalidateQueries({ queryKey: ['social-competitors'] });
        qc.invalidateQueries({ queryKey: ['social-ideas'] });
    };

    const { data: overview } = useQuery({
        queryKey: ['social-overview', platformFilter],
        queryFn: () => socialApi.overview(platformFilter || undefined),
    });

    const { data: brands = [] } = useQuery({
        queryKey: ['social-brands'],
        queryFn: socialApi.listBrands,
    });

    const { data: accounts = [] } = useQuery({
        queryKey: ['social-accounts', platformFilter, brandFilter],
        queryFn: () =>
            socialApi.listAccounts({
                ...(platformFilter ? { platform: platformFilter } : {}),
                ...(brandFilter ? { social_brand_id: brandFilter } : {}),
            }),
    });

    const saveBrandMut = useMutation({
        mutationFn: ({ id, payload }) => (id ? socialApi.updateBrand(id, payload) : socialApi.createBrand(payload)),
        onSuccess: () => {
            setBrandModalOpen(false);
            setEditingBrand(null);
            setBrandForm({ name: '', niche: '', account_ids: [] });
            invalidateAll();
        },
    });

    const deleteBrandMut = useMutation({
        mutationFn: socialApi.deleteBrand,
        onSuccess: () => {
            setBrandFilter('');
            invalidateAll();
        },
    });

    const assignAccountBrandMut = useMutation({
        mutationFn: ({ id, social_brand_id }) => socialApi.updateAccount(id, { social_brand_id: social_brand_id || null }),
        onSuccess: invalidateAll,
    });

    const saveStrategyMut = useMutation({
        mutationFn: ({ id, growth_strategy }) => socialApi.updateAccount(id, { growth_strategy }),
        onSuccess: () => {
            setStrategyAccount(null);
            setStrategyForm(null);
            invalidateAll();
        },
    });

    const [analyticsAccountId, setAnalyticsAccountId] = useState(null);
    const {
        data: channelAnalytics,
        isLoading: analyticsLoading,
        isFetching: analyticsFetching,
        refetch: refetchAnalytics,
    } = useQuery({
        queryKey: ['social-account-analytics', analyticsAccountId],
        queryFn: () => socialApi.getAccountAnalytics(analyticsAccountId),
        enabled: Boolean(analyticsAccountId),
    });

    const { data: contents = [] } = useQuery({
        queryKey: ['social-contents', platformFilter, selectedAccountId],
        queryFn: () =>
            socialApi.listContents({
                ...(platformFilter ? { platform: platformFilter } : {}),
                ...(selectedAccountId ? { social_account_id: selectedAccountId } : {}),
            }),
        // Follow posts while they are on their way out.
        refetchInterval: (query) =>
            (query.state.data || []).some((c) => ['queued', 'publishing'].includes(c.publish_state)) ? 5000 : 60000,
    });

    const { data: stories = [] } = useQuery({
        queryKey: ['social-stories'],
        queryFn: () => socialApi.listStories(),
    });

    const { data: keywords = [] } = useQuery({
        queryKey: ['social-keywords', platformFilter],
        queryFn: () => socialApi.listKeywords(platformFilter ? { platform: platformFilter } : {}),
    });

    const { data: competitors = [] } = useQuery({
        queryKey: ['social-competitors', platformFilter],
        queryFn: () => socialApi.listCompetitors(platformFilter ? { platform: platformFilter } : {}),
    });

    const { data: ideas = [] } = useQuery({
        queryKey: ['social-ideas', platformFilter],
        queryFn: () => socialApi.listIdeas(platformFilter ? { platform: platformFilter } : {}),
    });

    const createAccountMut = useMutation({
        mutationFn: socialApi.createAccount,
        onSuccess: () => {
            setAccountForm(EMPTY_ACCOUNT);
            invalidateAll();
        },
    });

    const syncAccountMut = useMutation({
        mutationFn: socialApi.syncAccount,
        onSuccess: () => {
            setOauthError('');
            invalidateAll();
        },
        onError: (err) => {
            setOauthError(err?.response?.data?.message || 'Failed to sync social account.');
            invalidateAll();
        },
    });

    const syncAllMut = useMutation({
        mutationFn: socialApi.syncAllAccounts,
        onSuccess: () => {
            setOauthError('');
            invalidateAll();
        },
        onError: (err) => {
            setOauthError(err?.response?.data?.message || 'Failed to sync all social accounts.');
            invalidateAll();
        },
    });

    const startOAuth = async (platform) => {
        setOauthError('');
        try {
            const { url } = await socialApi.getOAuthUrl(platform);
            window.location.href = url;
        } catch (err) {
            setOauthError(err?.response?.data?.message || `Unable to start ${platform} OAuth.`);
        }
    };

    const deleteAccountMut = useMutation({
        mutationFn: socialApi.deleteAccount,
        onSuccess: invalidateAll,
    });

    const createContentMut = useMutation({
        mutationFn: socialApi.createContent,
        onSuccess: () => {
            setContentForm(EMPTY_CONTENT);
            invalidateAll();
        },
    });

    const deleteContentMut = useMutation({
        mutationFn: socialApi.deleteContent,
        onSuccess: invalidateAll,
    });

    const publishFromDriveMut = useMutation({
        mutationFn: ({ id, privacy }) => socialApi.publishFromDrive(id, privacy),
        onSuccess: () => {
            setPublishError('');
            invalidateAll();
        },
        onError: (err) => {
            setPublishError(err?.response?.data?.message || 'Failed to publish video to YouTube.');
        },
    });

    const deleteKwMut = useMutation({
        mutationFn: socialApi.deleteKeyword,
        onSuccess: invalidateAll,
    });

    const createCompMut = useMutation({
        mutationFn: (payload) =>
            socialApi.createCompetitor({
                ...payload,
                social_brand_id: payload.social_brand_id ? Number(payload.social_brand_id) : null,
                social_account_id: payload.social_account_id ? Number(payload.social_account_id) : null,
            }),
        onSuccess: () => {
            setCompError('');
            setCompForm({
                platform: 'youtube',
                handle: '',
                channel_name: '',
                social_brand_id: '',
                social_account_id: '',
                auto_fetch: true,
                followers_count: 0,
                avg_views: 0,
                engagement_rate: 0,
                top_video_title: '',
            });
            invalidateAll();
        },
        onError: (err) => {
            setCompError(err?.response?.data?.message || 'Unable to track competitor.');
        },
    });

    const syncCompMut = useMutation({
        mutationFn: socialApi.syncCompetitor,
        onSuccess: () => {
            setCompError('');
            invalidateAll();
        },
        onError: (err) => {
            setCompError(err?.response?.data?.message || 'Failed to refresh competitor.');
            invalidateAll();
        },
    });

    const adaptCompVideoMut = useMutation({
        mutationFn: async ({ competitor, video }) => {
            const targetAcc =
                accounts.find((a) => String(a.id) === String(competitor.social_account_id)) ||
                accounts.find((a) => a.platform === competitor.platform) ||
                accounts[0];
            if (!targetAcc) {
                throw new Error('Connect a social account first to save Competitor Ideas.');
            }
            const isLong = video.duration_seconds && video.duration_seconds > 60;
            const contentType =
                targetAcc.platform === 'youtube'
                    ? isLong
                        ? 'video'
                        : 'short'
                    : targetAcc.platform === 'instagram'
                      ? 'reel'
                      : 'post';

            return socialApi.createContent({
                social_account_id: targetAcc.id,
                platform: targetAcc.platform,
                content_type: contentType,
                title: video.title || 'Competitor Idea',
                description: [
                    `Inspired by ${competitor.channel_name} (${competitor.handle})`,
                    video.url ? `Reference: ${video.url}` : null,
                    `Original stats: ${(video.views || 0).toLocaleString()} views · ${(video.likes || 0).toLocaleString()} likes`,
                ]
                    .filter(Boolean)
                    .join('\n'),
                thumbnail_url: video.thumbnail_url || null,
                status: 'competitor_idea',
            });
        },
        onSuccess: (created) => {
            setCompError('');
            setAdaptedNotice(`Saved "${created.title}" to Content Planner → Competitor Ideas!`);
            invalidateAll();
        },
        onError: (err) => {
            setCompError(err?.response?.data?.message || err?.message || 'Unable to save Competitor Idea.');
        },
    });
    const [adaptedNotice, setAdaptedNotice] = useState('');

    const deleteCompMut = useMutation({
        mutationFn: socialApi.deleteCompetitor,
        onSuccess: invalidateAll,
    });

    const dismissedIdeas = ideas.filter((i) => i.status === 'dismissed').length;
    const templateIdeas = ideas.filter((i) => i.source === 'template' && i.status !== 'converted').length;

    const updateIdeaMut = useMutation({
        mutationFn: ({ id, status }) => socialApi.updateIdeaStatus(id, status),
        onSuccess: invalidateAll,
    });

    const onIdeaDeleteError = (err) => alert(err?.response?.data?.message || 'Could not delete. Please try again.');
    const deleteIdeaMut = useMutation({ mutationFn: socialApi.deleteIdea, onSuccess: invalidateAll, onError: onIdeaDeleteError });
    const deleteTemplateIdeasMut = useMutation({ mutationFn: socialApi.deleteTemplateIdeas, onSuccess: invalidateAll, onError: onIdeaDeleteError });
    const [showDismissed, setShowDismissed] = useState(false);
    const visibleIdeas = showDismissed ? ideas : ideas.filter((i) => i.status !== 'dismissed');

    const convertIdeaMut = useMutation({
        mutationFn: ({ id, accountId }) => socialApi.convertIdea(id, accountId),
        onSuccess: () => {
            invalidateAll();
            setTab('content');
        },
    });

    const totals = overview?.totals || {};
    const splitList = (str) =>
        str
            .split(/[,\s]+/)
            .map((s) => s.trim())
            .filter(Boolean);

    const handleContentSubmit = (e) => {
        e.preventDefault();
        if (!contentForm.social_account_id) return;
        createContentMut.mutate({
            social_account_id: Number(contentForm.social_account_id),
            platform: contentForm.platform,
            content_type: contentForm.content_type,
            title: contentForm.title,
            target_keyword: contentForm.target_keyword || null,
            hook: contentForm.hook || null,
            description: contentForm.description || null,
            tags: splitList(contentForm.tagsText),
            hashtags: splitList(contentForm.hashtagsText),
            status: contentForm.status,
            ...(contentForm.drive_file_id
                ? {
                      drive_file_id: contentForm.drive_file_id,
                      drive_file_name: contentForm.drive_file_name,
                      drive_file_url: contentForm.drive_file_url,
                      drive_mime_type: contentForm.drive_mime_type,
                  }
                : {}),
            ...(contentForm.drive_thumbnail_file_id ? { drive_thumbnail_file_id: contentForm.drive_thumbnail_file_id } : {}),
        });
    };

    // One table: each brand with its channels, then channels without a brand.
    const channelGroups = [
        ...brands
            .filter((b) => !brandFilter || String(b.id) === String(brandFilter))
            .map((brand) => ({ brand, items: accounts.filter((a) => String(a.social_brand_id) === String(brand.id)) })),
        { brand: null, items: accounts.filter((a) => !brands.some((b) => String(b.id) === String(a.social_brand_id))) },
    ].filter((g) => g.brand || g.items.length > 0);

    const tabCounts = {
        accounts: accounts.length,
        stories: stories.length,
        content: contents.length,
        keywords: keywords.length,
        competitors: competitors.length,
        ideas: ideas.filter((i) => i.status !== 'dismissed').length,
    };

    return (
        <div className="lg:flex">
            <aside className={`${detail ? 'hidden lg:flex' : 'flex'} flex-col border-b border-gray-200 bg-white lg:sticky lg:top-14 lg:h-[calc(100vh-3.5rem)] lg:w-60 lg:shrink-0 lg:border-b-0 lg:border-r`}>
                <div className="min-h-0 flex-1 space-y-4 px-3 py-4 lg:overflow-y-auto">
                    <h1 className="px-2.5 text-lg font-semibold text-gray-900">Growth Studio</h1>
                    {brands.length > 0 && (
                        <select
                            value={brandFilter}
                            onChange={(e) => setBrandFilter(e.target.value)}
                            aria-label="Filter by Brand"
                            className={`control w-full font-medium ${brandFilter ? 'border-indigo-300 bg-indigo-50 text-indigo-800' : ''}`}
                        >
                            <option value="">All brands</option>
                            {brands.map((b) => (
                                <option key={b.id} value={String(b.id)}>{b.name}</option>
                            ))}
                        </select>
                    )}
                    <nav aria-label="Growth Studio sections" className="flex gap-1 overflow-x-auto [scrollbar-width:none] lg:flex-col lg:gap-px">
                        {TABS.map((t) => (
                            <button
                                key={t.id}
                                onClick={() => setTab(t.id)}
                                aria-current={tab === t.id ? 'page' : undefined}
                                className={`flex min-h-9 shrink-0 items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 text-sm transition ${
                                    tab === t.id ? 'bg-indigo-600 font-medium text-white' : 'text-gray-700 hover:bg-gray-100 hover:text-gray-900'
                                }`}
                            >
                                <Icon name={t.icon} className="h-[18px] w-[18px]" />
                                {t.label}
                                {tabCounts[t.id] !== undefined && (
                                    <span className={`ml-auto pl-2 text-xs tabular-nums ${tab === t.id ? 'text-indigo-100' : 'text-gray-500'}`}>{tabCounts[t.id]}</span>
                                )}
                            </button>
                        ))}
                    </nav>
                    <div>
                        <div className="mb-1 hidden px-2.5 text-xs font-medium text-gray-500 lg:block">Platform</div>
                        <div role="group" aria-label="Filter by platform" className="flex flex-wrap gap-1 lg:flex-col lg:gap-px">
                            {[
                                ['', 'All platforms'],
                                ['youtube', 'YouTube'],
                                ['instagram', 'Instagram'],
                                ['facebook', 'Facebook'],
                            ].map(([id, label]) => (
                                <button
                                    key={id || 'all'}
                                    type="button"
                                    onClick={() => setPlatformFilter(id)}
                                    aria-pressed={platformFilter === id}
                                    className={`flex min-h-8 items-center gap-2.5 rounded-lg px-2.5 text-sm transition ${
                                        platformFilter === id ? 'bg-indigo-50 font-medium text-indigo-800' : 'text-gray-700 hover:bg-gray-100'
                                    }`}
                                >
                                    {id ? <PlatformIcon platform={id} decorative className="h-[18px] w-[18px]" /> : <Icon name="globe" className="h-[18px] w-[18px]" />}
                                    {label}
                                    {platformFilter === id && <Icon name="check" className="ml-auto h-4 w-4" />}
                                </button>
                            ))}
                        </div>
                    </div>
                </div>
                <div className="flex gap-2 border-t border-gray-200 p-3 lg:flex-col">
                    {can('manage_social_accounts') && (
                        <div className="relative">
                            <button onClick={() => setConnectMenuOpen((o) => !o)} aria-expanded={connectMenuOpen} className="btn btn-secondary w-full">
                                <Icon name="plus" />Connect channel
                            </button>
                            {connectMenuOpen && (
                                <div className="absolute left-0 top-full z-20 mt-1.5 w-56 rounded-xl border border-gray-200 bg-white p-1 shadow-lg lg:bottom-full lg:top-auto lg:mb-1.5 lg:mt-0">
                                    {[
                                        ['youtube', 'YouTube channel'],
                                        ['instagram', 'Instagram business'],
                                        ['facebook', 'Facebook page'],
                                    ].map(([platform, label]) => (
                                        <button
                                            key={platform}
                                            onClick={() => {
                                                setConnectMenuOpen(false);
                                                startOAuth(platform);
                                            }}
                                            className="flex min-h-9 w-full items-center gap-2.5 rounded-lg px-2.5 text-left text-sm text-gray-800 hover:bg-gray-100"
                                        >
                                            <PlatformIcon platform={platform} decorative />{label}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                    <button onClick={() => syncAllMut.mutate()} disabled={syncAllMut.isPending} className="btn btn-ghost">
                        <Icon name="refresh" className={`h-4 w-4 ${syncAllMut.isPending ? 'animate-spin' : ''}`} />
                        {syncAllMut.isPending ? 'Syncing…' : 'Sync all channels'}
                    </button>
                </div>
            </aside>

            {detail && (
                <div className="min-w-0 flex-1 p-4 lg:px-7 lg:py-5">
                    <button type="button" onClick={goBack} className="btn btn-sm btn-ghost -ml-2.5 mb-3">
                        <Icon name="chevronLeft" />Back
                    </button>
                    <Suspense fallback={<p className="text-sm text-gray-500">Loading…</p>}>
                        <div key={location.pathname}>{detail}</div>
                    </Suspense>
                </div>
            )}
            <div className={`min-w-0 flex-1 ${tab === 'content' ? '' : 'space-y-5 p-4 lg:px-7 lg:py-6'} ${detail ? 'hidden' : ''}`}>
            {(connectedNotice || oauthError) && (
                <div className={`space-y-2 ${tab === 'content' ? 'p-4' : ''}`}>
                    {connectedNotice && <Notice tone="success">Successfully connected {connectedNotice} account(s) for auto-sync.</Notice>}
                    {oauthError && <Notice tone="danger">{oauthError}</Notice>}
                </div>
            )}
            {tab !== 'content' && <h2 className="text-xl font-semibold text-gray-900">{TABS.find((t) => t.id === tab)?.label}</h2>}

            {/* TAB 1: ACCOUNTS */}
            {tab === 'accounts' && (
                <div className="space-y-6">
                    <dl className="flex flex-wrap gap-x-12 gap-y-4">
                        {[
                            ['Audience', (totals.followers ?? 0).toLocaleString()],
                            ['Total views', (totals.views ?? 0).toLocaleString()],
                            ['Channels', totals.accounts ?? 0],
                            ['Average SEO score', `${totals.avg_seo_score ?? 0}/100`],
                            ['Open ideas', totals.open_ideas_count ?? 0],
                        ].map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-xs text-gray-500">{label}</dt>
                                <dd className="mt-0.5 text-2xl font-semibold tabular-nums tracking-tight text-gray-900">{value}</dd>
                            </div>
                        ))}
                    </dl>

                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-sm text-gray-600">
                            {brandFilter ? <>Showing one brand. <button onClick={() => setBrandFilter('')} className="link">Show all channels</button></> : 'Channels grouped by brand.'}
                        </p>
                        {can('manage_social_accounts') && (
                            <button
                                onClick={() => {
                                    setEditingBrand(null);
                                    setBrandForm({ name: '', niche: '', made_for_kids: false, account_ids: [] });
                                    setBrandModalOpen(true);
                                }}
                                className="btn btn-secondary"
                            >
                                <Icon name="plus" />New brand
                            </button>
                        )}
                    </div>

                    {accounts.length === 0 && (
                        <EmptyState icon="channels" title="No channels connected yet">
                            Use <strong>Connect channel</strong> in the side panel to add a YouTube channel, Instagram account or Facebook page.
                        </EmptyState>
                    )}
                    {channelGroups.length > 0 && (
                        <div className="card overflow-x-auto">
                            <table className="w-full min-w-[820px] text-left text-sm">
                                <thead className="border-b border-gray-200">
                                    <tr>
                                        <th className="px-3 py-2.5">Channel</th>
                                        <th className="px-3 py-2.5 text-right">Followers</th>
                                        <th className="px-3 py-2.5 text-right">Views</th>
                                        <th className="px-3 py-2.5 text-right">Engagement</th>
                                        <th className="px-3 py-2.5">Status</th>
                                        {can('manage_social_accounts') && brands.length > 0 && <th className="px-3 py-2.5">Brand</th>}
                                        <th />
                                    </tr>
                                </thead>
                                {channelGroups.map(({ brand: b, items }) => (
                                    <tbody key={b?.id ?? 'none'} className="border-b border-gray-200 last:border-0">
                                        <tr className="bg-gray-50">
                                            <td colSpan={7} className="px-3 py-1.5">
                                                <div className="flex min-h-9 items-center gap-3">
                                                    {b ? (
                                                        <button
                                                            onClick={() => setBrandFilter(String(brandFilter) === String(b.id) ? '' : String(b.id))}
                                                            aria-pressed={String(brandFilter) === String(b.id)}
                                                            title="Filter by this brand"
                                                            className="text-sm font-semibold text-gray-900 hover:text-indigo-700"
                                                        >
                                                            {b.name}
                                                        </button>
                                                    ) : <span className="text-sm font-semibold text-gray-900">No brand</span>}
                                                    {b && (
                                                        <span className="text-xs text-gray-500">
                                                            {b.niche || 'General'}, {b.channels_count} channel(s), {(b.total_followers || 0).toLocaleString()} followers
                                                        </span>
                                                    )}
                                                    {b?.made_for_kids && <Badge tone="warning">Made for Kids</Badge>}
                                                    {b && can('manage_social_accounts') && (
                                                        <span className="ml-auto flex items-center gap-0.5">
                                                            <Link to={`/social/brands/${b.id}/analytics`} className="btn btn-sm btn-ghost">
                                                                <Icon name="chart" />Brand analytics
                                                            </Link>
                                                            <IconButton
                                                                icon="edit"
                                                                label={`Edit ${b.name}`}
                                                                onClick={() => {
                                                                    setEditingBrand(b);
                                                                    setBrandForm({
                                                                        name: b.name,
                                                                        niche: b.niche || '',
                                                                        made_for_kids: Boolean(b.made_for_kids),
                                                                        account_ids: (b.accounts || []).map((a) => a.id),
                                                                    });
                                                                    setBrandModalOpen(true);
                                                                }}
                                                            />
                                                            <IconButton icon="trash" danger label={`Delete ${b.name}`} onClick={() => deleteBrandMut.mutate(b.id)} />
                                                        </span>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                        {items.map((acc) => {
                                            const needsReconnect = Boolean(acc.needs_reconnect || acc.status === 'needs_reauth');
                                            return (
                                                <tr key={acc.id} className="border-t border-gray-200">
                                                    <td className="px-3 py-3">
                                                        <div className="flex items-center gap-3">
                                                            <Avatar src={acc.avatar_url} name={acc.account_name} platform={acc.platform} />
                                                            <div className="min-w-0">
                                                                <Link
                                                                    to={`/social/accounts/${acc.id}/analytics`}
                                                                    className="block font-medium text-gray-900 hover:text-indigo-700"
                                                                    title="Open channel analytics"
                                                                >
                                                                    {acc.account_name}
                                                                </Link>
                                                                <div className="text-xs text-gray-500">{acc.handle}</div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td className="px-3 py-3 text-right font-medium">{acc.followers_count.toLocaleString()}</td>
                                                    <td className="px-3 py-3 text-right">{acc.views_count.toLocaleString()}</td>
                                                    <td className="px-3 py-3 text-right">{acc.engagement_rate}%</td>
                                                    <td className="max-w-52 px-3 py-3">
                                                        <Badge tone={needsReconnect ? 'danger' : acc.status === 'connected' ? 'success' : 'warning'} className="capitalize">
                                                            {needsReconnect ? 'Reconnect required' : acc.status}
                                                        </Badge>
                                                        <div className="mt-0.5 text-xs text-gray-500">
                                                            {needsReconnect
                                                                ? `${acc.connection_error || 'Token expired.'} Reconnect to resume syncing and publishing.`
                                                                : acc.connection_error
                                                                ? `Having trouble reaching ${PLATFORM_LABELS[acc.platform] || acc.platform}. LeadSetu keeps trying. ${acc.connection_error}`
                                                                : acc.last_synced_at ? `Synced ${new Date(acc.last_synced_at).toLocaleDateString()}` : 'Not synced yet'}
                                                        </div>
                                                    </td>
                                                    {can('manage_social_accounts') && brands.length > 0 && (
                                                        <td className="px-3 py-3">
                                                            <select
                                                                value={acc.social_brand_id || ''}
                                                                onChange={(e) =>
                                                                    assignAccountBrandMut.mutate({
                                                                        id: acc.id,
                                                                        social_brand_id: e.target.value ? Number(e.target.value) : null,
                                                                    })
                                                                }
                                                                aria-label={`Brand for ${acc.account_name}`}
                                                                className="control w-36"
                                                            >
                                                                <option value="">No brand</option>
                                                                {brands.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                                                            </select>
                                                        </td>
                                                    )}
                                                    <td className="px-3 py-3">
                                                        <div className="flex items-center justify-end gap-0.5">
                                                            {can('manage_social_accounts') && needsReconnect && (
                                                                <button type="button" onClick={() => startOAuth(acc.platform)} className="btn btn-sm btn-primary mr-1">Reconnect</button>
                                                            )}
                                                            <Link to={`/social/accounts/${acc.id}/analytics`} title="Analytics" aria-label={`Analytics for ${acc.account_name}`} className="btn btn-icon btn-ghost">
                                                                <Icon name="chart" />
                                                            </Link>
                                                            {can('manage_social_accounts') && (
                                                                <>
                                                                    <IconButton
                                                                        icon="target"
                                                                        label="Growth strategy"
                                                                        onClick={() => {
                                                                            const base = {
                                                                                ...(PLATFORM_STRATEGY_DEFAULTS[acc.platform] || PLATFORM_STRATEGY_DEFAULTS.youtube),
                                                                                ...(acc.growth_strategy || {}),
                                                                            };
                                                                            setStrategyAccount(acc);
                                                                            setStrategyForm({
                                                                                ...base,
                                                                                bestTimesText: (base.best_times || []).join(', '),
                                                                                defaultTagsText: (base.default_tags || []).join(', '),
                                                                                defaultHashtagsText: (base.default_hashtags || []).join(' '),
                                                                            });
                                                                        }}
                                                                    />
                                                                    <IconButton icon="refresh" label="Sync" onClick={() => syncAccountMut.mutate(acc.id)} />
                                                                    <IconButton icon="trash" danger label={`Remove ${acc.account_name}`} onClick={() => deleteAccountMut.mutate(acc.id)} />
                                                                </>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                ))}
                            </table>
                        </div>
                    )}

                    {analyticsAccountId && (
                        <div className="lg:col-span-3 card p-5 space-y-5">
                            {analyticsLoading ? (
                                <div className="py-8 text-center text-sm text-gray-500">Loading channel analytics…</div>
                            ) : channelAnalytics ? (
                                <>
                                    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 pb-4">
                                        <div className="flex items-center gap-3">
                                            {channelAnalytics.account.avatar_url && (
                                                <img
                                                    src={channelAnalytics.account.avatar_url}
                                                    alt={channelAnalytics.account.account_name}
                                                    className="h-12 w-12 rounded-full object-cover border"
                                                />
                                            )}
                                            <div>
                                                <div className="flex items-center gap-2">
                                                    <h3 className="text-lg font-semibold">{channelAnalytics.account.account_name}</h3>
                                                    <PlatformTag platform={channelAnalytics.account.platform} />
                                                    <span className={`rounded px-2 py-0.5 text-xs ${channelAnalytics.source === 'live' ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-600'}`}>
                                                        {channelAnalytics.source === 'live' ? 'Live API' : 'Cached'}
                                                    </span>
                                                </div>
                                                <p className="text-xs text-gray-500">
                                                    {channelAnalytics.account.handle}
                                                    {channelAnalytics.channel_meta?.country ? ` · ${channelAnalytics.channel_meta.country}` : ''}
                                                    {channelAnalytics.channel_meta?.published_at
                                                        ? ` · Joined ${new Date(channelAnalytics.channel_meta.published_at).toLocaleDateString()}`
                                                        : ''}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            {channelAnalytics.channel_meta?.channel_url && (
                                                <a
                                                    href={channelAnalytics.channel_meta.channel_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="btn btn-sm btn-secondary"
                                                >
                                                    Open Channel
                                                </a>
                                            )}
                                            <button
                                                onClick={() => refetchAnalytics()}
                                                disabled={analyticsFetching}
                                                className="btn btn-sm btn-secondary"
                                            >
                                                {analyticsFetching ? 'Refreshing…' : 'Refresh'}
                                            </button>
                                            <button
                                                onClick={() => setAnalyticsAccountId(null)}
                                                className="btn btn-sm btn-secondary"
                                            >
                                                Close
                                            </button>
                                        </div>
                                    </div>

                                    {channelAnalytics.warning && (
                                        <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs text-amber-900">
                                            {channelAnalytics.warning}
                                        </div>
                                    )}

                                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                                        <div className="rounded-lg border border-gray-100 bg-gray-50 p-3">
                                            <div className="text-xs text-gray-500">Subscribers / Followers</div>
                                            <div className="mt-1 text-lg font-semibold">{channelAnalytics.summary.followers_count.toLocaleString()}</div>
                                        </div>
                                        <div className="rounded-lg border border-gray-100 bg-gray-50 p-3">
                                            <div className="text-xs text-gray-500">Total Channel Views</div>
                                            <div className="mt-1 text-lg font-semibold">{channelAnalytics.summary.views_count.toLocaleString()}</div>
                                        </div>
                                        <div className="rounded-lg border border-gray-100 bg-gray-50 p-3">
                                            <div className="text-xs text-gray-500">Total Videos / Posts</div>
                                            <div className="mt-1 text-lg font-semibold">{channelAnalytics.summary.posts_count.toLocaleString()}</div>
                                        </div>
                                        <div className="rounded-lg border border-gray-100 bg-gray-50 p-3">
                                            <div className="text-xs text-gray-500">Avg Views (Last {channelAnalytics.summary.recent_videos_count})</div>
                                            <div className="mt-1 text-lg font-semibold">{channelAnalytics.summary.avg_views_per_video.toLocaleString()}</div>
                                        </div>
                                        <div className="rounded-lg border border-gray-100 bg-gray-50 p-3">
                                            <div className="text-xs text-gray-500">Engagement Rate</div>
                                            <div className="mt-1 text-lg font-semibold">{channelAnalytics.summary.engagement_rate}%</div>
                                        </div>
                                        <div className="rounded-lg border border-gray-100 bg-gray-50 p-3">
                                            <div className="text-xs text-gray-500">Shorts / Long-form</div>
                                            <div className="mt-1 text-lg font-semibold">
                                                {channelAnalytics.summary.shorts_count} / {channelAnalytics.summary.long_form_count}
                                            </div>
                                        </div>
                                    </div>

                                    {channelAnalytics.recent_items.length > 0 && (
                                        <div>
                                            <h4 className="mb-2 text-sm font-semibold text-gray-800">
                                                Recent Uploads Performance (Last {channelAnalytics.recent_items.length})
                                            </h4>
                                            <div className="overflow-x-auto rounded-lg border border-gray-100">
                                                <table className="min-w-full divide-y divide-gray-100 text-sm">
                                                    <thead className="bg-gray-50 text-left text-xs font-medium text-gray-500">
                                                        <tr>
                                                            <th className="px-3 py-2">Video / Post</th>
                                                            <th className="px-3 py-2">Type</th>
                                                            <th className="px-3 py-2">Published</th>
                                                            <th className="px-3 py-2 text-right">Views</th>
                                                            <th className="px-3 py-2 text-right">Likes</th>
                                                            <th className="px-3 py-2 text-right">Comments</th>
                                                            {channelAnalytics.recent_items.some((i) => i.reposts != null) && <th className="px-3 py-2 text-right">Reposts</th>}
                                                            <th className="px-3 py-2 text-right">Eng %</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-gray-100 bg-white">
                                                        {channelAnalytics.recent_items.map((item) => (
                                                            <tr key={item.id} className="hover:bg-gray-50">
                                                                <td className="px-3 py-2">
                                                                    <div className="flex items-center gap-2.5">
                                                                        {item.thumbnail_url && (
                                                                            <img
                                                                                src={item.thumbnail_url}
                                                                                alt=""
                                                                                className="h-9 w-16 rounded object-cover shrink-0"
                                                                            />
                                                                        )}
                                                                        {item.url ? (
                                                                            <a
                                                                                href={item.url}
                                                                                target="_blank"
                                                                                rel="noreferrer"
                                                                                className="font-medium text-gray-900 hover:text-indigo-600 line-clamp-2"
                                                                            >
                                                                                {item.title}
                                                                            </a>
                                                                        ) : (
                                                                            <span className="font-medium text-gray-900 line-clamp-2">{item.title}</span>
                                                                        )}
                                                                    </div>
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    <span className="rounded bg-gray-100 px-2 py-0.5 text-xs uppercase text-gray-700">
                                                                        {item.type}
                                                                    </span>
                                                                </td>
                                                                <td className="px-3 py-2 text-xs text-gray-500 whitespace-nowrap">
                                                                    {item.published_at ? new Date(item.published_at).toLocaleDateString() : '—'}
                                                                </td>
                                                                <td className="px-3 py-2 text-right font-medium">{item.views?.toLocaleString() ?? '—'}</td>
                                                                <td className="px-3 py-2 text-right">{item.likes.toLocaleString()}</td>
                                                                <td className="px-3 py-2 text-right">{item.comments.toLocaleString()}</td>
                                                                {channelAnalytics.recent_items.some((i) => i.reposts != null) && (
                                                                    <td className="px-3 py-2 text-right">{item.reposts?.toLocaleString() ?? '—'}</td>
                                                                )}
                                                                <td className="px-3 py-2 text-right">{item.engagement_rate}%</td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    )}
                                </>
                            ) : null}
                        </div>
                    )}

                    <div className="lg:col-span-3">
                        <BestTimesHeatmap brandFilter={brandFilter} platformFilter={platformFilter} />
                    </div>
                </div>
            )}

            {/* TAB 1B: STORIES */}
            {tab === 'stories' && (
                <StoriesTab
                    stories={stories}
                    brands={brands}
                    accounts={accounts}
                    brandFilter={brandFilter}
                    setBrandFilter={setBrandFilter}
                    canManage={can('manage_social_content')}
                    onSaved={invalidateAll}
                />
            )}

            {/* TAB 2: CONTENT PLANNER */}
            {tab === 'content' && (
                <ContentPlannerTab
                    accounts={accounts}
                    brands={brands}
                    brandFilter={brandFilter}
                    setBrandFilter={setBrandFilter}
                    contents={contents}
                    contentForm={contentForm}
                    setContentForm={setContentForm}
                    emptyContent={EMPTY_CONTENT}
                    canManage={can('manage_social_content')}
                    onSaved={invalidateAll}
                />
            )}

            {/* TAB 2B: GOOGLE DRIVE */}
            {tab === 'drive' && (
                <GoogleDriveTab
                    onImportVideo={(file) => {
                        const cleanTitle = file.name.replace(/\.[^.]+$/, '');
                        const ytAccount = accounts.find((a) => a.platform === 'youtube');
                        setContentForm((p) => ({
                            ...p,
                            social_account_id: p.social_account_id || (ytAccount ? String(ytAccount.id) : ''),
                            platform: 'youtube',
                            title: p.title || cleanTitle,
                            drive_file_id: file.id,
                            drive_file_name: file.name,
                            drive_file_url: file.web_view_url,
                            drive_mime_type: file.mime_type,
                        }));
                        setTab('content');
                    }}
                    onAttachThumbnail={(file) => {
                        setContentForm((p) => ({
                            ...p,
                            drive_thumbnail_file_id: file.id,
                            drive_thumbnail_name: file.name,
                        }));
                        setTab('content');
                    }}
                />
            )}

            {/* TAB 3: KEYWORD RESEARCH */}
            {tab === 'keywords' && (
                <div className="space-y-4">
                    {keywords.length === 0 ? (
                        <div className="card p-8 text-center shadow-sm">
                            <p className="text-sm font-medium text-gray-700">No keywords researched yet</p>
                            <p className="mt-1 text-xs text-gray-500">Ask Claude to research keywords for a channel. The results are saved here.</p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto card">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b">
                                    <tr>
                                        <th className="px-4 py-3">Keyword</th>
                                        <th className="px-4 py-3">Platform</th>
                                        <th className="px-4 py-3">Volume</th>
                                        <th className="px-4 py-3">Competition</th>
                                        <th className="px-4 py-3">Score</th>
                                        <th className="px-4 py-3">Trend</th>
                                        <th className="px-4 py-3">Related tags</th>
                                        <th className="px-4 py-3"></th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {keywords.map((kw) => (
                                        <tr key={kw.id} className="hover:bg-gray-50/70">
                                            <td className="px-4 py-3 font-semibold text-gray-900">
                                                {kw.keyword}
                                                <div className="text-xs font-normal text-gray-500">
                                                    {kw.source ? `Source: ${kw.source}` : 'Not researched yet'}
                                                </div>
                                                {kw.notes && <div className="mt-0.5 max-w-xs text-xs font-normal text-gray-600">{kw.notes}</div>}
                                            </td>
                                            <td className="px-4 py-3">
                                                <PlatformTag platform={kw.platform} />
                                            </td>
                                            <td className="px-4 py-3 tabular-nums text-gray-700">{kw.search_volume?.toLocaleString() ?? '–'}</td>
                                            <td className="px-4 py-3 tabular-nums text-gray-700">{kw.competition_score != null ? `${kw.competition_score}/100` : '–'}</td>
                                            <td className="px-4 py-3">
                                                {kw.overall_score != null ? (
                                                    <Badge tone={scoreTone(kw.overall_score)}>{kw.overall_score}</Badge>
                                                ) : (
                                                    '–'
                                                )}
                                            </td>
                                            <td className="px-4 py-3 capitalize text-xs font-medium text-gray-600">{kw.trend ? <span className="inline-flex items-center gap-1">{{ rising: '↑', falling: '↓' }[kw.trend] ?? '→'} {kw.trend}</span> : '–'}</td>
                                            <td className="px-4 py-3">
                                                <div className="flex flex-wrap gap-1">
                                                    {(kw.related_tags || []).slice(0, 5).map((tag) => (
                                                        <span key={tag} className="rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600">
                                                            {tag}
                                                        </span>
                                                    ))}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                {can('use_growth_tools') && (
                                                    <IconButton icon="trash" danger label={`Delete ${kw.keyword}`} onClick={() => deleteKwMut.mutate(kw.id)} />
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    <div className="lg:col-span-3">
                        <BestTimesHeatmap brandFilter={brandFilter} platformFilter={platformFilter} />
                    </div>
                </div>
            )}

            {/* TAB 4: COMPETITORS */}
            {tab === 'competitors' && (
                <div className="grid gap-6 lg:grid-cols-3">
                    {can('use_growth_tools') && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                setCompError('');
                                createCompMut.mutate(compForm);
                            }}
                            className="space-y-3 card p-5 self-start"
                        >
                            <div>
                                <h2 className="text-sm font-semibold text-gray-900">Track a competitor</h2>
                                <p className="text-xs text-gray-500">
                                    Auto-fetch live followers, avg views, engagement &amp; recent uploads by @handle or URL.
                                </p>
                            </div>
                            {compError && (
                                <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                                    {compError}
                                </div>
                            )}
                            <select
                                value={compForm.platform}
                                onChange={(e) =>
                                    setCompForm({
                                        ...compForm,
                                        platform: e.target.value,
                                        auto_fetch: e.target.value !== 'facebook',
                                    })
                                }
                                className="control w-full"
                            >
                                <option value="youtube">YouTube</option>
                                <option value="instagram">Instagram</option>
                                <option value="facebook">Facebook (Manual)</option>
                            </select>
                            <input
                                required
                                placeholder={
                                    compForm.platform === 'youtube'
                                        ? '@handle, channel URL, or UC... ID'
                                        : 'Handle (e.g. @competitor)'
                                }
                                value={compForm.handle}
                                onChange={(e) => setCompForm({ ...compForm, handle: e.target.value })}
                                className="control w-full"
                            />
                            {brands.length > 0 && (
                                <select
                                    value={compForm.social_brand_id}
                                    onChange={(e) => setCompForm({ ...compForm, social_brand_id: e.target.value })}
                                    className="control w-full"
                                >
                                    <option value="">Brand (Optional)</option>
                                    {brands.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.name}
                                        </option>
                                    ))}
                                </select>
                            )}
                            {accounts.filter((a) => a.platform === compForm.platform).length > 0 && (
                                <select
                                    value={compForm.social_account_id}
                                    onChange={(e) => setCompForm({ ...compForm, social_account_id: e.target.value })}
                                    className="control w-full"
                                >
                                    <option value="">Benchmark against my {compForm.platform} channel (auto)</option>
                                    {accounts
                                        .filter((a) => a.platform === compForm.platform)
                                        .map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.account_name} ({a.handle})
                                            </option>
                                        ))}
                                </select>
                            )}

                            {compForm.platform !== 'facebook' && (
                                <label className="flex cursor-pointer items-center gap-2 text-xs text-gray-600">
                                    <input
                                        type="checkbox"
                                        checked={Boolean(compForm.auto_fetch)}
                                        onChange={(e) => setCompForm({ ...compForm, auto_fetch: e.target.checked })}
                                    />
                                    Auto-fetch live stats &amp; recent videos from {compForm.platform}
                                </label>
                            )}

                            {(!compForm.auto_fetch || compForm.platform === 'facebook') && (
                                <>
                                    <input
                                        required
                                        placeholder="Channel / Profile Name"
                                        value={compForm.channel_name}
                                        onChange={(e) => setCompForm({ ...compForm, channel_name: e.target.value })}
                                        className="control w-full"
                                    />
                                    <div className="grid grid-cols-2 gap-2">
                                        <div>
                                            <label className="field-label">Followers</label>
                                            <input
                                                type="number"
                                                min="0"
                                                value={compForm.followers_count}
                                                onChange={(e) => setCompForm({ ...compForm, followers_count: Number(e.target.value) })}
                                                className="control w-full"
                                            />
                                        </div>
                                        <div>
                                            <label className="field-label">Avg Views</label>
                                            <input
                                                type="number"
                                                min="0"
                                                value={compForm.avg_views}
                                                onChange={(e) => setCompForm({ ...compForm, avg_views: Number(e.target.value) })}
                                                className="control w-full"
                                            />
                                        </div>
                                    </div>
                                    <input
                                        placeholder="Top Performing Video / Reel Title"
                                        value={compForm.top_video_title}
                                        onChange={(e) => setCompForm({ ...compForm, top_video_title: e.target.value })}
                                        className="control w-full"
                                    />
                                </>
                            )}
                            <button
                                type="submit"
                                disabled={createCompMut.isPending}
                                className="btn btn-sm btn-primary w-full"
                            >
                                {createCompMut.isPending
                                    ? compForm.auto_fetch
                                        ? 'Fetching & Adding…'
                                        : 'Adding…'
                                    : compForm.auto_fetch
                                      ? 'Track competitor'
                                      : 'Add competitor'}
                            </button>
                        </form>
                    )}

                    <div className="space-y-3 lg:col-span-2">
                        {adaptedNotice && (
                            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-green-200 bg-green-50 px-3.5 py-2 text-xs text-green-800">
                                <span className="inline-flex items-center gap-1.5"><Icon name="check" />{adaptedNotice}</span>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setAdaptedNotice('');
                                        setTab('content');
                                    }}
                                    className="font-semibold text-green-900 underline"
                                >
                                    Open planner
                                </button>
                            </div>
                        )}
                        {competitors.length === 0 ? (
                            <div className="card p-8 text-center shadow-sm">
                                <p className="text-sm font-medium text-gray-700">No competitors tracked yet</p>
                                <p className="mt-1 text-xs text-gray-500">
                                    Enter a YouTube or Instagram @handle to auto-fetch stats and benchmark against your channels.
                                </p>
                            </div>
                        ) : (
                            competitors.map((c) => {
                                const recentVideos = c.recent_videos_cache || [];
                                const isExpanded = expandedCompId === c.id;
                                const bench = c.benchmark;
                                return (
                                    <div key={c.id} className="card p-4 transition hover:border-indigo-200 space-y-3">
                                        <div className="flex flex-wrap items-start justify-between gap-3">
                                            <div className="flex min-w-0 flex-1 items-center gap-3">
                                                <Avatar src={c.avatar_url} name={c.channel_name} platform={c.platform} className="h-11 w-11" />
                                                    <div className="min-w-0">
                                                    <div className="flex flex-wrap items-center gap-2">

                                                        <span className="truncate font-semibold text-gray-900">{c.channel_name}</span>
                                                        <span className="text-xs text-gray-500">{c.handle}</span>
                                                        {c.brand?.name && (
                                                            <span className="rounded bg-indigo-50 px-1.5 py-0.5 text-xs font-medium text-indigo-700">
                                                                {c.brand.name}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <div className="mt-0.5 text-xs text-gray-500">
                                                        {c.last_checked_at ? `Synced ${new Date(c.last_checked_at).toLocaleString()}` : 'Not synced yet'}
                                                    </div>
                                                </div>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                {c.platform !== 'facebook' && can('use_growth_tools') && (
                                                    <button
                                                        type="button"
                                                        onClick={() => syncCompMut.mutate(c.id)}
                                                        disabled={syncCompMut.isPending}
                                                        className="btn btn-sm btn-secondary"
                                                    >
                                                        {syncCompMut.isPending ? 'Syncing…' : <><Icon name="refresh" />Refresh</>}
                                                    </button>
                                                )}
                                                {recentVideos.length > 0 && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setExpandedCompId(isExpanded ? null : c.id)}
                                                        className="btn btn-sm btn-secondary"
                                                    >
                                                        {isExpanded ? 'Hide Videos' : `Videos (${recentVideos.length})`}
                                                    </button>
                                                )}
                                                {can('use_growth_tools') && (
                                                    <button
                                                        type="button"
                                                        onClick={() => deleteCompMut.mutate(c.id)}
                                                        className="btn btn-sm btn-danger"
                                                    >
                                                        Remove
                                                    </button>
                                                )}
                                            </div>
                                        </div>

                                        {c.sync_error && (
                                            <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs text-amber-800">
                                                Sync warning: {c.sync_error}
                                            </div>
                                        )}

                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                        <Stat label="Followers" value={(c.followers_count || 0).toLocaleString()} />
                                        <Stat label="Average views" value={(c.avg_views || 0).toLocaleString()} />
                                        <Stat label="Engagement" value={`${Number(c.engagement_rate || 0).toFixed(2)}%`} />
                                        <Stat label="Uploads" value={`${Number(c.upload_frequency_per_week || 0).toFixed(1)} per week`} />
                                    </div>

                                    {bench && (
                                            <div className="flex flex-wrap items-center gap-2 border-t border-gray-200 pt-3 text-xs">
                                                <span className="text-gray-600">Compared with <span className="font-semibold text-gray-900">
                                                    {bench.own_account.account_name}</span>
                                                </span>
                                                <span className={`font-medium ${bench.deltas.followers_diff >= 0 ? 'text-green-700' : 'text-amber-700'}`}>
                                                    {bench.deltas.followers_diff >= 0 ? '+' : ''}
                                                    {bench.deltas.followers_diff.toLocaleString()} followers
                                                </span>
                                                <span className="text-gray-500">·</span>
                                                <span className={`font-medium ${bench.deltas.avg_views_diff >= 0 ? 'text-green-700' : 'text-amber-700'}`}>
                                                    {bench.deltas.avg_views_diff >= 0 ? '+' : ''}
                                                    {bench.deltas.avg_views_diff.toLocaleString()} avg views
                                                </span>
                                                <span className="text-gray-500">·</span>
                                                <span className={`font-medium ${bench.deltas.engagement_diff >= 0 ? 'text-green-700' : 'text-amber-700'}`}>
                                                    {bench.deltas.engagement_diff >= 0 ? '+' : ''}
                                                    {bench.deltas.engagement_diff}% eng
                                                </span>
                                            </div>
                                        )}

                                        {c.top_video_title && (
                                            <div className="text-xs text-gray-600">
                                                <span className="font-medium text-gray-700">Top:</span>{' '}
                                                {c.top_video_url ? (
                                                    <a href={c.top_video_url} target="_blank" rel="noreferrer" className="text-indigo-600 hover:underline">
                                                        “{c.top_video_title}”
                                                    </a>
                                                ) : (
                                                    `“${c.top_video_title}”`
                                                )}
                                                {c.top_video_views > 0 && ` · ${c.top_video_views.toLocaleString()} ${c.platform === 'instagram' ? 'likes' : 'views'}`}
                                            </div>
                                        )}

                                        {isExpanded && recentVideos.length > 0 && (
                                            <div className="divide-y divide-gray-100 rounded-xl border border-gray-100 bg-gray-50/70">
                                                {recentVideos.map((v) => (
                                                    <div key={v.id || v.title} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs">
                                                        <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                                            {v.thumbnail_url && (
                                                                <img src={v.thumbnail_url} alt="" className="h-9 w-16 rounded object-cover shrink-0" />
                                                            )}
                                                            <div className="min-w-0">
                                                                {v.url ? (
                                                                    <a href={v.url} target="_blank" rel="noreferrer" className="block truncate font-medium text-gray-900 hover:text-indigo-600">
                                                                        {v.title}
                                                                    </a>
                                                                ) : (
                                                                    <div className="truncate font-medium text-gray-900">{v.title}</div>
                                                                )}
                                                                <div className="text-xs text-gray-500">
                                                                    {v.views > 0 ? `${v.views.toLocaleString()} views · ` : ''}
                                                                    {v.likes.toLocaleString()} likes · {v.comments.toLocaleString()} comments
                                                                    {v.published_at ? ` · ${new Date(v.published_at).toLocaleDateString()}` : ''}
                                                                </div>
                                                            </div>
                                                        </div>
                                                        {can('create_social_contents') && (
                                                            <button
                                                                type="button"
                                                                disabled={adaptCompVideoMut.isPending}
                                                                onClick={() => adaptCompVideoMut.mutate({ competitor: c, video: v })}
                                                                className="btn btn-sm btn-secondary shrink-0"
                                                            >
                                                                Save as idea
                                                            </button>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            })
                        )}
                    </div>
                </div>
            )}

            {/* TAB 5: IDEAS */}
            {tab === 'ideas' && (
                <div className="space-y-4">
                    {ideas.length > 0 && (
                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                            <label className="flex items-center gap-2 text-gray-600">
                                <input type="checkbox" checked={showDismissed} onChange={(e) => setShowDismissed(e.target.checked)} />
                                Show dismissed ({dismissedIdeas})
                            </label>
                            {can('use_growth_tools') && templateIdeas > 0 && (
                                <button
                                    disabled={deleteTemplateIdeasMut.isPending}
                                    onClick={() => {
                                        if (window.confirm('Delete all old template ideas on every platform? This cannot be undone. Researched ideas are kept.')) {
                                            deleteTemplateIdeasMut.mutate();
                                        }
                                    }}
                                    className="btn btn-sm btn-danger"
                                >
                                    {deleteTemplateIdeasMut.isPending ? 'Deleting…' : `Delete old template ideas (${templateIdeas})`}
                                </button>
                            )}
                        </div>
                    )}
                    {visibleIdeas.length === 0 ? (
                        <div className="card p-8 text-center shadow-sm">
                            <p className="text-sm font-medium text-gray-700">{ideas.length ? 'All ideas are dismissed' : 'No ideas saved yet'}</p>
                            <p className="mt-1 text-xs text-gray-500">Ask Claude for ideas for a channel. The ones it saves appear here.</p>
                        </div>
                    ) : (
                        <div className="grid gap-4 md:grid-cols-2">
                            {visibleIdeas.map((idea) => (
                                <div key={idea.id} className="flex flex-col justify-between card p-4 transition hover:border-indigo-200">
                                    <div>
                                        <div className="flex items-center justify-between gap-2">
                                            <PlatformTag platform={idea.platform}>{idea.angle || 'Idea'}</PlatformTag>
                                            {idea.predicted_score != null && (
                                                <Badge tone={scoreTone(idea.predicted_score)}>Score {idea.predicted_score}</Badge>
                                            )}
                                        </div>
                                        <h3 className="mt-2.5 font-semibold text-gray-900">{idea.title}</h3>
                                        {idea.hook && <p className="mt-1 text-sm text-gray-700">{idea.hook}</p>}
                                        {idea.rationale && <p className="mt-2 text-xs text-gray-500">Why: {idea.rationale}</p>}
                                        {idea.source === 'template' && (
                                            <p className="mt-2 text-xs text-gray-500">Made from an old template, not from research.</p>
                                        )}
                                    </div>
                                    <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3 text-xs">
                                        <Badge className="capitalize">{idea.status}</Badge>
                                    {can('use_growth_tools') && idea.status !== 'converted' && (
                                        <>
                                            <button
                                                onClick={() => updateIdeaMut.mutate({ id: idea.id, status: 'saved' })}
                                                className="btn btn-sm btn-secondary"
                                            >
                                                Save
                                            </button>
                                            <button
                                                onClick={() => updateIdeaMut.mutate({ id: idea.id, status: 'dismissed' })}
                                                className="btn btn-sm btn-secondary"
                                            >
                                                Dismiss
                                            </button>
                                            {accounts.length > 0 && (
                                                <button
                                                    onClick={() =>
                                                        convertIdeaMut.mutate({
                                                            id: idea.id,
                                                            accountId: Number(selectedAccountId || accounts[0].id),
                                                        })
                                                    }
                                                    className="btn btn-sm btn-primary"
                                                >
                                                    Convert to draft
                                                </button>
                                            )}
                                        </>
                                    )}
                                    {can('use_growth_tools') && (
                                        <button
                                            disabled={deleteIdeaMut.isPending}
                                            onClick={() => {
                                                if (window.confirm(`Delete "${idea.title}"? This cannot be undone.`)) deleteIdeaMut.mutate(idea.id);
                                            }}
                                            className="btn btn-sm btn-danger ml-auto"
                                        >
                                            Delete
                                        </button>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                    )}
                </div>
            )}

            {brandModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/45 p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            saveBrandMut.mutate({ id: editingBrand?.id, payload: brandForm });
                        }}
                        className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="text-base font-semibold text-gray-900">
                                {editingBrand ? `Edit ${editingBrand.name}` : 'New brand'}
                            </h3>
                            <button
                                type="button"
                                onClick={() => setBrandModalOpen(false)}
                                aria-label="Close"
                                className="btn btn-icon btn-ghost"
                            >
                                <Icon name="close" />
                            </button>
                        </div>

                        <div className="space-y-3">
                            <div>
                                <label className="field-label">Brand Name</label>
                                <input
                                    required
                                    value={brandForm.name}
                                    onChange={(e) => setBrandForm({ ...brandForm, name: e.target.value })}
                                    placeholder="e.g. Krishna Motivation"
                                    className="control w-full"
                                />
                            </div>
                            <div>
                                <label className="field-label">Niche (Optional)</label>
                                <input
                                    value={brandForm.niche}
                                    onChange={(e) => setBrandForm({ ...brandForm, niche: e.target.value })}
                                    placeholder="e.g. Motivation, Spirituality"
                                    className="control w-full"
                                />
                            </div>
                            <label className="flex cursor-pointer items-start gap-2.5 rounded-lg border border-gray-200 bg-gray-50 p-2.5 text-xs">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={Boolean(brandForm.made_for_kids)}
                                    onChange={(e) => setBrandForm({ ...brandForm, made_for_kids: e.target.checked })}
                                />
                                <span>
                                    <span className="block font-medium text-gray-800">Made for Kids (YouTube COPPA)</span>
                                    <span className="text-xs text-gray-500">
                                        Sent as <code>selfDeclaredMadeForKids</code> on every YouTube upload &amp; sync (defaults to No).
                                    </span>
                                </span>
                            </label>
                            <div>
                                <label className="field-label">
                                    Link Channels (YouTube, Instagram, Facebook)
                                </label>
                                <div className="max-h-48 space-y-1.5 overflow-y-auto rounded-lg border p-2">
                                    {accounts.map((a) => {
                                        const checked = brandForm.account_ids.includes(a.id);
                                        return (
                                            <label key={a.id} className="flex cursor-pointer items-center gap-2 rounded p-1.5 text-xs hover:bg-gray-50">
                                                <input
                                                    type="checkbox"
                                                    checked={checked}
                                                    onChange={(e) =>
                                                        setBrandForm((prev) => ({
                                                            ...prev,
                                                            account_ids: e.target.checked
                                                                ? [...prev.account_ids, a.id]
                                                                : prev.account_ids.filter((id) => id !== a.id),
                                                        }))
                                                    }
                                                />
                                                <PlatformTag platform={a.platform} />
                                                <span className="truncate font-medium text-gray-900">{a.account_name}</span>
                                            </label>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>

                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setBrandModalOpen(false)}
                                className="btn btn-sm btn-secondary"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={saveBrandMut.isPending}
                                className="btn btn-sm btn-primary"
                            >
                                {saveBrandMut.isPending ? 'Saving…' : 'Save Brand'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {strategyAccount && strategyForm && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/45 p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            const split = (str) =>
                                String(str || '')
                                    .split(/[,\s]+/)
                                    .map((s) => s.trim())
                                    .filter(Boolean);
                            saveStrategyMut.mutate({
                                id: strategyAccount.id,
                                growth_strategy: {
                                    goal: strategyForm.goal || '',
                                    cadence: strategyForm.cadence || '',
                                    best_times: split(strategyForm.bestTimesText),
                                    content_focus: strategyForm.content_focus || '',
                                    title_or_hook_rule: strategyForm.title_or_hook_rule || '',
                                    default_tags: String(strategyForm.defaultTagsText || '')
                                        .split(',')
                                        .map((s) => s.trim())
                                        .filter(Boolean),
                                    default_hashtags: split(strategyForm.defaultHashtagsText),
                                    description_footer: strategyForm.description_footer || '',
                                    default_first_comment: strategyForm.default_first_comment || '',
                                    pin_first_comment: Boolean(strategyForm.pin_first_comment),
                                },
                            });
                        }}
                        className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-white p-5 shadow-xl space-y-3.5"
                    >
                        <div className="flex items-start justify-between gap-2 border-b border-gray-100 pb-3">
                            <div>
                                <h3 className="text-base font-semibold text-gray-900">
                                    {PLATFORM_LABELS[strategyAccount.platform] || strategyAccount.platform} growth strategy
                                </h3>
                                <p className="text-xs text-gray-500">
                                    {strategyAccount.account_name} · Applied to Content Planner &amp; Cross-Posting
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setStrategyAccount(null)}
                                aria-label="Close"
                                className="btn btn-icon btn-ghost"
                            >
                                <Icon name="close" />
                            </button>
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="field-label">Primary Goal</label>
                                <input
                                    value={strategyForm.goal}
                                    onChange={(e) => setStrategyForm({ ...strategyForm, goal: e.target.value })}
                                    className="control w-full"
                                />
                            </div>
                            <div>
                                <label className="field-label">Posting Cadence</label>
                                <input
                                    value={strategyForm.cadence}
                                    onChange={(e) => setStrategyForm({ ...strategyForm, cadence: e.target.value })}
                                    className="control w-full"
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="field-label">Content Focus</label>
                                <input
                                    value={strategyForm.content_focus}
                                    onChange={(e) => setStrategyForm({ ...strategyForm, content_focus: e.target.value })}
                                    className="control w-full"
                                />
                            </div>
                            <div>
                                <label className="field-label">Best Posting Times</label>
                                <input
                                    placeholder="08:00, 18:00"
                                    value={strategyForm.bestTimesText}
                                    onChange={(e) => setStrategyForm({ ...strategyForm, bestTimesText: e.target.value })}
                                    className="control w-full"
                                />
                            </div>
                        </div>

                        <div>
                            <label className="field-label">Title / Hook Rule</label>
                            <input
                                value={strategyForm.title_or_hook_rule}
                                onChange={(e) => setStrategyForm({ ...strategyForm, title_or_hook_rule: e.target.value })}
                                className="control w-full"
                            />
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="field-label">Default Tags (comma-sep)</label>
                                <input
                                    placeholder="tag1, tag2"
                                    value={strategyForm.defaultTagsText}
                                    onChange={(e) => setStrategyForm({ ...strategyForm, defaultTagsText: e.target.value })}
                                    className="control w-full"
                                />
                            </div>
                            <div>
                                <label className="field-label">Default Hashtags</label>
                                <input
                                    placeholder="#Shorts #Motivation"
                                    value={strategyForm.defaultHashtagsText}
                                    onChange={(e) => setStrategyForm({ ...strategyForm, defaultHashtagsText: e.target.value })}
                                    className="control w-full"
                                />
                            </div>
                        </div>

                        <div>
                            <label className="field-label">Description / Caption Footer</label>
                            <textarea
                                rows={2}
                                placeholder="Auto-appended CTA, links, or channel bio when adapting posts…"
                                value={strategyForm.description_footer}
                                onChange={(e) => setStrategyForm({ ...strategyForm, description_footer: e.target.value })}
                                className="control w-full"
                            />
                        </div>

                        <div>
                            <div className="mb-1 flex items-center justify-between">
                                <label className="text-xs font-medium text-gray-700">Default First Comment</label>
                                <label className="flex items-center gap-1.5 text-xs text-gray-600">
                                    <input
                                        type="checkbox"
                                        checked={Boolean(strategyForm.pin_first_comment)}
                                        onChange={(e) => setStrategyForm({ ...strategyForm, pin_first_comment: e.target.checked })}
                                    />
                                    Pin intent
                                </label>
                            </div>
                            <textarea
                                rows={2}
                                placeholder="Platform-specific first comment CTA…"
                                value={strategyForm.default_first_comment}
                                onChange={(e) => setStrategyForm({ ...strategyForm, default_first_comment: e.target.value })}
                                className="control w-full"
                            />
                        </div>

                        <div className="flex justify-end gap-2 border-t border-gray-100 pt-3">
                            <button
                                type="button"
                                onClick={() => setStrategyAccount(null)}
                                className="btn btn-sm btn-secondary"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={saveStrategyMut.isPending}
                                className="btn btn-sm btn-primary"
                            >
                                {saveStrategyMut.isPending ? 'Saving…' : 'Save Strategy'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
            </div>
        </div>
    );
}
