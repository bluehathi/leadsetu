import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery } from '@tanstack/react-query';
import { socialApi } from '../api/social';
import ContentCalendarView from './ContentCalendarView';
import ContentViewBody from './ContentViewBody';
import CarouselSlides, { MAX_SLIDES } from './CarouselSlides';
import DriveFilePickerModal from './DriveFilePickerModal';
import PlatformPreviewCard from './PlatformPreviewCard';
import { useMe } from '../hooks/useMe';

const STAGES = [
    { id: 'all', label: 'All' },
    { id: 'idea', label: 'Ideas' },
    { id: 'competitor_idea', label: 'Competitor Ideas' },
    { id: 'draft', label: 'Drafts' },
    { id: 'scheduled', label: 'Scheduled' },
    { id: 'published', label: 'Published' },
];

const PRODUCTION_STAGES = [
    { id: 'script', label: '📝 Script', badge: 'bg-slate-100 text-slate-700' },
    { id: 'voiceover', label: '🎙️ Voiceover', badge: 'bg-violet-100 text-violet-800' },
    { id: 'video', label: '🎬 Video', badge: 'bg-blue-100 text-blue-800' },
    { id: 'thumbnail', label: '🖼️ Thumbnail', badge: 'bg-amber-100 text-amber-800' },
    { id: 'ready', label: '✅ Ready', badge: 'bg-green-100 text-green-800' },
    { id: 'hold', label: '⏸️ Hold', badge: 'bg-yellow-100 text-yellow-800' },
    { id: 'dropped', label: '🗑️ Dropped', badge: 'bg-red-100 text-red-700' },
];

const prodStageMeta = (stage) => PRODUCTION_STAGES.find((s) => s.id === stage) || PRODUCTION_STAGES[0];

const scoreBadge = (score) => {
    if (score >= 80) return 'bg-green-100 text-green-800';
    if (score >= 50) return 'bg-yellow-100 text-yellow-800';
    return 'bg-red-100 text-red-800';
};

function formatFileBytes(bytes) {
    if (!bytes) return null;
    const units = ['B', 'KB', 'MB', 'GB'];
    let i = 0;
    let val = bytes;
    while (val >= 1024 && i < units.length - 1) {
        val /= 1024;
        i++;
    }
    return `${val.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

const isPublishing = (item) => ['queued', 'publishing'].includes(item.publish_state);
// "Publish" is offered only when nothing is on its way out or waiting for a decision.
const canPublish = (item) => !isPublishing(item) && item.publish_state !== 'needs_review';

const platformBadge = (platform) =>
    platform === 'youtube'
        ? 'bg-red-100 text-red-700'
        : platform === 'facebook'
            ? 'bg-blue-100 text-blue-700'
            : 'bg-pink-100 text-pink-700';

export default function ContentPlannerTab({
    accounts,
    brands = [],
    brandFilter = '',
    setBrandFilter = null,
    contents,
    contentForm,
    setContentForm,
    emptyContent,
    canManage,
    onSaved,
}) {
    const [stageFilter, setStageFilter] = useState(() => localStorage.getItem('leadsetu_planner_stage') || 'all');
    const [prodStageFilter, setProdStageFilter] = useState(() => localStorage.getItem('leadsetu_planner_prod_stage') || 'all');
    const [failedOnly, setFailedOnly] = useState(() => localStorage.getItem('leadsetu_planner_failed') === '1');
    const [viewMode, setViewMode] = useState(() => localStorage.getItem('leadsetu_planner_view') || 'list');
    const [sortBy, setSortBy] = useState(() => localStorage.getItem('leadsetu_planner_sort') || 'newest');
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(() => Number(localStorage.getItem('leadsetu_planner_page_size')) || 10);
    const [formTab, setFormTab] = useState('basics');
    const [showCrossPost, setShowCrossPost] = useState(false);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [expandedSeoId, setExpandedSeoId] = useState(null);
    const [search, setSearch] = useState(() => localStorage.getItem('leadsetu_planner_search') || '');

    useEffect(() => {
        try {
            localStorage.setItem('leadsetu_planner_stage', stageFilter);
            localStorage.setItem('leadsetu_planner_prod_stage', prodStageFilter);
            localStorage.setItem('leadsetu_planner_failed', failedOnly ? '1' : '0');
            localStorage.setItem('leadsetu_planner_view', viewMode);
            localStorage.setItem('leadsetu_planner_sort', sortBy);
            localStorage.setItem('leadsetu_planner_page_size', String(pageSize));
            localStorage.setItem('leadsetu_planner_search', search);
        } catch {
            // ignore storage errors
        }
    }, [stageFilter, prodStageFilter, failedOnly, viewMode, sortBy, pageSize, search]);
    const [editingId, setEditingId] = useState(null);
    const [viewingId, setViewingId] = useState(null);
    const [trialOnly, setTrialOnly] = useState(false);
    const [publishPrivacy, setPublishPrivacy] = useState({});
    const [drivePickerMode, setDrivePickerMode] = useState(null);
    const [extraAccountIds, setExtraAccountIds] = useState([]);
    const [shareItem, setShareItem] = useState(null);
    const [shareTargets, setShareTargets] = useState([]);
    const [sharePublishNow, setSharePublishNow] = useState(false);
    const [shareYtPrivacy, setShareYtPrivacy] = useState('private');
    const [shareResult, setShareResult] = useState(null);
    const [commentItem, setCommentItem] = useState(null);
    const [commentText, setCommentText] = useState('');
    const [commentError, setCommentError] = useState('');
    const [errorMsg, setErrorMsg] = useState('');
    const [syncStatus, setSyncStatus] = useState(null);

    // Auto-select first available channel (within active brand filter if set).
    const effectiveAccountId =
        contentForm.social_account_id && accounts.some((a) => String(a.id) === String(contentForm.social_account_id))
            ? contentForm.social_account_id
            : accounts[0]
                ? String(accounts[0].id)
                : '';

    const { data: bestTimes } = useQuery({
        queryKey: ['social-best-posting-times', brandFilter],
        queryFn: () =>
            socialApi.getBestPostingTimes({
                ...(brandFilter ? { social_brand_id: brandFilter } : {}),
            }),
        enabled: viewMode === 'calendar',
    });

    const selectedAccount = accounts.find((a) => String(a.id) === String(effectiveAccountId)) || null;
    const selectedPlatform = selectedAccount?.platform || contentForm.platform || 'youtube';
    const isCarousel = selectedPlatform === 'instagram' && contentForm.content_type === 'carousel';
    const slides = contentForm.drive_media || [];
    // A Facebook post has either photos or one video.
    const isFacebook = selectedPlatform === 'facebook';
    const hasFbPhotos = isFacebook && slides.length > 0;
    const showSlides = isCarousel || hasFbPhotos || (isFacebook && contentForm.content_type === 'post' && !contentForm.drive_file_id);
    const hideSingleMedia = isCarousel || hasFbPhotos;
    const activeStrategy = selectedAccount?.growth_strategy || null;

    const splitList = (str) =>
        String(str || '')
            .split(/[,\s]+/)
            .map((s) => s.trim())
            .filter(Boolean);

    const createMut = useMutation({
        mutationFn: async ({ payload, alsoShareIds }) => {
            const created = await socialApi.createContent(payload);
            if (alsoShareIds.length > 0) {
                await socialApi.shareContent(created.id, { target_account_ids: alsoShareIds });
            }
            return created;
        },
        onSuccess: () => {
            setErrorMsg('');
            setExtraAccountIds([]);
            setDrawerOpen(false);
            setContentForm({ ...emptyContent, social_account_id: effectiveAccountId });
            onSaved();
        },
        onError: (err) => setErrorMsg(err?.response?.data?.message || 'Failed to save content.'),
    });

    const shareMut = useMutation({
        mutationFn: ({ id, payload }) => socialApi.shareContent(id, payload),
        onSuccess: (res) => {
            setShareResult(res);
            onSaved();
        },
        onError: (err) => {
            setShareResult({ created: [], errors: [err?.response?.data?.message || 'Failed to share content.'] });
        },
    });

    const commentMut = useMutation({
        mutationFn: ({ id, payload }) => socialApi.updateFirstComment(id, payload),
        onSuccess: () => {
            setCommentError('');
            setCommentItem(null);
            onSaved();
        },
        onError: (err) => {
            setCommentError(err?.response?.data?.message || 'Failed to post/update comment.');
        },
    });

    const updateMut = useMutation({
        mutationFn: ({ id, payload }) => socialApi.updateContent(id, payload),
        onSuccess: () => {
            setErrorMsg('');
            setEditingId(null);
            setDrawerOpen(false);
            setContentForm({ ...emptyContent, social_account_id: effectiveAccountId });
            onSaved();
        },
        onError: (err) => setErrorMsg(err?.response?.data?.message || 'Failed to update content.'),
    });

    const statusMut = useMutation({
        mutationFn: ({ id, status }) => socialApi.updateContent(id, { status }),
        onSuccess: onSaved,
        onError: (err) => setSyncStatus({ type: 'error', text: err?.response?.data?.message || 'Failed to change the status.' }),
    });

    const deleteMut = useMutation({
        mutationFn: socialApi.deleteContent,
        onSuccess: onSaved,
    });

    const duplicateMut = useMutation({
        mutationFn: (id) => socialApi.duplicateContent(id),
        onSuccess: (copy) => {
            setErrorMsg('');
            setSyncStatus({ type: 'success', text: `Duplicated as draft #${copy.id}: ${copy.title}` });
            onSaved();
        },
        onError: (err) => {
            const msg = err?.response?.data?.message || 'Failed to duplicate content.';
            setErrorMsg(msg);
            setSyncStatus({ type: 'error', text: msg });
        },
    });

    const preCheckMut = useMutation({
        mutationFn: (id) => socialApi.prePublishCheck(id),
        onSuccess: (res) => {
            setSyncStatus({
                type: res.ok ? 'success' : 'error',
                text: res.ok
                    ? 'Pre-publish check passed — token & Drive media are ready.'
                    : `Pre-publish issues: ${res.issues.join(' · ')}`,
            });
            onSaved();
        },
        onError: (err) => {
            setSyncStatus({ type: 'error', text: err?.response?.data?.message || 'Pre-publish check failed.' });
        },
    });

    const thumbNotice = (updated) => {
        if (!updated?.drive_thumbnail_file_id) return '';
        if (updated.thumbnail_status === 'uploaded') return ' · Thumbnail uploaded ✓';
        if (updated.thumbnail_status === 'ignored_on_short') return ' · Thumbnail sent (Shorts use video frame)';
        if (updated.thumbnail_status === 'failed') return ` · Thumbnail failed: ${updated.thumbnail_error || 'Upload error'}`;
        return '';
    };

    const publishMut = useMutation({
        mutationFn: ({ id, privacy }) => socialApi.publishFromDrive(id, privacy),
        onSuccess: (updated) => {
            setErrorMsg('');
            setSyncStatus({
                type: 'success',
                text: `#${updated?.id || ''} is queued for ${updated?.platform || 'the channel'}. You'll be notified when it's live.`,
            });
            onSaved();
        },
        onError: (err) => {
            const msg = err?.response?.data?.message || 'Failed to publish content.';
            setErrorMsg(msg);
            setSyncStatus({ type: 'error', text: msg });
            onSaved();
        },
    });

    const resolveMut = useMutation({
        mutationFn: ({ id, isLive }) => socialApi.resolvePublish(id, { is_live: isLive }),
        onSuccess: (updated) => {
            setSyncStatus({
                type: 'success',
                text: updated.status === 'published' ? `#${updated.id} is marked as published.` : `#${updated.id} is queued to publish again.`,
            });
            onSaved();
        },
        onError: (err) => {
            setSyncStatus({ type: 'error', text: err?.response?.data?.message || 'Could not update this post.' });
        },
    });

    const syncYtMut = useMutation({
        mutationFn: (id) => socialApi.syncContentToYouTube(id),
        onSuccess: (updated) => {
            setErrorMsg('');
            const isThumbFail = updated?.thumbnail_status === 'failed';
            setSyncStatus({
                type: isThumbFail ? 'error' : 'success',
                text: `Synced updates for #${updated?.id || ''} to YouTube!${thumbNotice(updated)}`,
            });
            onSaved();
        },
        onError: (err) => {
            const msg = err?.response?.data?.message || 'Failed to sync updates to YouTube.';
            setErrorMsg(msg);
            setSyncStatus({ type: 'error', text: msg });
        },
    });

    const syncFbMut = useMutation({
        mutationFn: (id) => socialApi.syncContentToFacebook(id),
        onSuccess: (updated) => {
            setErrorMsg('');
            setSyncStatus({
                type: 'success',
                text: `Synced updates for #${updated?.id || ''} to Facebook!`,
            });
            onSaved();
        },
        onError: (err) => {
            const msg = err?.response?.data?.message || 'Failed to sync updates to Facebook.';
            setErrorMsg(msg);
            setSyncStatus({ type: 'error', text: msg });
        },
    });

    const importYtMut = useMutation({
        mutationFn: async () => {
            const ytAccounts = accounts.filter((a) => a.platform === 'youtube');
            let imported = 0;
            let linked = 0;
            let updated = 0;
            for (const acc of ytAccounts) {
                const res = await socialApi.syncYouTubeToPlanner(acc.id, 200);
                imported += res?.imported || 0;
                linked += res?.linked || 0;
                updated += res?.updated || 0;
            }
            return { imported, linked, updated };
        },
        onSuccess: ({ imported, linked, updated }) => {
            setErrorMsg('');
            setSyncStatus({ type: 'success', text: `YouTube synced: ${imported} imported, ${linked} linked, ${updated} updated.` });
            onSaved();
        },
        onError: (err) => {
            const msg = err?.response?.data?.message || 'Failed to import YouTube videos.';
            setErrorMsg(msg);
            setSyncStatus({ type: 'error', text: msg });
        },
    });

    const importIgMut = useMutation({
        mutationFn: async () => {
            const igAccounts = accounts.filter((a) => a.platform === 'instagram');
            let imported = 0;
            let linked = 0;
            let updated = 0;
            for (const acc of igAccounts) {
                const res = await socialApi.syncInstagramToPlanner(acc.id, 500);
                imported += res?.imported || 0;
                linked += res?.linked || 0;
                updated += res?.updated || 0;
            }
            return { imported, linked, updated };
        },
        onSuccess: ({ imported, linked, updated }) => {
            setErrorMsg('');
            setSyncStatus({ type: 'success', text: `Instagram synced: ${imported} imported, ${linked} linked, ${updated} updated.` });
            onSaved();
        },
        onError: (err) => {
            const msg = err?.response?.data?.message || 'Failed to import Instagram media.';
            setErrorMsg(msg);
            setSyncStatus({ type: 'error', text: msg });
        },
    });

    const brandScopedContents = useMemo(() => {
        if (!brandFilter) return contents;
        const selectedBrand = brands.find((b) => String(b.id) === String(brandFilter));
        const allowedIds = new Set(
            (selectedBrand?.accounts || accounts).map((a) => Number(a.id))
        );
        return contents.filter((c) => allowedIds.has(Number(c.social_account_id)));
    }, [contents, brands, accounts, brandFilter]);

    const stageCounts = useMemo(() => {
        const counts = { all: brandScopedContents.length, idea: 0, competitor_idea: 0, draft: 0, scheduled: 0, published: 0 };
        brandScopedContents.forEach((c) => {
            if (counts[c.status] !== undefined) counts[c.status]++;
        });
        return counts;
    }, [brandScopedContents]);

    const prodStageCounts = useMemo(() => {
        const counts = { all: brandScopedContents.length };
        PRODUCTION_STAGES.forEach((s) => {
            counts[s.id] = 0;
        });
        brandScopedContents.forEach((c) => {
            const st = c.production_stage || 'script';
            if (counts[st] !== undefined) counts[st]++;
        });
        return counts;
    }, [brandScopedContents]);

    const failedCount = useMemo(() => brandScopedContents.filter((c) => Boolean(c.publish_error)).length, [brandScopedContents]);
    const trialCount = useMemo(() => brandScopedContents.filter((c) => c.platform === 'instagram' && c.is_trial_reel).length, [brandScopedContents]);
    const trialComparison = useMemo(() => {
        const pubReels = brandScopedContents.filter(
            (c) => c.platform === 'instagram' && c.status === 'published' && ['reel', 'video'].includes(c.content_type)
        );
        const trials = pubReels.filter((c) => c.is_trial_reel);
        const regular = pubReels.filter((c) => !c.is_trial_reel);
        if (trials.length === 0) return null;
        const avg = (arr, key) => (arr.length ? Math.round(arr.reduce((s, x) => s + (x[key] || 0), 0) / arr.length) : 0);
        return {
            trialCount: trials.length,
            regularCount: regular.length,
            trialAvgViews: avg(trials, 'views_count'),
            regularAvgViews: avg(regular, 'views_count'),
            trialAvgLikes: avg(trials, 'likes_count'),
            regularAvgLikes: avg(regular, 'likes_count'),
        };
    }, [brandScopedContents]);

    const filteredContents = useMemo(() => {
        const q = search.trim().toLowerCase();
        const list = brandScopedContents.filter((item) => {
            if (stageFilter !== 'all' && item.status !== stageFilter) return false;
            if (prodStageFilter !== 'all' && (item.production_stage || 'script') !== prodStageFilter) return false;
            if (failedOnly && !item.publish_error) return false;
            if (trialOnly && !(item.platform === 'instagram' && item.is_trial_reel)) return false;
            if (q && !item.title.toLowerCase().includes(q) && !(item.target_keyword || '').toLowerCase().includes(q)) {
                return false;
            }
            return true;
        });

        return [...list].sort((a, b) => {
            if (sortBy === 'most_viewed') {
                return (b.views_count || 0) - (a.views_count || 0);
            }
            if (sortBy === 'highest_seo') {
                return (b.seo_score || 0) - (a.seo_score || 0);
            }
            if (sortBy === 'scheduled_soon') {
                const aTime = a.scheduled_at ? new Date(a.scheduled_at).getTime() : Number.MAX_SAFE_INTEGER;
                const bTime = b.scheduled_at ? new Date(b.scheduled_at).getTime() : Number.MAX_SAFE_INTEGER;
                return aTime - bTime;
            }
            return (b.id || 0) - (a.id || 0);
        });
    }, [brandScopedContents, stageFilter, prodStageFilter, failedOnly, trialOnly, search, sortBy]);

    useEffect(() => {
        setPage(1);
    }, [brandFilter, stageFilter, prodStageFilter, failedOnly, search, sortBy]);

    const totalPages = Math.max(1, Math.ceil(filteredContents.length / pageSize));
    const currentPage = Math.min(page, totalPages);
    const startIdx = (currentPage - 1) * pageSize;
    const endIdx = Math.min(startIdx + pageSize, filteredContents.length);
    const paginatedContents = useMemo(
        () => filteredContents.slice(startIdx, endIdx),
        [filteredContents, startIdx, endIdx]
    );

    useEffect(() => {
        if (!editingId && (contentForm.drive_file_id || contentForm.drive_thumbnail_file_id)) {
            setDrawerOpen(true);
        }
    }, [contentForm.drive_file_id, contentForm.drive_thumbnail_file_id, editingId]);

    const { me } = useMe();
    const workspaceTz = me?.workspace?.timezone || 'Asia/Kolkata';

    const toLocalInputValue = (isoStr) => {
        if (!isoStr) return '';
        const d = new Date(isoStr);
        if (Number.isNaN(d.getTime())) return String(isoStr).slice(0, 16);
        const parts = Object.fromEntries(
            new Intl.DateTimeFormat('en-CA', {
                timeZone: workspaceTz,
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                hourCycle: 'h23',
            })
                .formatToParts(d)
                .map((p) => [p.type, p.value])
        );
        return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
    };

    const localInputToUtcIso = (localStr) => {
        if (!localStr) return null;
        if (/[zZ]|[+-]\d{2}:?\d{2}$/.test(localStr)) return localStr;
        const normalized = localStr.replace('T', ' ');
        return normalized.length === 16 ? `${normalized}:00` : normalized;
    };

    const editingItem = useMemo(
        () => (editingId ? contents.find((c) => c.id === editingId) : null),
        [editingId, contents]
    );
    const viewingItem = useMemo(
        () => (viewingId ? contents.find((c) => c.id === viewingId) : null),
        [viewingId, contents]
    );
    const isPublishedIgLocked = Boolean(
        editingId && editingItem?.platform === 'instagram' && editingItem?.status === 'published'
    );

    const handleSubmit = (e) => {
        e.preventDefault();
        if (!effectiveAccountId) {
            setErrorMsg('Please connect a YouTube or Instagram channel first.');
            return;
        }
        if (isCarousel && contentForm.status === 'scheduled' && slides.length < 2) {
            setErrorMsg('Add at least 2 slides before scheduling a carousel.');
            return;
        }
        const selectedAcc = accounts.find((a) => String(a.id) === String(effectiveAccountId));
        const payload = {
            social_account_id: Number(effectiveAccountId),
            platform: selectedAcc?.platform || contentForm.platform || 'youtube',
            content_type: contentForm.content_type,
            title: contentForm.title,
            target_keyword: contentForm.target_keyword || null,
            hook: contentForm.hook || null,
            description: contentForm.description || null,
            notes: contentForm.notes || null,
            first_comment: contentForm.first_comment || null,
            pin_first_comment: contentForm.pin_first_comment ?? true,
            contains_ai_content: Boolean(contentForm.contains_ai_content),
            is_trial_reel: selectedPlatform === 'instagram' ? Boolean(contentForm.is_trial_reel) : false,
            trial_graduation_strategy: contentForm.trial_graduation_strategy || 'SS_PERFORMANCE',
            tags: splitList(contentForm.tagsText),
            hashtags: splitList(contentForm.hashtagsText),
            status: contentForm.status,
            production_stage: contentForm.production_stage || 'script',
            scheduled_at: localInputToUtcIso(contentForm.scheduled_at),
            drive_folder_id: contentForm.drive_folder_id || null,
            drive_folder_name: contentForm.drive_folder_name || null,
            ...(isCarousel || isFacebook ? { drive_media_ids: slides.map((slide) => slide.id) } : {}),
            ...(contentForm.drive_file_id
                ? {
                    drive_file_id: contentForm.drive_file_id,
                    drive_file_name: contentForm.drive_file_name,
                    drive_file_url: contentForm.drive_file_url,
                    drive_mime_type: contentForm.drive_mime_type,
                }
                : editingId
                ? { drive_file_id: null, drive_file_name: null, drive_file_url: null, drive_mime_type: null }
                : {}),
            ...(contentForm.drive_thumbnail_file_id || editingId ? { drive_thumbnail_file_id: contentForm.drive_thumbnail_file_id || null } : {}),
        };

        if (contentForm.status === 'scheduled' && (contentForm.production_stage || 'script') !== 'ready') {
            setErrorMsg('Only items in the "Ready" production stage can be scheduled.');
            return;
        }

        if (editingId) {
            if (isPublishedIgLocked) {
                setErrorMsg('Published Instagram posts cannot be updated via API.');
                return;
            }
            updateMut.mutate({ id: editingId, payload });
        } else {
            const alsoShareIds = extraAccountIds.filter((aid) => String(aid) !== String(effectiveAccountId));
            createMut.mutate({ payload, alsoShareIds });
        }
    };

    const startEdit = (item) => {
        setEditingId(item.id);
        setFormTab('basics');
        setDrawerOpen(true);
        setContentForm({
            social_account_id: String(item.social_account_id),
            platform: item.platform,
            content_type: item.content_type,
            title: item.title || '',
            target_keyword: item.target_keyword || '',
            hook: item.hook || '',
            description: item.description || '',
            notes: item.notes || '',
            first_comment: item.first_comment || '',
            pin_first_comment: item.pin_first_comment ?? true,
            contains_ai_content: Boolean(item.contains_ai_content),
            is_trial_reel: Boolean(item.is_trial_reel),
            trial_graduation_strategy: item.trial_graduation_strategy || 'SS_PERFORMANCE',
            tagsText: Array.isArray(item.tags) ? item.tags.join(', ') : '',
            hashtagsText: Array.isArray(item.hashtags) ? item.hashtags.join(' ') : '',
            status: item.status || 'draft',
            production_stage: item.production_stage || 'script',
            suggested_production_stage: item.suggested_production_stage || null,
            scheduled_at: toLocalInputValue(item.scheduled_at),
            drive_folder_id: item.drive_folder_id || null,
            drive_folder_name: item.drive_folder_name || null,
            drive_file_id: item.drive_file_id || null,
            drive_file_name: item.drive_file_name || null,
            drive_file_url: item.drive_file_url || null,
            drive_mime_type: item.drive_mime_type || null,
            drive_thumbnail_file_id: item.drive_thumbnail_file_id || null,
            drive_media: item.drive_media || [],
            drive_thumbnail_name: item.drive_thumbnail_meta?.name || (item.drive_thumbnail_file_id ? 'Attached Drive Thumbnail' : null),
            drive_thumbnail_url: item.drive_thumbnail_meta?.thumbnail_url || item.thumbnail_url || null,
            drive_thumbnail_size: item.drive_thumbnail_meta?.size || null,
            drive_thumbnail_mime: item.drive_thumbnail_meta?.mime_type || null,
            drive_thumbnail_web_url: item.drive_thumbnail_meta?.web_view_url || null,
        });
    };

    return (
        <div className="space-y-4">
            {canManage && drawerOpen && (
                <div className="fixed inset-0 z-40 flex justify-end bg-black/40 backdrop-blur-[1px]">
                    <form
                        onSubmit={handleSubmit}
                        className="flex h-full w-full max-w-xl flex-col justify-between overflow-y-auto bg-white p-6 shadow-2xl"
                    >
                        <div className="space-y-4">
                            <div className="flex items-center justify-between gap-2 border-b border-gray-100 pb-3">
                                <div>
                                    <h2 className="text-base font-semibold text-gray-900 flex items-center gap-2">
                                        <span>{editingId ? 'Edit Planned Content' : 'Plan New Content'}</span>
                                        {editingId && (
                                            <span className="rounded-md bg-gray-100 px-2 py-0.5 text-xs font-mono font-semibold text-gray-700">
                                                #{editingId}
                                            </span>
                                        )}
                                    </h2>
                                    <p className="text-xs text-gray-500">Draft, schedule, or link Drive. Ask Claude to write titles and captions.</p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setDrawerOpen(false)}
                                        className="rounded-lg border border-gray-200 px-2.5 py-1.5 text-xs font-medium text-gray-500 hover:bg-gray-50"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>

                            {isPublishedIgLocked && (
                                <div className="rounded-xl border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900">
                                    🔒 This Instagram post is already published. Instagram API does not allow editing live captions, media, or covers, so updating is disabled.
                                </div>
                            )}

                            {errorMsg && (
                                <div className="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                                    {errorMsg}
                                </div>
                            )}

                            {/* Composer Section Tabs */}
                            <div className="grid grid-cols-2 gap-1 rounded-xl border border-gray-200 bg-gray-50 p-1 text-xs font-medium sm:grid-cols-4">
                                <button
                                    type="button"
                                    onClick={() => setFormTab('basics')}
                                    className={`rounded-lg py-1.5 transition ${formTab === 'basics' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900'
                                        }`}
                                >
                                    1. Basics
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setFormTab('seo')}
                                    className={`rounded-lg py-1.5 transition ${formTab === 'seo' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900'
                                        }`}
                                >
                                    2. SEO &amp; Copy
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setFormTab('media')}
                                    className={`rounded-lg py-1.5 transition ${formTab === 'media' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900'
                                        }`}
                                >
                                    3. Media
                                    {(contentForm.drive_file_id || contentForm.drive_folder_id || contentForm.first_comment) && (
                                        <span className="ml-1 inline-block h-1.5 w-1.5 rounded-full bg-indigo-600 align-middle" />
                                    )}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setFormTab('preview')}
                                    className={`rounded-lg py-1.5 transition ${formTab === 'preview' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900'
                                        }`}
                                >
                                    4. Preview
                                </button>
                            </div>

                            {formTab === 'basics' && (
                                <div className="space-y-3">
                                    <div>
                                        <div className="mb-1 flex items-center justify-between">
                                            <label className="text-xs font-medium text-gray-700">Channel</label>
                                            {!editingId && accounts.length > 1 && (
                                                <button
                                                    type="button"
                                                    onClick={() => setShowCrossPost((v) => !v)}
                                                    className="text-[11px] font-medium text-indigo-600 hover:underline"
                                                >
                                                    {showCrossPost
                                                        ? 'Hide cross-post'
                                                        : extraAccountIds.length > 0
                                                            ? `+${extraAccountIds.length} cross-post(s)`
                                                            : '+ Cross-post'}
                                                </button>
                                            )}
                                        </div>
                                        <select
                                            required
                                            value={effectiveAccountId}
                                            onChange={(e) => {
                                                const acc = accounts.find((a) => String(a.id) === e.target.value);
                                                setExtraAccountIds((prev) => prev.filter((id) => String(id) !== e.target.value));
                                                setContentForm({
                                                    ...contentForm,
                                                    social_account_id: e.target.value,
                                                    platform: acc?.platform || contentForm.platform,
                                                    content_type: acc?.platform === 'instagram' ? 'reel' : acc?.platform === 'facebook' ? 'post' : 'video',
                                                });
                                            }}
                                            className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none"
                                        >
                                            {accounts.length === 0 && <option value="">No channels connected</option>}
                                            {accounts.map((a) => (
                                                <option key={a.id} value={a.id}>
                                                    [{a.platform.toUpperCase()}] {a.account_name} ({a.handle})
                                                </option>
                                            ))}
                                        </select>
                                        {!editingId && showCrossPost && accounts.length > 1 && (
                                            <div className="mt-2 space-y-2 rounded-xl border border-gray-200 bg-gray-50 p-2.5">
                                                {brands.length > 0 && (
                                                    <div className="flex flex-wrap gap-1.5">
                                                        {brands.map((b) => (
                                                            <button
                                                                key={b.id}
                                                                type="button"
                                                                onClick={() => {
                                                                    const ids = (b.accounts || [])
                                                                        .map((a) => a.id)
                                                                        .filter((id) => String(id) !== String(effectiveAccountId));
                                                                    setExtraAccountIds((prev) => Array.from(new Set([...prev, ...ids])));
                                                                }}
                                                                className="rounded-lg bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100"
                                                            >
                                                                + Brand: {b.name}
                                                            </button>
                                                        ))}
                                                    </div>
                                                )}
                                                <div className="flex flex-wrap gap-1.5">
                                                    {accounts
                                                        .filter((a) => String(a.id) !== String(effectiveAccountId))
                                                        .map((a) => {
                                                            const checked = extraAccountIds.includes(a.id);
                                                            return (
                                                                <label key={a.id} className="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2 py-1 text-xs">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={checked}
                                                                        onChange={(e) =>
                                                                            setExtraAccountIds((prev) =>
                                                                                e.target.checked ? [...prev, a.id] : prev.filter((id) => id !== a.id)
                                                                            )
                                                                        }
                                                                    />
                                                                    <span className={`rounded px-1 text-[10px] font-semibold uppercase ${platformBadge(a.platform)}`}>
                                                                        {a.platform.slice(0, 2)}
                                                                    </span>
                                                                    <span className="max-w-[120px] truncate">{a.account_name}</span>
                                                                </label>
                                                            );
                                                        })}
                                                </div>
                                            </div>
                                        )}
                                    </div>

                                    {selectedAccount && (
                                        <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-2.5 text-[11px] text-amber-900">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold">
                                                    ⚡ {selectedAccount.platform.toUpperCase()} Strategy
                                                </span>
                                                {activeStrategy && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setContentForm((p) => {
                                                                const footer = (activeStrategy.description_footer || '').trim();
                                                                const desc = (p.description || '').trim();
                                                                const nextDesc =
                                                                    footer && !desc.includes(footer)
                                                                        ? (desc ? `${desc}\n\n${footer}` : footer)
                                                                        : p.description;
                                                                return {
                                                                    ...p,
                                                                    tagsText: p.tagsText || (activeStrategy.default_tags || []).join(', '),
                                                                    hashtagsText: p.hashtagsText || (activeStrategy.default_hashtags || []).join(' '),
                                                                    description: nextDesc,
                                                                    first_comment: p.first_comment || activeStrategy.default_first_comment || '',
                                                                    pin_first_comment: activeStrategy.pin_first_comment ?? p.pin_first_comment,
                                                                };
                                                            })
                                                        }
                                                        className="rounded-md bg-amber-600 px-2 py-0.5 text-[10px] font-semibold text-white hover:bg-amber-700"
                                                    >
                                                        Apply Defaults
                                                    </button>
                                                )}
                                            </div>
                                            <div className="mt-1 text-amber-800">
                                                {activeStrategy ? (
                                                    <>
                                                        <strong>{activeStrategy.goal}</strong> · {activeStrategy.cadence}
                                                        {activeStrategy.best_times?.length > 0 && ` · Best: ${activeStrategy.best_times.join(', ')}`}
                                                    </>
                                                ) : (
                                                    <>Configure this channel’s custom strategy in Channels &amp; Brands → ⚡ Strategy.</>
                                                )}
                                            </div>
                                        </div>
                                    )}

                                    <div>
                                        <div className="mb-1 flex justify-between text-xs">
                                            <label className="font-medium text-gray-700">Title / Headline</label>
                                            <span className={contentForm.title.length >= 35 && contentForm.title.length <= 70 ? 'text-green-600' : 'text-gray-400'}>
                                                {contentForm.title.length} / 35–70 chars
                                            </span>
                                        </div>
                                        <input
                                            required
                                            placeholder="Write a clickable title with your keyword…"
                                            value={contentForm.title}
                                            onChange={(e) => setContentForm({ ...contentForm, title: e.target.value })}
                                            className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none"
                                        />
                                    </div>

                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Format</label>
                                            <select
                                                value={contentForm.content_type}
                                                onChange={(e) => setContentForm({ ...contentForm, content_type: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            >
                                                <option value="video">YouTube Video</option>
                                                <option value="short">YouTube Short</option>
                                                <option value="reel">Instagram Reel</option>
                                                <option value="carousel">IG Carousel</option>
                                                <option value="post">Post</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Stage (Post)</label>
                                            <select
                                                value={contentForm.status}
                                                onChange={(e) => setContentForm({ ...contentForm, status: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            >
                                                <option value="idea">Idea</option>
                                                <option value="competitor_idea">Competitor Idea</option>
                                                <option value="draft">Draft</option>
                                                <option
                                                    value="scheduled"
                                                    disabled={(contentForm.production_stage || 'script') !== 'ready'}
                                                >
                                                    Scheduled {(contentForm.production_stage || 'script') !== 'ready' ? '(Requires Ready)' : ''}
                                                </option>
                                                <option value="published">Published</option>
                                            </select>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Production Stage (Video)</label>
                                            <select
                                                value={contentForm.production_stage || 'script'}
                                                onChange={(e) => setContentForm({ ...contentForm, production_stage: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            >
                                                {PRODUCTION_STAGES.map((ps) => (
                                                    <option key={ps.id} value={ps.id}>
                                                        {ps.label}
                                                    </option>
                                                ))}
                                            </select>
                                            {contentForm.suggested_production_stage &&
                                                contentForm.suggested_production_stage !== (contentForm.production_stage || 'script') && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setContentForm({
                                                                ...contentForm,
                                                                production_stage: contentForm.suggested_production_stage,
                                                            })
                                                        }
                                                        className="mt-1 text-[11px] font-medium text-indigo-600 hover:underline"
                                                    >
                                                        Drive suggests: {prodStageMeta(contentForm.suggested_production_stage).label} (Apply)
                                                    </button>
                                                )}
                                        </div>
                                        <div className="sm:col-span-2">
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Notes (Internal)</label>
                                            <textarea
                                                rows={3}
                                                placeholder="e.g. Part 2 waits for Part 1"
                                                value={contentForm.notes || ''}
                                                onChange={(e) => setContentForm({ ...contentForm, notes: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            />
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Target Keyword</label>
                                            <input
                                                placeholder="e.g. krishna motivation"
                                                value={contentForm.target_keyword}
                                                onChange={(e) => setContentForm({ ...contentForm, target_keyword: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            />
                                        </div>
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Schedule Date</label>
                                            <input
                                                type="datetime-local"
                                                value={contentForm.scheduled_at || ''}
                                                onChange={(e) => setContentForm({ ...contentForm, scheduled_at: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            />
                                        </div>
                                    </div>

                                    <label className="flex cursor-pointer items-start gap-2.5 rounded-xl border border-gray-200 bg-gray-50 p-3 text-xs">
                                        <input
                                            type="checkbox"
                                            checked={Boolean(contentForm.contains_ai_content)}
                                            onChange={(e) => setContentForm({ ...contentForm, contains_ai_content: e.target.checked })}
                                            className="mt-0.5"
                                        />
                                        <div>
                                            <div className="font-semibold text-gray-800">🤖 AI-generated / Altered content label</div>
                                            <div className="text-[11px] text-gray-500">
                                                Applies YouTube’s Altered Content label (also editable live via Sync to YT) and Instagram’s AI Info label on publish.
                                            </div>
                                        </div>
                                    </label>

                                    {selectedPlatform === 'instagram' && ['reel', 'video'].includes(contentForm.content_type) && (
                                        <div className="space-y-2 rounded-xl border border-pink-200 bg-pink-50/50 p-3 text-xs">
                                            <label className="flex cursor-pointer items-start gap-2.5">
                                                <input
                                                    type="checkbox"
                                                    checked={Boolean(contentForm.is_trial_reel)}
                                                    onChange={(e) =>
                                                        setContentForm({
                                                            ...contentForm,
                                                            is_trial_reel: e.target.checked,
                                                            trial_graduation_strategy: contentForm.trial_graduation_strategy || 'SS_PERFORMANCE',
                                                        })
                                                    }
                                                    className="mt-0.5"
                                                />
                                                <div>
                                                    <div className="font-semibold text-gray-800">🧪 Publish as Trial Reel</div>
                                                    <div className="text-[11px] text-gray-500">
                                                        Shown to non-followers first to test hook &amp; retention (requires IG account Trial Reels eligibility).
                                                    </div>
                                                </div>
                                            </label>
                                            {contentForm.is_trial_reel && (
                                                <div className="pl-6">
                                                    <label className="mb-1 block text-[11px] font-medium text-gray-700">
                                                        Graduation Strategy
                                                    </label>
                                                    <select
                                                        value={contentForm.trial_graduation_strategy || 'SS_PERFORMANCE'}
                                                        onChange={(e) =>
                                                            setContentForm({ ...contentForm, trial_graduation_strategy: e.target.value })
                                                        }
                                                        className="w-full rounded-lg border border-pink-200 bg-white px-2.5 py-1.5 text-xs"
                                                    >
                                                        <option value="SS_PERFORMANCE">Auto-graduate by performance (SS_PERFORMANCE)</option>
                                                        <option value="MANUAL">Manual graduation in Instagram app (MANUAL)</option>
                                                    </select>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}

                            {formTab === 'seo' && (
                                <div className="space-y-3">
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-gray-700">Opening Hook (first 3–15 sec)</label>
                                        <input
                                            placeholder="What grabs the viewer immediately?"
                                            value={contentForm.hook}
                                            onChange={(e) => setContentForm({ ...contentForm, hook: e.target.value })}
                                            className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none"
                                        />
                                    </div>

                                    <div>
                                        <div className="mb-1 flex justify-between text-xs">
                                            <label className="font-medium text-gray-700">Description / Caption</label>
                                            <span className={contentForm.description.length >= 120 ? 'text-green-600' : 'text-gray-400'}>
                                                {contentForm.description.length} chars (120+ ideal)
                                            </span>
                                        </div>
                                        <textarea
                                            rows={4}
                                            placeholder="Video description, timestamps, links…"
                                            value={contentForm.description}
                                            onChange={(e) => setContentForm({ ...contentForm, description: e.target.value })}
                                            className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none"
                                        />
                                    </div>

                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Tags (comma-separated)</label>
                                            <input
                                                placeholder="tag1, tag2, tag3"
                                                value={contentForm.tagsText}
                                                onChange={(e) => setContentForm({ ...contentForm, tagsText: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            />
                                        </div>
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-gray-700">Hashtags</label>
                                            <input
                                                placeholder="#shorts #motivation"
                                                value={contentForm.hashtagsText}
                                                onChange={(e) => setContentForm({ ...contentForm, hashtagsText: e.target.value })}
                                                className="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm"
                                            />
                                        </div>
                                    </div>
                                </div>
                            )}

                            {formTab === 'media' && (
                                <div className="space-y-3">
                                    <div className="space-y-2 rounded-xl border border-gray-200 bg-gray-50 p-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <span className="text-xs font-medium text-gray-700">Google Drive</span>
                                            <div className="flex flex-wrap gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() => setDrivePickerMode('folder')}
                                                    className="rounded-lg border border-amber-200 bg-white px-2.5 py-1 text-xs font-medium text-amber-700 hover:bg-amber-50"
                                                >
                                                    📁 {contentForm.drive_folder_id ? 'Change Folder' : 'Link Folder'}
                                                </button>
                                                {!hideSingleMedia && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() => setDrivePickerMode('video')}
                                                            className="rounded-lg border border-indigo-200 bg-white px-2.5 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-50"
                                                        >
                                                            🎬 {contentForm.drive_file_id ? 'Change Video' : 'Select Video'}
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => setDrivePickerMode('image')}
                                                            className="rounded-lg border border-green-200 bg-white px-2.5 py-1 text-xs font-medium text-green-700 hover:bg-green-50"
                                                        >
                                                            🖼️ {contentForm.drive_thumbnail_file_id ? 'Change Thumb' : 'Select Thumb'}
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        </div>

                                        {showSlides && (
                                            <CarouselSlides
                                                isFacebook={isFacebook}
                                                slides={slides}
                                                onChange={(drive_media) => setContentForm((p) => ({ ...p, drive_media }))}
                                                onAdd={() => setDrivePickerMode('slides')}
                                            />
                                        )}

                                        {contentForm.drive_folder_id && (
                                            <div className="flex items-center justify-between rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs text-amber-900">
                                                <span className="truncate">
                                                    📁 {contentForm.drive_folder_name || contentForm.drive_folder_id}
                                                </span>
                                                <div className="ml-2 flex items-center gap-2 flex-shrink-0">
                                                    <a
                                                        href={`https://drive.google.com/drive/folders/${contentForm.drive_folder_id}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="text-amber-800 underline"
                                                    >
                                                        Open ↗
                                                    </a>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setContentForm((p) => ({
                                                                ...p,
                                                                drive_folder_id: null,
                                                                drive_folder_name: null,
                                                            }))
                                                        }
                                                        className="text-amber-700 hover:underline"
                                                    >
                                                        Clear
                                                    </button>
                                                </div>
                                            </div>
                                        )}

                                        {!hideSingleMedia && contentForm.drive_file_name && (
                                            <div className="flex items-center justify-between rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs text-indigo-900">
                                                <span className="truncate">🎬 {contentForm.drive_file_name}</span>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setContentForm((p) => ({
                                                            ...p,
                                                            drive_file_id: null,
                                                            drive_file_name: null,
                                                            drive_file_url: null,
                                                            drive_mime_type: null,
                                                        }))
                                                    }
                                                    className="ml-2 text-indigo-700 hover:underline"
                                                >
                                                    Clear
                                                </button>
                                            </div>
                                        )}

                                        {!hideSingleMedia && (contentForm.drive_thumbnail_name || contentForm.drive_thumbnail_file_id) && (
                                            <div className="space-y-1.5">
                                                <div className="flex items-center justify-between gap-2.5 rounded-lg border border-green-200 bg-green-50 p-2 text-xs text-green-900">
                                                    <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                                        {contentForm.drive_thumbnail_url && (
                                                            <img
                                                                src={contentForm.drive_thumbnail_url}
                                                                alt="Thumbnail preview"
                                                                className="h-12 w-20 flex-shrink-0 rounded border border-green-200 object-cover bg-white"
                                                            />
                                                        )}
                                                        <div className="min-w-0">
                                                            <div className="truncate font-medium">
                                                                🖼️ {contentForm.drive_thumbnail_name || 'Attached Drive Thumbnail'}
                                                            </div>
                                                            <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-green-700">
                                                                {contentForm.drive_thumbnail_mime && (
                                                                    <span className="uppercase">
                                                                        {contentForm.drive_thumbnail_mime.replace('image/', '')}
                                                                    </span>
                                                                )}
                                                                {formatFileBytes(contentForm.drive_thumbnail_size) && (
                                                                    <span>· {formatFileBytes(contentForm.drive_thumbnail_size)}</span>
                                                                )}
                                                                {contentForm.drive_thumbnail_web_url && (
                                                                    <a
                                                                        href={contentForm.drive_thumbnail_web_url}
                                                                        target="_blank"
                                                                        rel="noreferrer"
                                                                        className="underline hover:text-green-900"
                                                                    >
                                                                        Open in Drive ↗
                                                                    </a>
                                                                )}
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setContentForm((p) => ({
                                                                ...p,
                                                                drive_thumbnail_file_id: null,
                                                                drive_thumbnail_name: null,
                                                                drive_thumbnail_url: null,
                                                                drive_thumbnail_size: null,
                                                                drive_thumbnail_mime: null,
                                                                drive_thumbnail_web_url: null,
                                                            }))
                                                        }
                                                        className="flex-shrink-0 text-green-700 hover:underline"
                                                    >
                                                        Clear
                                                    </button>
                                                </div>
                                                {selectedPlatform === 'youtube' && contentForm.drive_thumbnail_size > 2 * 1024 * 1024 && (
                                                    <p className="rounded-lg border border-red-200 bg-red-50 px-2.5 py-1.5 text-[11px] text-red-700">
                                                        ⚠ File exceeds YouTube’s 2 MB custom thumbnail limit ({formatFileBytes(contentForm.drive_thumbnail_size)}). Upload may be rejected.
                                                    </p>
                                                )}
                                                {selectedPlatform === 'youtube' && contentForm.content_type === 'short' && (
                                                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-800">
                                                        Note: YouTube Shorts do not display custom uploaded thumbnails via API (YouTube only uses them for standard long-form videos; Shorts use a video frame).
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="space-y-1.5 rounded-xl border border-gray-200 bg-gray-50 p-3">
                                        <div className="flex items-center justify-between">
                                            <label className="text-xs font-medium text-gray-700">First Comment (Auto-posted)</label>
                                            <label className="flex items-center gap-1.5 text-[11px] text-gray-600">
                                                <input
                                                    type="checkbox"
                                                    checked={contentForm.pin_first_comment ?? true}
                                                    onChange={(e) => setContentForm({ ...contentForm, pin_first_comment: e.target.checked })}
                                                />
                                                Pin intent
                                            </label>
                                        </div>
                                        <textarea
                                            rows={3}
                                            placeholder="Write the first comment to post automatically after publishing…"
                                            value={contentForm.first_comment || ''}
                                            onChange={(e) => setContentForm({ ...contentForm, first_comment: e.target.value })}
                                            className="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none"
                                        />
                                    </div>
                                </div>
                            )}

                            {formTab === 'preview' && (
                                <PlatformPreviewCard form={contentForm} account={selectedAccount} />
                            )}

                        </div>

                        <div className="mt-4 flex gap-2 border-t border-gray-100 pt-4">
                            <button
                                type="submit"
                                disabled={createMut.isPending || updateMut.isPending || isPublishedIgLocked}
                                title={isPublishedIgLocked ? 'Published Instagram posts cannot be updated' : undefined}
                                className="flex-1 rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {editingId
                                    ? updateMut.isPending
                                        ? 'Updating…'
                                        : 'Update Content'
                                    : createMut.isPending
                                        ? 'Saving…'
                                        : 'Save to Planner'}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    setEditingId(null);
                                    setDrawerOpen(false);
                                    setContentForm({ ...emptyContent, social_account_id: effectiveAccountId });
                                }}
                                className="rounded-xl border border-gray-200 px-4 py-2.5 text-sm text-gray-600 hover:bg-gray-50"
                            >
                                Cancel
                            </button>
                        </div>
                    </form>
                </div>
            )}

            <div className="space-y-4">
                {syncStatus && (
                    <div
                        className={`flex items-center justify-between rounded-xl border px-3.5 py-2 text-xs ${syncStatus.type === 'error'
                                ? 'border-red-200 bg-red-50 text-red-700'
                                : 'border-emerald-200 bg-emerald-50 text-emerald-800'
                            }`}
                    >
                        <span>{syncStatus.text}</span>
                        <button type="button" onClick={() => setSyncStatus(null)} className="ml-3 font-semibold opacity-70 hover:opacity-100">
                            ✕
                        </button>
                    </div>
                )}
                <div className="flex flex-wrap items-center justify-between gap-2.5 rounded-2xl border border-gray-200 bg-white p-3.5 shadow-sm">
                    <div className="flex flex-wrap gap-1">
                        {STAGES.map((s) => (
                            <button
                                key={s.id}
                                onClick={() => setStageFilter(s.id)}
                                className={`rounded-lg px-2.5 py-1 text-xs font-medium transition ${stageFilter === s.id
                                    ? 'bg-indigo-600 text-white shadow-sm'
                                    : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                    }`}
                            >
                                {s.label} ({stageCounts[s.id] ?? 0})
                            </button>
                        ))}
                        {failedCount > 0 && (
                            <button
                                type="button"
                                onClick={() => setFailedOnly((v) => !v)}
                                className={`rounded-lg px-2.5 py-1 text-xs font-semibold transition ${failedOnly
                                    ? 'bg-red-600 text-white shadow-sm'
                                    : 'bg-red-50 text-red-700 hover:bg-red-100'
                                    }`}
                            >
                                ⚠ Failed ({failedCount})
                            </button>
                        )}
                        {trialCount > 0 && (
                            <button
                                type="button"
                                onClick={() => setTrialOnly((v) => !v)}
                                className={`rounded-lg px-2.5 py-1 text-xs font-semibold transition ${trialOnly
                                    ? 'bg-pink-600 text-white shadow-sm'
                                    : 'bg-pink-50 text-pink-700 hover:bg-pink-100'
                                    }`}
                            >
                                🧪 Trial Reels ({trialCount})
                            </button>
                        )}
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Search title or keyword…"
                            className="w-44 rounded-lg border border-gray-200 px-3 py-1 text-xs focus:border-indigo-500 focus:outline-none"
                        />
                        <select
                            value={sortBy}
                            onChange={(e) => setSortBy(e.target.value)}
                            aria-label="Sort Content"
                            className="rounded-lg border border-gray-200 bg-white px-2.5 py-1 text-xs font-medium text-gray-700"
                        >
                            <option value="newest">Sort: Newest</option>
                            <option value="most_viewed">Sort: Most Viewed</option>
                            <option value="highest_seo">Sort: Highest SEO</option>
                            <option value="scheduled_soon">Sort: Scheduled Soon</option>
                        </select>
                        {canManage && (
                            <button
                                type="button"
                                onClick={() => {
                                    setEditingId(null);
                                    setFormTab('basics');
                                    setContentForm({ ...emptyContent, social_account_id: effectiveAccountId });
                                    setDrawerOpen(true);
                                }}
                                className="rounded-xl bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700"
                            >
                                + Plan Content
                            </button>
                        )}
                        {canManage && accounts.some((a) => a.platform === 'youtube') && (
                            <button
                                type="button"
                                disabled={importYtMut.isPending}
                                onClick={() => importYtMut.mutate()}
                                className="rounded-lg border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-medium text-red-700 hover:bg-red-100 disabled:opacity-50"
                            >
                                {importYtMut.isPending ? 'Syncing YT…' : '↻ Sync YT Videos'}
                            </button>
                        )}
                        {canManage && accounts.some((a) => a.platform === 'instagram') && (
                            <button
                                type="button"
                                disabled={importIgMut.isPending}
                                onClick={() => importIgMut.mutate()}
                                className="rounded-lg border border-pink-200 bg-pink-50 px-2.5 py-1 text-xs font-medium text-pink-700 hover:bg-pink-100 disabled:opacity-50"
                            >
                                {importIgMut.isPending ? 'Syncing IG…' : '↻ Sync IG Media'}
                            </button>
                        )}
                        {trialComparison && (
                            <div className="w-full rounded-xl border border-pink-100 bg-pink-50/60 px-3.5 py-2 text-xs text-pink-950 flex flex-wrap items-center gap-3">
                                <span className="font-semibold">🧪 Trial Reels vs Regular Reels (Published):</span>
                                <span>
                                    Trial ({trialComparison.trialCount}): <strong>{trialComparison.trialAvgViews.toLocaleString()}</strong> avg views ·{' '}
                                    <strong>{trialComparison.trialAvgLikes.toLocaleString()}</strong> avg likes
                                </span>
                                <span className="text-pink-300">|</span>
                                <span>
                                    Regular ({trialComparison.regularCount}): <strong>{trialComparison.regularAvgViews.toLocaleString()}</strong> avg views ·{' '}
                                    <strong>{trialComparison.regularAvgLikes.toLocaleString()}</strong> avg likes
                                </span>
                            </div>
                        )}
                        <div className="w-full flex flex-wrap items-center gap-1 pt-1 border-t border-gray-100">
                            <span className="mr-1 text-[11px] font-semibold text-gray-400">Video Stage:</span>
                            <button
                                type="button"
                                onClick={() => setProdStageFilter('all')}
                                className={`rounded-lg px-2 py-0.5 text-[11px] font-medium transition ${
                                    prodStageFilter === 'all' ? 'bg-gray-800 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                }`}
                            >
                                All ({prodStageCounts.all})
                            </button>
                            {PRODUCTION_STAGES.map((ps) => (
                                <button
                                    key={ps.id}
                                    type="button"
                                    onClick={() => setProdStageFilter(ps.id)}
                                    className={`rounded-lg px-2 py-0.5 text-[11px] font-medium transition ${
                                        prodStageFilter === ps.id
                                            ? 'bg-indigo-600 text-white shadow-sm'
                                            : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                                    }`}
                                >
                                    {ps.label} ({prodStageCounts[ps.id] ?? 0})
                                </button>
                            ))}
                        </div>
                        <div className="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-0.5 text-xs">
                            <button
                                type="button"
                                onClick={() => setViewMode('list')}
                                className={`rounded-md px-2.5 py-1 font-medium ${viewMode === 'list' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600'}`}
                            >
                                List
                            </button>
                            <button
                                type="button"
                                onClick={() => setViewMode('calendar')}
                                className={`rounded-md px-2.5 py-1 font-medium ${viewMode === 'calendar' ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600'}`}
                            >
                                Calendar
                            </button>
                        </div>
                    </div>
                </div>

                {viewMode === 'calendar' ? (
                    <ContentCalendarView
                        contents={filteredContents}
                        bestTimes={bestTimes}
                        timezone={workspaceTz}
                        canManage={canManage}
                        isRetrying={publishMut.isPending}
                        onSelectItem={(item) => {
                            setViewingId(item.id);
                        }}
                        onRetryItem={(item) =>
                            publishMut.mutate({
                                id: item.id,
                                privacy: item.platform === 'youtube' ? (publishPrivacy[item.id] || 'public') : 'public',
                            })
                        }
                    />
                ) : filteredContents.length === 0 ? (
                    <div className="rounded-xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-500 shadow-sm">
                        No planned content in this stage yet. Use the planner on the left or import a video from the Google Drive tab!
                    </div>
                ) : (
                    <div className="space-y-3">
                        {paginatedContents.map((item) => (
                            <div key={item.id} className="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm transition hover:border-indigo-200">
                                <div className="flex flex-wrap items-start justify-between gap-4">
                                    {(item.thumbnail_url || item.drive_thumbnail_meta?.thumbnail_url) && (
                                        <img
                                            src={item.thumbnail_url || item.drive_thumbnail_meta?.thumbnail_url}
                                            alt=""
                                            className="h-20 w-36 flex-shrink-0 rounded-xl border border-gray-100 object-cover"
                                        />
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="rounded bg-gray-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-gray-600">
                                                #{item.id}
                                            </span>
                                            <span className={`rounded px-2 py-0.5 text-xs font-semibold uppercase ${platformBadge(item.platform)}`}>
                                                {item.platform} · {item.content_type}
                                            </span>
                                            <span className={`rounded px-2 py-0.5 text-[11px] font-medium ${prodStageMeta(item.production_stage || 'script').badge}`}>
                                                {prodStageMeta(item.production_stage || 'script').label}
                                            </span>
                                            {canManage &&
                                                (item.production_stage || 'script') === 'script' &&
                                                item.suggested_production_stage === 'voiceover' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            updateMut.mutate({ id: item.id, payload: { production_stage: 'voiceover' } })
                                                        }
                                                        className="rounded border border-violet-200 bg-violet-50 px-2 py-0.5 text-[11px] font-semibold text-violet-700 hover:bg-violet-100"
                                                    >
                                                        Approve Script → Voiceover
                                                    </button>
                                                )}
                                            {item.contains_ai_content && (
                                                <span className="rounded bg-purple-50 px-2 py-0.5 text-[11px] font-medium text-purple-700">
                                                    🤖 AI Label
                                                </span>
                                            )}
                                            {item.platform === 'instagram' && item.is_trial_reel && (
                                                <span
                                                    className="rounded bg-pink-50 px-2 py-0.5 text-[11px] font-medium text-pink-700"
                                                    title={`Trial Reel graduation: ${item.trial_graduation_strategy || 'SS_PERFORMANCE'}`}
                                                >
                                                    🧪 Trial Reel ({item.trial_graduation_strategy === 'MANUAL' ? 'Manual' : 'Auto'})
                                                </span>
                                            )}
                                            {canManage ? (
                                                <select
                                                    value={item.status}
                                                    onChange={(e) => statusMut.mutate({ id: item.id, status: e.target.value })}
                                                    className="rounded border bg-gray-50 px-2 py-0.5 text-xs font-medium text-gray-700"
                                                >
                                                    <option value="idea">Idea</option>
                                                    <option value="draft">Draft</option>
                                                    <option value="scheduled">Scheduled</option>
                                                    <option value="published">Published</option>
                                                </select>
                                            ) : (
                                                <span className="rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-700">{item.status}</span>
                                            )}
                                            <span className="text-xs text-gray-500">{item.account?.handle}</span>
                                            {item.scheduled_at && (
                                                <span className="rounded bg-blue-50 px-2 py-0.5 text-xs text-blue-700">
                                                    📅 {new Intl.DateTimeFormat(undefined, {
                                                        timeZone: workspaceTz,
                                                        dateStyle: 'medium',
                                                        timeStyle: 'short',
                                                    }).format(new Date(item.scheduled_at))} ({workspaceTz})
                                                </span>
                                            )}
                                        </div>

                                        <h3 className="mt-1.5 text-base font-semibold text-gray-900">
                                            <button
                                                type="button"
                                                onClick={() => setViewingId(item.id)}
                                                className="text-left hover:text-indigo-700 hover:underline"
                                            >
                                                {item.title}
                                            </button>
                                        </h3>
                                        {item.target_keyword && (
                                            <p className="mt-0.5 text-xs text-gray-500">Keyword: {item.target_keyword}</p>
                                        )}
                                        {item.hook && <p className="mt-1 text-xs text-gray-600">Hook: {item.hook}</p>}

                                        {item.drive_file_name && (
                                            <div className="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-indigo-700">
                                                <span>🎬 Drive: {item.drive_file_name}</span>
                                                {item.drive_file_url && (
                                                    <a href={item.drive_file_url} target="_blank" rel="noreferrer" className="hover:underline">
                                                        Open ↗
                                                    </a>
                                                )}
                                            </div>
                                        )}
                                        {item.notes && (
                                            <div className="mt-1.5 whitespace-pre-line rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs text-slate-700">
                                                📌 <span className="font-medium">Notes:</span> {item.notes}
                                            </div>
                                        )}
                                        {item.drive_folder_id && (
                                            <div className="mt-1 text-xs text-amber-700">
                                                📁 Drive Folder:{' '}
                                                <a
                                                    href={`https://drive.google.com/drive/folders/${item.drive_folder_id}`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-medium underline"
                                                >
                                                    {item.drive_folder_name || item.drive_folder_id} ↗
                                                </a>
                                            </div>
                                        )}
                                        {item.status === 'published' && (item.views_count > 0 || item.likes_count > 0 || item.comments_count > 0) && (
                                            <div className="mt-1.5 flex flex-wrap gap-1.5 text-[11px] font-medium text-gray-600">
                                                <span className="rounded bg-gray-100 px-2 py-0.5 tabular-nums">👁️ {(item.views_count || 0).toLocaleString()}</span>
                                                <span className="rounded bg-gray-100 px-2 py-0.5 tabular-nums">👍 {(item.likes_count || 0).toLocaleString()}</span>
                                                <span className="rounded bg-gray-100 px-2 py-0.5 tabular-nums">💬 {(item.comments_count || 0).toLocaleString()}</span>
                                                {item.reposts_count != null && (
                                                    <span title="Reposts" className="rounded bg-gray-100 px-2 py-0.5 tabular-nums">🔁 {item.reposts_count.toLocaleString()}</span>
                                                )}
                                            </div>
                                        )}
                                        {item.youtube_video_id && (
                                            <div className="mt-1 text-xs text-green-700">
                                                ✅ Published on YouTube:{' '}
                                                <a
                                                    href={`https://www.youtube.com/watch?v=${item.youtube_video_id}`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-medium underline"
                                                >
                                                    Watch ↗
                                                </a>
                                            </div>
                                        )}
                                        {item.instagram_media_id && (
                                            <div className="mt-1 text-xs text-pink-700">
                                                ✅ Published on Instagram
                                                {item.published_url && (
                                                    <>
                                                        :{' '}
                                                        <a
                                                            href={item.published_url}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="font-medium underline"
                                                        >
                                                            View ↗
                                                        </a>
                                                    </>
                                                )}
                                            </div>
                                        )}
                                        {item.platform === 'facebook' && item.published_url && (
                                            <div className="mt-1 text-xs text-blue-700">
                                                ✅ Published on Facebook:{' '}
                                                <a
                                                    href={item.published_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-medium underline"
                                                >
                                                    View ↗
                                                </a>
                                            </div>
                                        )}
                                        {isPublishing(item) && (
                                            <div role="status" className="mt-1 rounded bg-blue-50 px-2.5 py-1.5 text-xs text-blue-800">
                                                {item.publish_state === 'queued' ? 'Queued to publish' : `Publishing to ${item.platform}…`}
                                            </div>
                                        )}
                                        {item.publish_state === 'retrying' && (
                                            <div role="status" className="mt-1 rounded bg-amber-50 px-2.5 py-1.5 text-xs text-amber-900">
                                                {item.publish_last_error} Trying again
                                                {item.next_publish_attempt_at &&
                                                    ` at ${new Intl.DateTimeFormat(undefined, { timeZone: workspaceTz, timeStyle: 'short' }).format(new Date(item.next_publish_attempt_at))}`}
                                                . Attempt {item.publish_attempts} of 4 failed.
                                            </div>
                                        )}
                                        {item.publish_state === 'needs_review' && (
                                            <div className="mt-1 flex flex-wrap items-center justify-between gap-2 rounded border border-amber-300 bg-amber-50 px-2.5 py-1.5 text-xs text-amber-900">
                                                <span>
                                                    <strong>This post may already be live.</strong> Check {item.account?.handle || item.platform} before
                                                    publishing again. {item.publish_last_error}
                                                </span>
                                                {canManage && (
                                                    <span className="flex gap-1.5">
                                                        <button
                                                            type="button"
                                                            disabled={resolveMut.isPending}
                                                            onClick={() => resolveMut.mutate({ id: item.id, isLive: true })}
                                                            className="rounded border border-amber-400 bg-white px-2 py-0.5 text-[11px] font-semibold hover:bg-amber-100 disabled:opacity-50"
                                                        >
                                                            It&apos;s live
                                                        </button>
                                                        <button
                                                            type="button"
                                                            disabled={resolveMut.isPending}
                                                            onClick={() => resolveMut.mutate({ id: item.id, isLive: false })}
                                                            className="rounded bg-amber-700 px-2 py-0.5 text-[11px] font-semibold text-white hover:bg-amber-800 disabled:opacity-50"
                                                        >
                                                            Not live, publish again
                                                        </button>
                                                    </span>
                                                )}
                                            </div>
                                        )}
                                        {item.publish_error && item.publish_state !== 'needs_review' && (
                                            <div className="mt-1 flex flex-wrap items-center justify-between gap-2 rounded bg-red-50 px-2.5 py-1.5 text-xs text-red-700">
                                                <span>⚠ Publish failed: {item.publish_error}</span>
                                                {canManage && (
                                                    <button
                                                        type="button"
                                                        disabled={publishMut.isPending}
                                                        onClick={() =>
                                                            publishMut.mutate({
                                                                id: item.id,
                                                                privacy: item.platform === 'youtube' ? (publishPrivacy[item.id] || 'public') : 'public',
                                                            })
                                                        }
                                                        className="rounded bg-red-600 px-2 py-0.5 text-[11px] font-semibold text-white hover:bg-red-700 disabled:opacity-50"
                                                    >
                                                        {publishMut.isPending ? 'Retrying…' : 'Retry Publish'}
                                                    </button>
                                                )}
                                            </div>
                                        )}
                                        {item.first_comment && (
                                            <div className="mt-1.5 rounded-lg bg-gray-50 px-2.5 py-1.5 text-xs text-gray-700">
                                                <span className="font-medium">💬 First Comment:</span> {item.first_comment}
                                                {item.first_comment_id && <span className="ml-2 text-green-700 font-medium">✓ Posted</span>}
                                            </div>
                                        )}
                                        {item.first_comment_error && (
                                            <div className="mt-1 rounded bg-amber-50 px-2 py-1 text-xs text-amber-800">
                                                ⚠ Comment error: {item.first_comment_error}
                                            </div>
                                        )}
                                        {item.status === 'scheduled' && (
                                            <div className="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                                                {Array.isArray(item.pre_publish_issues) && item.pre_publish_issues.length > 0 ? (
                                                    <div className="w-full rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-xs text-amber-900">
                                                        ⚠ Pre-publish check: {item.pre_publish_issues.join(' · ')}
                                                    </div>
                                                ) : item.pre_publish_checked_at ? (
                                                    <span className="rounded bg-green-50 px-2 py-0.5 font-medium text-green-700">
                                                        ✓ Pre-publish ready
                                                    </span>
                                                ) : null}
                                                <button
                                                    type="button"
                                                    onClick={() => preCheckMut.mutate(item.id)}
                                                    disabled={preCheckMut.isPending}
                                                    className="rounded border border-gray-200 bg-white px-2 py-0.5 text-[11px] font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                                >
                                                    {preCheckMut.isPending ? 'Checking…' : 'Check Ready'}
                                                </button>
                                            </div>
                                        )}
                                        {item.drive_thumbnail_file_id && (
                                            <div className="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                                                {item.drive_thumbnail_meta && (
                                                    <span className="rounded bg-gray-100 px-2 py-0.5 text-gray-700">
                                                        🖼️ {item.drive_thumbnail_meta.name}
                                                        {formatFileBytes(item.drive_thumbnail_meta.size)
                                                            ? ` (${formatFileBytes(item.drive_thumbnail_meta.size)})`
                                                            : ''}
                                                    </span>
                                                )}
                                                {item.drive_thumbnail_meta?.web_view_url && (
                                                    <a
                                                        href={item.drive_thumbnail_meta.web_view_url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="text-indigo-600 hover:underline"
                                                    >
                                                        Drive ↗
                                                    </a>
                                                )}
                                                {item.status === 'published' && (
                                                    <>
                                                        {item.thumbnail_status === 'uploaded' && (
                                                            <span className="rounded bg-green-50 px-2 py-0.5 font-medium text-green-700">
                                                                ✓ Thumbnail applied
                                                            </span>
                                                        )}
                                                        {item.thumbnail_status === 'ignored_on_short' && (
                                                            <span
                                                                className="rounded bg-amber-50 px-2 py-0.5 font-medium text-amber-800"
                                                                title="YouTube API accepted the thumbnail, but YouTube Shorts only displays a video frame."
                                                            >
                                                                Sent (Shorts use video frame)
                                                            </span>
                                                        )}
                                                        {item.thumbnail_status === 'failed' && (
                                                            <span className="rounded bg-red-50 px-2 py-0.5 font-medium text-red-700">
                                                                ⚠ Thumbnail failed: {item.thumbnail_error || 'Upload error'}
                                                            </span>
                                                        )}
                                                    </>
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setExpandedSeoId((id) => (id === item.id ? null : item.id))}
                                            title="Click to toggle SEO breakdown"
                                            className={`rounded-full px-2.5 py-1 text-xs font-bold transition ${scoreBadge(item.seo_score)}`}
                                        >
                                            SEO {item.seo_score}/100 {expandedSeoId === item.id ? '▴' : '▾'}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setViewingId(item.id)}
                                            className="rounded-lg border border-gray-200 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                                        >
                                            View
                                        </button>
                                        {canManage && item.drive_file_id && item.platform === 'youtube' && !item.youtube_video_id && canPublish(item) && (
                                            <div className="flex items-center gap-1">
                                                <select
                                                    value={publishPrivacy[item.id] || 'public'}
                                                    onChange={(e) => setPublishPrivacy((p) => ({ ...p, [item.id]: e.target.value }))}
                                                    className="rounded border px-1.5 py-1 text-xs"
                                                >
                                                    <option value="public">Public</option>
                                                    <option value="unlisted">Unlisted</option>
                                                    <option value="private">Private</option>
                                                </select>
                                                <button
                                                    onClick={() =>
                                                        publishMut.mutate({
                                                            id: item.id,
                                                            privacy: publishPrivacy[item.id] || 'public',
                                                        })
                                                    }
                                                    disabled={publishMut.isPending}
                                                    className="rounded-lg bg-red-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-red-700 disabled:opacity-50"
                                                >
                                                    {publishMut.isPending ? 'Uploading…' : 'Publish to YT'}
                                                </button>
                                            </div>
                                        )}
                                        {canManage && (item.content_type === 'carousel' ? item.drive_media?.length >= 2 : item.drive_file_id || item.drive_thumbnail_file_id) && item.platform === 'instagram' && !item.instagram_media_id && canPublish(item) && (
                                            <button
                                                onClick={() => publishMut.mutate({ id: item.id, privacy: 'public' })}
                                                disabled={publishMut.isPending}
                                                className="rounded-lg bg-pink-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-pink-700 disabled:opacity-50"
                                            >
                                                {publishMut.isPending ? 'Publishing…' : 'Publish to IG'}
                                            </button>
                                        )}
                                        {canManage && item.platform === 'facebook' && !item.published_url && canPublish(item) && (
                                            <button
                                                onClick={() => publishMut.mutate({ id: item.id, privacy: 'public' })}
                                                disabled={publishMut.isPending}
                                                className="rounded-lg bg-blue-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-blue-700 disabled:opacity-50"
                                            >
                                                {publishMut.isPending ? 'Publishing…' : 'Publish to FB'}
                                            </button>
                                        )}
                                        {canManage && (
                                            <>
                                                {item.status === 'published' && item.platform === 'youtube' && item.youtube_video_id && (
                                                    <button
                                                        type="button"
                                                        disabled={syncYtMut.isPending}
                                                        onClick={() => syncYtMut.mutate(item.id)}
                                                        className="rounded-lg border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-medium text-red-700 hover:bg-red-100 disabled:opacity-50"
                                                    >
                                                        {syncYtMut.isPending ? 'Syncing…' : '↻ Sync to YT'}
                                                    </button>
                                                )}
                                                {item.status === 'published' && item.platform === 'facebook' && item.published_url && (
                                                    <button
                                                        type="button"
                                                        disabled={syncFbMut.isPending}
                                                        onClick={() => syncFbMut.mutate(item.id)}
                                                        className="rounded-lg border border-blue-200 bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100 disabled:opacity-50"
                                                    >
                                                        {syncFbMut.isPending ? 'Syncing…' : '↻ Sync to FB'}
                                                    </button>
                                                )}
                                                {item.status === 'published' && (
                                                    <button
                                                        onClick={() => {
                                                            setCommentItem(item);
                                                            setCommentText(item.first_comment || '');
                                                            setCommentError('');
                                                        }}
                                                        className="rounded-lg border border-gray-200 px-2.5 py-1 text-xs text-gray-700 hover:bg-gray-50"
                                                    >
                                                        {item.first_comment_id ? 'Edit Comment' : 'Post Comment'}
                                                    </button>
                                                )}
                                                {accounts.length > 1 && (
                                                    <button
                                                        onClick={() => {
                                                            setShareItem(item);
                                                            setShareTargets([]);
                                                            setSharePublishNow(false);
                                                            setShareResult(null);
                                                        }}
                                                        className="rounded-lg border border-indigo-200 px-2.5 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-50"
                                                    >
                                                        ↗ Share
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    disabled={duplicateMut.isPending}
                                                    onClick={() => duplicateMut.mutate(item.id)}
                                                    className="rounded-lg border border-gray-200 px-2.5 py-1 text-xs text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                                >
                                                    Duplicate
                                                </button>
                                                <button
                                                    onClick={() => startEdit(item)}
                                                    className="rounded-lg border px-2.5 py-1 text-xs text-gray-700 hover:bg-gray-50"
                                                >
                                                    Edit
                                                </button>
                                                <button
                                                    onClick={() => deleteMut.mutate(item.id)}
                                                    className="text-xs text-red-600 hover:underline"
                                                >
                                                    Delete
                                                </button>
                                            </>
                                        )}
                                    </div>
                                </div>

                                {expandedSeoId === item.id && Array.isArray(item.seo_breakdown) && item.seo_breakdown.length > 0 && (
                                    <div className="mt-3 flex flex-wrap gap-1.5 border-t border-gray-100 pt-3">
                                        {item.seo_breakdown.map((chk) => (
                                            <span
                                                key={chk.key}
                                                className={`rounded px-2 py-0.5 text-[11px] ${chk.passed ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-600'
                                                    }`}
                                            >
                                                {chk.passed ? '✓' : '○'} {chk.label} ({chk.points}/{chk.max})
                                            </span>
                                        ))}
                                    </div>
                                )}
                            </div>
                        ))}

                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-gray-200 bg-white px-4 py-3 text-xs text-gray-600 shadow-sm">
                            <div className="flex items-center gap-2">
                                <span>
                                    Showing <strong className="text-gray-900">{startIdx + 1}–{endIdx}</strong> of{' '}
                                    <strong className="text-gray-900">{filteredContents.length}</strong>
                                </span>
                                <select
                                    value={pageSize}
                                    onChange={(e) => {
                                        setPageSize(Number(e.target.value));
                                        setPage(1);
                                    }}
                                    className="rounded-lg border border-gray-200 px-2 py-1 text-xs text-gray-700"
                                >
                                    <option value={10}>10 / page</option>
                                    <option value={20}>20 / page</option>
                                    <option value={50}>50 / page</option>
                                </select>
                            </div>
                            <div className="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    disabled={currentPage <= 1}
                                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                                    className="rounded-lg border border-gray-200 px-3 py-1 font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                                >
                                    ← Prev
                                </button>
                                <span className="px-2 font-medium text-gray-800">
                                    Page {currentPage} of {totalPages}
                                </span>
                                <button
                                    type="button"
                                    disabled={currentPage >= totalPages}
                                    onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                                    className="rounded-lg border border-gray-200 px-3 py-1 font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                                >
                                    Next →
                                </button>
                            </div>
                        </div>
                    </div>
                )}
            </div>

            {drivePickerMode && (
                <DriveFilePickerModal
                    mode={drivePickerMode}
                    initialFolderId={drivePickerMode !== 'folder' ? contentForm.drive_folder_id : null}
                    initialFolderName={drivePickerMode !== 'folder' ? contentForm.drive_folder_name : null}
                    selectedIds={slides.map((slide) => slide.id)}
                    photosOnly={isFacebook}
                    onClose={() => setDrivePickerMode(null)}
                    onSelect={(file) => {
                        if (drivePickerMode === 'folder') {
                            setContentForm((p) => ({
                                ...p,
                                drive_folder_id: file.id,
                                drive_folder_name: file.name,
                            }));
                        } else if (drivePickerMode === 'slides') {
                            // Clicking a file again removes it.
                            setContentForm((p) => {
                                const current = p.drive_media || [];
                                if (current.some((slide) => slide.id === file.id)) {
                                    return { ...p, drive_media: current.filter((slide) => slide.id !== file.id) };
                                }
                                if (current.length >= MAX_SLIDES) return p;
                                const { id, name, mime_type, thumbnail_url } = file;
                                return { ...p, drive_media: [...current, { id, name, mime_type, thumbnail_url }] };
                            });
                        } else if (drivePickerMode === 'video') {
                            if (file.is_folder) return;
                            const cleanTitle = file.name.replace(/\.[^.]+$/, '');
                            setContentForm((p) => ({
                                ...p,
                                title: p.title || cleanTitle,
                                drive_file_id: file.id,
                                drive_file_name: file.name,
                                drive_file_url: file.web_view_url,
                                drive_mime_type: file.mime_type,
                            }));
                        } else {
                            if (file.is_folder) return;
                            setContentForm((p) => ({
                                ...p,
                                drive_thumbnail_file_id: file.id,
                                drive_thumbnail_name: file.name,
                                drive_thumbnail_url: file.thumbnail_url || null,
                                drive_thumbnail_size: file.size || null,
                                drive_thumbnail_mime: file.mime_type || null,
                                drive_thumbnail_web_url: file.web_view_url || null,
                            }));
                        }
                    }}
                />
            )}

            {shareItem && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <div className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                        <div className="flex items-start justify-between gap-2">
                            <div>
                                <h3 className="text-base font-semibold text-gray-900">Share to Other Platforms</h3>
                                <p className="mt-0.5 text-xs text-gray-500 line-clamp-1">{shareItem.title}</p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShareItem(null)}
                                className="rounded-lg border px-2.5 py-1 text-xs text-gray-500 hover:bg-gray-50"
                            >
                                Close
                            </button>
                        </div>

                        {brands.length > 0 && (
                            <div className="flex flex-wrap items-center gap-1.5">
                                <span className="text-[11px] text-gray-500">Quick select brand:</span>
                                {brands.map((b) => (
                                    <button
                                        key={b.id}
                                        type="button"
                                        onClick={() => {
                                            const ids = (b.accounts || [])
                                                .map((a) => a.id)
                                                .filter((id) => id !== shareItem.social_account_id);
                                            setShareTargets((prev) => Array.from(new Set([...prev, ...ids])));
                                        }}
                                        className="rounded-md bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100"
                                    >
                                        + {b.name}
                                    </button>
                                ))}
                            </div>
                        )}

                        <div className="max-h-56 space-y-1.5 overflow-y-auto">
                            {accounts
                                .filter((a) => a.id !== shareItem.social_account_id)
                                .map((acc) => {
                                    const checked = shareTargets.includes(acc.id);
                                    return (
                                        <label
                                            key={acc.id}
                                            className={`flex cursor-pointer items-center justify-between rounded-xl border p-2.5 text-xs ${checked ? 'border-indigo-400 bg-indigo-50/50' : 'border-gray-200 hover:bg-gray-50'
                                                }`}
                                        >
                                            <div className="flex items-center gap-2 min-w-0">
                                                <input
                                                    type="checkbox"
                                                    checked={checked}
                                                    onChange={(e) =>
                                                        setShareTargets((prev) =>
                                                            e.target.checked ? [...prev, acc.id] : prev.filter((id) => id !== acc.id)
                                                        )
                                                    }
                                                />
                                                <span className={`rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase ${platformBadge(acc.platform)}`}>
                                                    {acc.platform}
                                                </span>
                                                <span className="truncate font-medium text-gray-900">{acc.account_name}</span>
                                            </div>
                                            <span className="text-gray-400">{acc.handle}</span>
                                        </label>
                                    );
                                })}
                        </div>

                        <div className="space-y-2 rounded-lg border border-gray-100 bg-gray-50 p-3 text-xs">
                            <label className="flex items-center gap-2 font-medium text-gray-700">
                                <input
                                    type="checkbox"
                                    checked={sharePublishNow}
                                    onChange={(e) => setSharePublishNow(e.target.checked)}
                                />
                                Publish immediately to selected channels
                            </label>
                            {sharePublishNow && shareTargets.some((id) => accounts.find((a) => a.id === id)?.platform === 'youtube') && (
                                <div className="flex items-center gap-2 pl-5">
                                    <span className="text-gray-600">YouTube privacy:</span>
                                    <select
                                        value={shareYtPrivacy}
                                        onChange={(e) => setShareYtPrivacy(e.target.value)}
                                        className="rounded border bg-white px-2 py-0.5 text-xs"
                                    >
                                        <option value="private">Private</option>
                                        <option value="unlisted">Unlisted</option>
                                        <option value="public">Public</option>
                                    </select>
                                </div>
                            )}
                        </div>

                        {shareResult && (
                            <div className="space-y-1 rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs">
                                {shareResult.created?.length > 0 && (
                                    <div className="font-medium text-green-700">
                                        ✓ Shared to {shareResult.created.length} channel(s).{sharePublishNow && ' Publishing in the background.'}
                                    </div>
                                )}
                                {shareResult.errors?.map((err, i) => (
                                    <div key={i} className="text-red-600">
                                        ✕ {err}
                                    </div>
                                ))}
                            </div>
                        )}

                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShareItem(null)}
                                className="rounded-lg border px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                disabled={shareTargets.length === 0 || shareMut.isPending}
                                onClick={() =>
                                    shareMut.mutate({
                                        id: shareItem.id,
                                        payload: {
                                            target_account_ids: shareTargets,
                                            publish_now: sharePublishNow,
                                            youtube_privacy: shareYtPrivacy,
                                        },
                                    })
                                }
                                className="rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-medium text-white hover:bg-indigo-700 disabled:opacity-50"
                            >
                                {shareMut.isPending ? 'Sharing…' : `Share (${shareTargets.length})`}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {commentItem && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            commentMut.mutate({
                                id: commentItem.id,
                                payload: { first_comment: commentText },
                            });
                        }}
                        className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4"
                    >
                        <div>
                            <h3 className="text-base font-semibold text-gray-900">
                                {commentItem.first_comment_id ? 'Edit Posted Comment' : 'Post First Comment'}
                            </h3>
                            <p className="mt-0.5 text-xs text-gray-500">
                                {commentItem.platform.toUpperCase()} · {commentItem.title}
                            </p>
                        </div>

                        {commentError && (
                            <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                                {commentError}
                            </div>
                        )}

                        <textarea
                            rows={3}
                            required
                            value={commentText}
                            onChange={(e) => setCommentText(e.target.value)}
                            placeholder="Write your comment…"
                            className="w-full rounded-lg border px-3 py-2 text-sm"
                        />

                        <p className="text-[11px] text-gray-500">
                            Note: YouTube/Facebook/Instagram APIs do not support programmatic pinning — click Pin in the platform app if needed.
                        </p>

                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setCommentItem(null)}
                                className="rounded-lg border px-3 py-1.5 text-xs text-gray-600 hover:bg-gray-50"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={commentMut.isPending}
                                className="rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-medium text-white hover:bg-indigo-700 disabled:opacity-50"
                            >
                                {commentMut.isPending ? 'Saving…' : commentItem.first_comment_id ? 'Update Comment' : 'Post Comment'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {viewingItem && (
                <div className="fixed inset-0 z-50 flex justify-end bg-black/40">
                    <div
                        className="absolute inset-0"
                        onClick={() => setViewingId(null)}
                    />
                    <div className="relative flex h-full w-full max-w-2xl flex-col bg-gray-50 shadow-2xl">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-white px-5 py-3.5">
                            <div className="flex items-center gap-2 min-w-0">
                                <h2 className="truncate text-base font-semibold text-gray-900">
                                    View Planned Content
                                </h2>
                                <span className="rounded bg-gray-100 px-2 py-0.5 font-mono text-xs font-semibold text-gray-600">
                                    #{viewingItem.id}
                                </span>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <Link
                                    to={`/social/contents/${viewingItem.id}`}
                                    onClick={() => setViewingId(null)}
                                    className="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-100"
                                >
                                    Open Full View ↗
                                </Link>
                                {canManage && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            const itemToEdit = viewingItem;
                                            setViewingId(null);
                                            startEdit(itemToEdit);
                                        }}
                                        className="rounded-lg border border-gray-200 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                                    >
                                        Edit
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() => setViewingId(null)}
                                    aria-label="Close view drawer"
                                    className="rounded-lg px-2 py-1 text-sm text-gray-500 hover:bg-gray-100 hover:text-gray-800"
                                >
                                    ✕
                                </button>
                            </div>
                        </div>

                        <div className="flex-1 overflow-y-auto p-5">
                            <ContentViewBody
                                item={viewingItem}
                                workspaceTz={workspaceTz}
                                canManage={canManage}
                                onApproveScript={() =>
                                    updateMut.mutate({
                                        id: viewingItem.id,
                                        payload: { production_stage: 'voiceover' },
                                    })
                                }
                                approvingScript={updateMut.isPending}
                            />
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
