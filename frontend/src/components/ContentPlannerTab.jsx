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
import Icon, { PLATFORM_LABELS, PlatformIcon } from './icons';
import { Badge, EmptyState, FilterPill, IconButton, Notice, Segmented } from './studio';

const STAGES = [
    { id: 'all', label: 'All' },
    { id: 'idea', label: 'Ideas' },
    { id: 'competitor_idea', label: 'Competitor Ideas' },
    { id: 'draft', label: 'Drafts' },
    { id: 'scheduled', label: 'Scheduled' },
    { id: 'published', label: 'Published' },
];

const PRODUCTION_STAGES = ['script', 'voiceover', 'video', 'thumbnail', 'ready', 'hold', 'dropped'].map((id) => ({ id }));

const CONTENT_TYPE_LABELS = { video: 'Video', short: 'Short', reel: 'Reel', carousel: 'Carousel', post: 'Post' };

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

    const renderActions = (item) => (
        <div className="flex flex-wrap items-center gap-1.5">
            {canManage ? (
                <select
                    value={item.status}
                    onChange={(e) => statusMut.mutate({ id: item.id, status: e.target.value })}
                    aria-label="Status"
                    className="control !min-h-[1.875rem] py-0.5"
                >
                    <option value="idea">Idea</option>
                    <option value="draft">Draft</option>
                    <option value="scheduled">Scheduled</option>
                    <option value="published">Published</option>
                </select>
            ) : (
                <Badge className="capitalize">{item.status}</Badge>
            )}
            {canManage && item.drive_file_id && item.platform === 'youtube' && !item.youtube_video_id && canPublish(item) && (
                                            <div className="flex items-center gap-1.5">
                                                <select
                                                    value={publishPrivacy[item.id] || 'public'}
                                                    onChange={(e) => setPublishPrivacy((p) => ({ ...p, [item.id]: e.target.value }))}
                                                    aria-label="YouTube privacy"
                                                    className="control !min-h-[1.875rem] py-0.5"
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
                                                    className="btn btn-sm btn-primary"
                                                >
                                                    {publishMut.isPending ? 'Uploading…' : 'Publish to YouTube'}
                                                </button>
                                            </div>
                                        )}
                                        {canManage && (item.content_type === 'carousel' ? item.drive_media?.length >= 2 : item.drive_file_id || item.drive_thumbnail_file_id) && item.platform === 'instagram' && !item.instagram_media_id && canPublish(item) && (
                                            <button
                                                onClick={() => publishMut.mutate({ id: item.id, privacy: 'public' })}
                                                disabled={publishMut.isPending}
                                                className="btn btn-sm btn-primary"
                                            >
                                                {publishMut.isPending ? 'Publishing…' : 'Publish to Instagram'}
                                            </button>
                                        )}
                                        {canManage && item.platform === 'facebook' && !item.published_url && canPublish(item) && (
                                            <button
                                                onClick={() => publishMut.mutate({ id: item.id, privacy: 'public' })}
                                                disabled={publishMut.isPending}
                                                className="btn btn-sm btn-primary"
                                            >
                                                {publishMut.isPending ? 'Publishing…' : 'Publish to Facebook'}
                                            </button>
                                        )}
            {canManage && (
                <>
                    <button type="button" onClick={() => { setViewingId(null); startEdit(item); }} className="btn btn-sm btn-secondary"><Icon name="edit" />Edit</button>
                    {item.status === 'published' && item.platform === 'youtube' && item.youtube_video_id && (
                        <button type="button" disabled={syncYtMut.isPending} onClick={() => syncYtMut.mutate(item.id)} className="btn btn-sm btn-secondary">
                            <Icon name="refresh" />{syncYtMut.isPending ? 'Syncing…' : 'Sync to YouTube'}
                        </button>
                    )}
                    {item.status === 'published' && item.platform === 'facebook' && item.published_url && (
                        <button type="button" disabled={syncFbMut.isPending} onClick={() => syncFbMut.mutate(item.id)} className="btn btn-sm btn-secondary">
                            <Icon name="refresh" />{syncFbMut.isPending ? 'Syncing…' : 'Sync to Facebook'}
                        </button>
                    )}
                    {item.status === 'published' && (
                        <button
                            type="button"
                            onClick={() => {
                                setCommentItem(item);
                                setCommentText(item.first_comment || '');
                                setCommentError('');
                            }}
                            className="btn btn-sm btn-secondary"
                        >
                            <Icon name="comment" />{item.first_comment_id ? 'Edit comment' : 'Post comment'}
                        </button>
                    )}
                    {accounts.length > 1 && (
                        <button
                            type="button"
                            onClick={() => {
                                setShareItem(item);
                                setShareTargets([]);
                                setSharePublishNow(false);
                                setShareResult(null);
                            }}
                            className="btn btn-sm btn-secondary"
                        >
                            <Icon name="share" />Share
                        </button>
                    )}
                    <button type="button" disabled={duplicateMut.isPending} onClick={() => duplicateMut.mutate(item.id)} className="btn btn-sm btn-secondary">
                        <Icon name="copy" />Duplicate
                    </button>
                </>
            )}
            <Link to={`/social/contents/${item.id}`} onClick={() => setViewingId(null)} className="btn btn-sm btn-ghost"><Icon name="external" />Full page</Link>
            {canManage && <IconButton icon="trash" danger label="Delete" className="ml-auto" onClick={() => deleteMut.mutate(item.id)} />}
        </div>
    );

    const renderDetails = (item) => (
        <div className="space-y-5">
            {renderActions(item)}
            <div className="space-y-2 empty:hidden">
                                    {isPublishing(item) && (
                                        <Notice tone="info" role="status">
                                            {item.publish_state === 'queued' ? 'Queued to publish' : `Publishing to ${PLATFORM_LABELS[item.platform] || item.platform}…`}
                                        </Notice>
                                    )}
                                    {item.publish_state === 'retrying' && (
                                        <Notice tone="warning" role="status">
                                            {item.publish_last_error} Trying again
                                            {item.next_publish_attempt_at &&
                                                ` at ${new Intl.DateTimeFormat(undefined, { timeZone: workspaceTz, timeStyle: 'short' }).format(new Date(item.next_publish_attempt_at))}`}
                                            . Attempt {item.publish_attempts} of 4 failed.
                                        </Notice>
                                    )}
                                    {item.publish_state === 'needs_review' && (
                                        <Notice
                                            tone="warning"
                                            actions={canManage && (
                                                <>
                                                    <button
                                                        type="button"
                                                        disabled={resolveMut.isPending}
                                                        onClick={() => resolveMut.mutate({ id: item.id, isLive: true })}
                                                        className="btn btn-sm btn-secondary"
                                                    >
                                                        It&apos;s live
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={resolveMut.isPending}
                                                        onClick={() => resolveMut.mutate({ id: item.id, isLive: false })}
                                                        className="btn btn-sm btn-secondary"
                                                    >
                                                        Not live, publish again
                                                    </button>
                                                </>
                                            )}
                                        >
                                            <strong>This post may already be live.</strong> Check {item.account?.handle || item.platform} before
                                            publishing again. {item.publish_last_error}
                                        </Notice>
                                    )}
                                    {item.publish_error && item.publish_state !== 'needs_review' && (
                                        <Notice
                                            tone="danger"
                                            actions={canManage && (
                                                <button
                                                    type="button"
                                                    disabled={publishMut.isPending}
                                                    onClick={() =>
                                                        publishMut.mutate({
                                                            id: item.id,
                                                            privacy: item.platform === 'youtube' ? (publishPrivacy[item.id] || 'public') : 'public',
                                                        })
                                                    }
                                                    className="btn btn-sm btn-danger-solid"
                                                >
                                                    {publishMut.isPending ? 'Retrying…' : 'Retry publish'}
                                                </button>
                                            )}
                                        >
                                            <strong>Publish failed.</strong> {item.publish_error}
                                        </Notice>
                                    )}
                                    {item.first_comment_error && <Notice tone="warning">Comment error: {item.first_comment_error}</Notice>}
                                    {item.status === 'scheduled' && (
                                        <div className="flex flex-wrap items-center gap-2 text-xs">
                                            {Array.isArray(item.pre_publish_issues) && item.pre_publish_issues.length > 0 ? (
                                                <Notice tone="warning" className="w-full">Pre-publish check: {item.pre_publish_issues.join(' · ')}</Notice>
                                            ) : item.pre_publish_checked_at ? (
                                                <Badge tone="success" icon="check">Ready to publish</Badge>
                                            ) : null}
                                            <button
                                                type="button"
                                                onClick={() => preCheckMut.mutate(item.id)}
                                                disabled={preCheckMut.isPending}
                                                className="link disabled:opacity-50"
                                            >
                                                {preCheckMut.isPending ? 'Checking…' : 'Check it is ready to publish'}
                                            </button>
                                        </div>
                                    )}
            </div>
            <ContentViewBody item={item} workspaceTz={workspaceTz} canManage={canManage} hideAlerts />
        </div>
    );

    // On wide screens the list always has a post open beside it.
    const paneItem = viewingItem || paginatedContents[0] || null;

    return (
        <div>
            {canManage && drawerOpen && (
                <div className="fixed inset-0 z-40 flex justify-end bg-gray-900/45">
                    <form
                        onSubmit={handleSubmit}
                        className="flex h-full w-full max-w-xl flex-col bg-white shadow-2xl"
                    >
                        <div className="flex-1 space-y-4 overflow-y-auto px-6 py-5">
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <h2 className="flex items-center gap-2 text-lg font-semibold text-gray-900">
                                        <span>{editingId ? 'Edit content' : 'Plan content'}</span>
                                        {editingId && (
                                            <span className="text-sm font-normal text-gray-500">#{editingId}</span>
                                        )}
                                    </h2>
                                    <p className="text-xs text-gray-500">Draft, schedule, or link Drive. Ask Claude to write titles and captions.</p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setDrawerOpen(false)}
                                        aria-label="Close"
                                        className="btn btn-icon btn-ghost"
                                    >
                                        <Icon name="close" />
                                    </button>
                                </div>
                            </div>

                            {isPublishedIgLocked && (
                                <Notice tone="warning" icon="lock">This Instagram post is already published. Instagram API does not allow editing live captions, media, or covers, so updating is disabled.</Notice>
                            )}

                            {errorMsg && (
                                <Notice tone="danger">{errorMsg}</Notice>
                            )}

                            {/* Composer Section Tabs */}
                            <div className="flex gap-5 border-b border-gray-200">
                                {[
                                    ['basics', 'Basics'],
                                    ['seo', 'SEO & copy'],
                                    ['media', 'Media'],
                                    ['preview', 'Preview'],
                                ].map(([id, label]) => (
                                    <button
                                        key={id}
                                        type="button"
                                        onClick={() => setFormTab(id)}
                                        aria-current={formTab === id ? 'step' : undefined}
                                        className={`-mb-px flex min-h-10 items-center gap-1.5 border-b-2 text-sm font-medium transition ${formTab === id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-600 hover:text-gray-900'}`}
                                    >
                                        {label}
                                        {id === 'media' && (contentForm.drive_file_id || contentForm.drive_folder_id || contentForm.first_comment) && (
                                            <span className="h-1.5 w-1.5 rounded-full bg-indigo-600" title="Has media" />
                                        )}
                                    </button>
                                ))}
                            </div>

                            {formTab === 'basics' && (
                                <div className="space-y-3">
                                    <div>
                                        <div className="mb-1 flex items-center justify-between">
                                            <label className="field-label !mb-0">Channel</label>
                                            {!editingId && accounts.length > 1 && (
                                                <button
                                                    type="button"
                                                    onClick={() => setShowCrossPost((v) => !v)}
                                                    className="text-xs font-medium text-indigo-600 hover:underline"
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
                                            className="control w-full"
                                        >
                                            {accounts.length === 0 && <option value="">No channels connected</option>}
                                            {accounts.map((a) => (
                                                <option key={a.id} value={a.id}>
                                                    {PLATFORM_LABELS[a.platform] || a.platform}: {a.account_name} ({a.handle})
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
                                                                className="btn btn-sm btn-secondary"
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
                                                                    <PlatformIcon platform={a.platform} />
                                                                    <span className="max-w-[120px] truncate">{a.account_name}</span>
                                                                </label>
                                                            );
                                                        })}
                                                </div>
                                            </div>
                                        )}
                                    </div>

                                    {selectedAccount && (
                                        <div className="rounded-lg bg-gray-100 px-3 py-2.5 text-xs text-gray-600">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-semibold text-gray-900">
                                                    {PLATFORM_LABELS[selectedAccount.platform] || selectedAccount.platform} strategy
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
                                                        className="btn btn-sm btn-secondary"
                                                    >
                                                        Apply defaults
                                                    </button>
                                                )}
                                            </div>
                                            <div className="mt-1">
                                                {activeStrategy ? (
                                                    <>
                                                        <span className="text-gray-800">{activeStrategy.goal}</span> · {activeStrategy.cadence}
                                                        {activeStrategy.best_times?.length > 0 && ` · Best: ${activeStrategy.best_times.join(', ')}`}
                                                    </>
                                                ) : (
                                                    <>Configure this channel’s custom strategy in Channels, under Strategy.</>
                                                )}
                                            </div>
                                        </div>
                                    )}

                                    <div>
                                        <div className="mb-1 flex justify-between text-xs">
                                            <label className="field-label !mb-0">Title</label>
                                            <span className={contentForm.title.length >= 35 && contentForm.title.length <= 70 ? 'text-green-700' : 'text-gray-500'}>
                                                {contentForm.title.length} / 35–70 chars
                                            </span>
                                        </div>
                                        <input
                                            required
                                            placeholder="Write a clickable title with your keyword…"
                                            value={contentForm.title}
                                            onChange={(e) => setContentForm({ ...contentForm, title: e.target.value })}
                                            className="control w-full"
                                        />
                                    </div>

                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="field-label">Format</label>
                                            <select
                                                value={contentForm.content_type}
                                                onChange={(e) => setContentForm({ ...contentForm, content_type: e.target.value })}
                                                className="control w-full"
                                            >
                                                <option value="video">YouTube Video</option>
                                                <option value="short">YouTube Short</option>
                                                <option value="reel">Instagram Reel</option>
                                                <option value="carousel">IG Carousel</option>
                                                <option value="post">Post</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label className="field-label">Status</label>
                                            <select
                                                value={contentForm.status}
                                                onChange={(e) => setContentForm({ ...contentForm, status: e.target.value })}
                                                className="control w-full"
                                            >
                                                <option value="idea">Idea</option>
                                                <option value="competitor_idea">Competitor Idea</option>
                                                <option value="draft">Draft</option>
                                                <option value="scheduled">Scheduled</option>
                                                <option value="published">Published</option>
                                            </select>
                                        </div>
                                    </div>

                                    <div>
                                        <label className="field-label">Internal notes</label>
                                        <textarea
                                            rows={3}
                                            placeholder="e.g. Part 2 waits for Part 1"
                                            value={contentForm.notes || ''}
                                            onChange={(e) => setContentForm({ ...contentForm, notes: e.target.value })}
                                            className="control w-full"
                                        />
                                    </div>

                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="field-label">Target keyword</label>
                                            <input
                                                placeholder="e.g. krishna motivation"
                                                value={contentForm.target_keyword}
                                                onChange={(e) => setContentForm({ ...contentForm, target_keyword: e.target.value })}
                                                className="control w-full"
                                            />
                                        </div>
                                        <div>
                                            <label className="field-label">Schedule date</label>
                                            <input
                                                type="datetime-local"
                                                value={contentForm.scheduled_at || ''}
                                                onChange={(e) => setContentForm({ ...contentForm, scheduled_at: e.target.value })}
                                                className="control w-full"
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
                                            <div className="font-semibold text-gray-800">AI-generated or altered content</div>
                                            <div className="text-xs text-gray-500">
                                                Applies YouTube’s Altered Content label (also editable live via Sync to YT) and Instagram’s AI Info label on publish.
                                            </div>
                                        </div>
                                    </label>

                                    {selectedPlatform === 'instagram' && ['reel', 'video'].includes(contentForm.content_type) && (
                                        <div className="space-y-2 rounded-xl border border-gray-200 bg-gray-100 p-3 text-xs">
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
                                                    <div className="font-semibold text-gray-800">Publish as a trial reel</div>
                                                    <div className="text-xs text-gray-500">
                                                        Shown to non-followers first to test hook &amp; retention (requires IG account Trial Reels eligibility).
                                                    </div>
                                                </div>
                                            </label>
                                            {contentForm.is_trial_reel && (
                                                <div className="pl-6">
                                                    <label className="field-label">
                                                        Graduation strategy
                                                    </label>
                                                    <select
                                                        value={contentForm.trial_graduation_strategy || 'SS_PERFORMANCE'}
                                                        onChange={(e) =>
                                                            setContentForm({ ...contentForm, trial_graduation_strategy: e.target.value })
                                                        }
                                                        className="control w-full"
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
                                        <label className="field-label">Opening hook (first 3–15 sec)</label>
                                        <input
                                            placeholder="What grabs the viewer immediately?"
                                            value={contentForm.hook}
                                            onChange={(e) => setContentForm({ ...contentForm, hook: e.target.value })}
                                            className="control w-full"
                                        />
                                    </div>

                                    <div>
                                        <div className="mb-1 flex justify-between text-xs">
                                            <label className="field-label !mb-0">Description or caption</label>
                                            <span className={contentForm.description.length >= 120 ? 'text-green-700' : 'text-gray-500'}>
                                                {contentForm.description.length} chars (120+ ideal)
                                            </span>
                                        </div>
                                        <textarea
                                            rows={4}
                                            placeholder="Video description, timestamps, links…"
                                            value={contentForm.description}
                                            onChange={(e) => setContentForm({ ...contentForm, description: e.target.value })}
                                            className="control w-full"
                                        />
                                    </div>

                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="field-label">Tags (comma-separated)</label>
                                            <input
                                                placeholder="tag1, tag2, tag3"
                                                value={contentForm.tagsText}
                                                onChange={(e) => setContentForm({ ...contentForm, tagsText: e.target.value })}
                                                className="control w-full"
                                            />
                                        </div>
                                        <div>
                                            <label className="field-label">Hashtags</label>
                                            <input
                                                placeholder="#shorts #motivation"
                                                value={contentForm.hashtagsText}
                                                onChange={(e) => setContentForm({ ...contentForm, hashtagsText: e.target.value })}
                                                className="control w-full"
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
                                                    className="btn btn-sm btn-secondary"
                                                >
                                                    <Icon name="folder" />{contentForm.drive_folder_id ? 'Change folder' : 'Link folder'}
                                                </button>
                                                {!hideSingleMedia && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() => setDrivePickerMode('video')}
                                                            className="btn btn-sm btn-secondary"
                                                        >
                                                            <Icon name="film" />{contentForm.drive_file_id ? 'Change video' : 'Select video'}
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => setDrivePickerMode('image')}
                                                            className="btn btn-sm btn-secondary"
                                                        >
                                                            <Icon name="image" />{contentForm.drive_thumbnail_file_id ? 'Change thumbnail' : 'Select thumbnail'}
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
                                            <div className="flex items-center justify-between rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-800">
                                                <span className="flex min-w-0 items-center gap-2"><Icon name="folder" className="h-4 w-4 text-gray-500" /><span className="truncate">{contentForm.drive_folder_name || contentForm.drive_folder_id}</span></span>
                                                <div className="ml-2 flex items-center gap-2 shrink-0">
                                                    <a
                                                        href={`https://drive.google.com/drive/folders/${contentForm.drive_folder_id}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="text-indigo-700 underline"
                                                    >
                                                                    Open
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
                                                        className="text-indigo-700 hover:underline"
                                                    >
                                                        Clear
                                                    </button>
                                                </div>
                                            </div>
                                        )}

                                        {!hideSingleMedia && contentForm.drive_file_name && (
                                            <div className="flex items-center justify-between rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-800">
                                                <span className="flex min-w-0 items-center gap-2"><Icon name="film" className="h-4 w-4 text-gray-500" /><span className="truncate">{contentForm.drive_file_name}</span></span>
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
                                                <div className="flex items-center justify-between gap-2.5 rounded-lg border border-gray-200 bg-white p-2 text-xs text-gray-800">
                                                    <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                                        {contentForm.drive_thumbnail_url && (
                                                            <img
                                                                src={contentForm.drive_thumbnail_url}
                                                                alt="Thumbnail preview"
                                                                className="h-12 w-20 shrink-0 rounded border border-gray-200 object-cover bg-white"
                                                            />
                                                        )}
                                                        <div className="min-w-0">
                                                            <div className="truncate font-medium">
                                                                {contentForm.drive_thumbnail_name || 'Attached Drive Thumbnail'}
                                                            </div>
                                                            <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-gray-500">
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
                                                                        Open in Drive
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
                                                        className="shrink-0 text-indigo-700 hover:underline"
                                                    >
                                                        Clear
                                                    </button>
                                                </div>
                                                {selectedPlatform === 'youtube' && contentForm.drive_thumbnail_size > 2 * 1024 * 1024 && (
                                                    <p className="rounded-lg border border-red-200 bg-red-50 px-2.5 py-1.5 text-xs text-red-700">
                                                        File exceeds YouTube’s 2 MB custom thumbnail limit ({formatFileBytes(contentForm.drive_thumbnail_size)}). Upload may be rejected.
                                                    </p>
                                                )}
                                                {selectedPlatform === 'youtube' && contentForm.content_type === 'short' && (
                                                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-xs text-amber-800">
                                                        Note: YouTube Shorts do not display custom uploaded thumbnails via API (YouTube only uses them for standard long-form videos; Shorts use a video frame).
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="space-y-1.5 rounded-xl border border-gray-200 bg-gray-50 p-3">
                                        <div className="flex items-center justify-between">
                                            <label className="field-label !mb-0">First comment (posted automatically)</label>
                                            <label className="flex items-center gap-1.5 text-xs text-gray-600">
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
                                            className="w-full card px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none"
                                        />
                                    </div>
                                </div>
                            )}

                            {formTab === 'preview' && (
                                <PlatformPreviewCard form={contentForm} account={selectedAccount} />
                            )}

                        </div>

                        <div className="flex gap-2 border-t border-gray-200 px-6 py-4">
                            <button
                                type="submit"
                                disabled={createMut.isPending || updateMut.isPending || isPublishedIgLocked}
                                title={isPublishedIgLocked ? 'Published Instagram posts cannot be updated' : undefined}
                                className="btn btn-primary flex-1"
                            >
                                {editingId
                                    ? updateMut.isPending
                                        ? 'Updating…'
                                        : 'Save changes'
                                    : createMut.isPending
                                        ? 'Saving…'
                                        : 'Save to planner'}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    setEditingId(null);
                                    setDrawerOpen(false);
                                    setContentForm({ ...emptyContent, social_account_id: effectiveAccountId });
                                }}
                                className="btn btn-secondary"
                            >
                                Cancel
                            </button>
                        </div>
                    </form>
                </div>
            )}

            <div>
                <div className="space-y-3 border-b border-gray-200 bg-white px-4 py-3">
                {syncStatus && (
                    <Notice tone={syncStatus.type === 'error' ? 'danger' : 'success'} onDismiss={() => setSyncStatus(null)}>{syncStatus.text}</Notice>
                )}
                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative min-w-52 flex-1 sm:max-w-xs">
                        <Icon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            aria-label="Search title or keyword"
                            placeholder="Search title or keyword…"
                            className="control w-full pl-9"
                        />
                    </div>
                    <select
                        value={sortBy}
                        onChange={(e) => setSortBy(e.target.value)}
                        aria-label="Sort Content"
                        className="control"
                    >
                        <option value="newest">Newest first</option>
                        <option value="most_viewed">Most viewed</option>
                        <option value="highest_seo">Highest SEO</option>
                        <option value="scheduled_soon">Scheduled soon</option>
                    </select>
                    <Segmented
                        label="View"
                        value={viewMode}
                        onChange={setViewMode}
                        options={[
                            { id: 'list', label: 'List', icon: 'list' },
                            { id: 'calendar', label: 'Calendar', icon: 'calendar' },
                        ]}
                    />
                    <div className="ml-auto flex flex-wrap items-center gap-2">
                        {canManage && accounts.some((a) => a.platform === 'youtube') && (
                            <button
                                type="button"
                                disabled={importYtMut.isPending}
                                onClick={() => importYtMut.mutate()}
                                title="Import and update videos from YouTube"
                                className="btn btn-secondary"
                            >
                                <PlatformIcon platform="youtube" decorative />
                                {importYtMut.isPending ? 'Syncing…' : 'Sync videos'}
                            </button>
                        )}
                        {canManage && accounts.some((a) => a.platform === 'instagram') && (
                            <button
                                type="button"
                                disabled={importIgMut.isPending}
                                onClick={() => importIgMut.mutate()}
                                title="Import and update media from Instagram"
                                className="btn btn-secondary"
                            >
                                <PlatformIcon platform="instagram" decorative />
                                {importIgMut.isPending ? 'Syncing…' : 'Sync media'}
                            </button>
                        )}
                        {canManage && (
                            <button
                                type="button"
                                onClick={() => {
                                    setEditingId(null);
                                    setFormTab('basics');
                                    setContentForm({ ...emptyContent, social_account_id: effectiveAccountId });
                                    setDrawerOpen(true);
                                }}
                                className="btn btn-primary"
                            >
                                <Icon name="plus" />Plan content
                            </button>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-1">
                    {STAGES.map((s) => (
                        <FilterPill key={s.id} active={stageFilter === s.id} onClick={() => setStageFilter(s.id)} count={stageCounts[s.id] ?? 0}>
                            {s.label}
                        </FilterPill>
                    ))}
                    {(failedCount > 0 || trialCount > 0) && <span className="mx-1.5 h-5 w-px bg-gray-300" />}
                    {failedCount > 0 && (
                        <FilterPill active={failedOnly} onClick={() => setFailedOnly((v) => !v)} count={failedCount} tone="danger" icon="alert">
                            Failed
                        </FilterPill>
                    )}
                    {trialCount > 0 && (
                        <FilterPill active={trialOnly} onClick={() => setTrialOnly((v) => !v)} count={trialCount} icon="flask">
                            Trial reels
                        </FilterPill>
                    )}
                </div>

                {trialComparison && (
                    <p className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-600">
                        <span className="font-medium text-gray-800">Published reels, average</span>
                        <span>
                            Trial ({trialComparison.trialCount}): <strong className="text-gray-900">{trialComparison.trialAvgViews.toLocaleString()}</strong> views,{' '}
                            <strong className="text-gray-900">{trialComparison.trialAvgLikes.toLocaleString()}</strong> likes
                        </span>
                        <span>
                            Regular ({trialComparison.regularCount}): <strong className="text-gray-900">{trialComparison.regularAvgViews.toLocaleString()}</strong> views,{' '}
                            <strong className="text-gray-900">{trialComparison.regularAvgLikes.toLocaleString()}</strong> likes
                        </span>
                    </p>
                )}

                </div>

                {viewMode === 'calendar' ? (
                    <div className="p-4"><ContentCalendarView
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
                    /></div>
                ) : filteredContents.length === 0 ? (
                    <div className="p-4"><EmptyState icon="calendar" title="No planned content here yet">
                        Use Plan content to add a post, or import a video from the Google Drive tab.
                    </EmptyState></div>
                ) : (
                    <div className="xl:flex">
                        <div className="xl:sticky xl:top-14 xl:flex xl:h-[calc(100vh-3.5rem)] xl:w-[420px] xl:shrink-0 xl:flex-col xl:border-r xl:border-gray-200">
                            <ul className="divide-y divide-gray-200 bg-white xl:min-h-0 xl:flex-1 xl:overflow-y-auto">
                                {paginatedContents.map((item) => {
                                    const selected = paneItem?.id === item.id;
                                    const when = item.scheduled_at || item.published_at;
                                    return (
                                        <li key={item.id}>
                                            <button
                                                type="button"
                                                onClick={() => setViewingId(item.id)}
                                                aria-current={selected || undefined}
                                                className={`flex w-full items-start gap-3 px-4 py-3 text-left transition hover:bg-gray-50 ${selected ? 'xl:bg-indigo-50 xl:shadow-[inset_3px_0_0_#2450c8]' : ''}`}
                                            >
                                                <span className="flex h-14 w-14 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-gray-100 text-gray-500">
                                                    {(item.thumbnail_url || item.drive_thumbnail_meta?.thumbnail_url)
                                                        ? <img src={item.thumbnail_url || item.drive_thumbnail_meta?.thumbnail_url} alt="" className="h-full w-full object-cover" />
                                                        : <Icon name={['post', 'carousel'].includes(item.content_type) ? 'image' : 'film'} className="h-5 w-5" />}
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="line-clamp-2 text-sm font-medium leading-snug text-gray-900">{item.title}</span>
                                                    <span className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-gray-500">
                                                        <PlatformIcon platform={item.platform} className="h-3.5 w-3.5" />
                                                        <span>{CONTENT_TYPE_LABELS[item.content_type] || item.content_type}</span>
                                                        {when && (
                                                            <span>
                                                                {new Intl.DateTimeFormat(undefined, { timeZone: workspaceTz, day: 'numeric', month: 'short', ...(item.scheduled_at ? { hour: '2-digit', minute: '2-digit' } : {}) }).format(new Date(when))}
                                                            </span>
                                                        )}
                                                        {item.status === 'published' && item.views_count > 0 && <span className="tabular-nums">{item.views_count.toLocaleString()} views</span>}
                                                    </span>
                                                    {item.publish_error && item.publish_state !== 'needs_review' && <span className="mt-1 flex items-center gap-1 text-xs font-medium text-red-700"><Icon name="alert" className="h-3.5 w-3.5" />Publish failed</span>}
                                                    {item.publish_state === 'needs_review' && <span className="mt-1 flex items-center gap-1 text-xs font-medium text-amber-800"><Icon name="alert" className="h-3.5 w-3.5" />Needs your check</span>}
                                                    {isPublishing(item) && <span className="mt-1 flex items-center gap-1 text-xs font-medium text-indigo-700"><Icon name="clock" className="h-3.5 w-3.5" />Publishing…</span>}
                                                    {item.publish_state === 'retrying' && <span className="mt-1 flex items-center gap-1 text-xs font-medium text-amber-800"><Icon name="clock" className="h-3.5 w-3.5" />Retrying</span>}
                                                </span>
                                                <span className="flex shrink-0 flex-col items-end gap-1.5">
                                                    <Badge tone={{ published: 'success', scheduled: 'accent' }[item.status]}>{STAGES.find((s) => s.id === item.status)?.label.replace(/s$/, '') || item.status}</Badge>
                                                    <span className="inline-flex items-center gap-1 text-xs tabular-nums text-gray-500" title="SEO score">
                                                        <span className={`h-1.5 w-1.5 rounded-full ${item.seo_score >= 80 ? 'bg-green-500' : item.seo_score >= 50 ? 'bg-amber-500' : 'bg-red-500'}`} />SEO {item.seo_score}
                                                    </span>
                                                </span>
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
<div className="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 bg-white px-4 py-2.5 text-xs text-gray-600">
                            <div className="flex items-center gap-3">
                                <span className="tabular-nums">
                                    <strong className="text-gray-900">{startIdx + 1}–{endIdx}</strong> of{' '}
                                    <strong className="text-gray-900">{filteredContents.length}</strong>
                                </span>
                                <select
                                    value={pageSize}
                                    onChange={(e) => {
                                        setPageSize(Number(e.target.value));
                                        setPage(1);
                                    }}
                                    aria-label="Posts per page"
                                    className="control !min-h-[1.875rem] py-0.5"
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
                                    className="btn btn-sm btn-secondary"
                                >
                                    <Icon name="chevronLeft"  /><span className="sr-only">Previous</span>
                                </button>
                                <span className="px-1 tabular-nums">
                                    {currentPage} / {totalPages}
                                </span>
                                <button
                                    type="button"
                                    disabled={currentPage >= totalPages}
                                    onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                                    className="btn btn-sm btn-secondary"
                                >
                                    <span className="sr-only">Next</span><Icon name="chevronRight" />
                                </button>
                            </div>
                        </div>
                        </div>
                        {paneItem && (
                            <section aria-label="Selected post" className="hidden min-w-0 flex-1 bg-white px-7 py-5 xl:block">
                                <div className="mx-auto max-w-3xl">{renderDetails(paneItem)}</div>
                            </section>
                        )}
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
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/45 p-4">
                    <div className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
                        <div className="flex items-start justify-between gap-2">
                            <div>
                                <h3 className="text-base font-semibold text-gray-900">Share to other channels</h3>
                                <p className="mt-0.5 text-xs text-gray-500 line-clamp-1">{shareItem.title}</p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShareItem(null)}
                                aria-label="Close"
                                className="btn btn-icon btn-ghost"
                            >
                                <Icon name="close" />
                            </button>
                        </div>

                        {brands.length > 0 && (
                            <div className="flex flex-wrap items-center gap-1.5">
                                <span className="text-xs text-gray-500">Quick select brand:</span>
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
                                        className="btn btn-sm btn-secondary"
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
                                                <PlatformIcon platform={acc.platform} />
                                                <span className="truncate font-medium text-gray-900">{acc.account_name}</span>
                                            </div>
                                            <span className="text-gray-500">{acc.handle}</span>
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
                                        className="control"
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
                                        Shared to {shareResult.created.length} channel(s).{sharePublishNow && ' Publishing in the background.'}
                                    </div>
                                )}
                                {shareResult.errors?.map((err, i) => (
                                    <div key={i} className="text-red-600">
                                        {err}
                                    </div>
                                ))}
                            </div>
                        )}

                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShareItem(null)}
                                className="btn btn-sm btn-secondary"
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
                                className="btn btn-sm btn-primary"
                            >
                                {shareMut.isPending ? 'Sharing…' : `Share (${shareTargets.length})`}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {commentItem && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/45 p-4">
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
                                {commentItem.first_comment_id ? 'Edit comment' : 'Post first comment'}
                            </h3>
                            <p className="mt-0.5 text-xs text-gray-500">
                                {PLATFORM_LABELS[commentItem.platform] || commentItem.platform} · {commentItem.title}
                            </p>
                        </div>

                        {commentError && (
                            <Notice tone="danger">{commentError}</Notice>
                        )}

                        <textarea
                            rows={3}
                            required
                            value={commentText}
                            onChange={(e) => setCommentText(e.target.value)}
                            placeholder="Write your comment…"
                            className="control w-full"
                        />

                        <p className="text-xs text-gray-500">
                            Note: YouTube/Facebook/Instagram APIs do not support programmatic pinning — click Pin in the platform app if needed.
                        </p>

                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setCommentItem(null)}
                                className="btn btn-sm btn-secondary"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={commentMut.isPending}
                                className="btn btn-sm btn-primary"
                            >
                                {commentMut.isPending ? 'Saving…' : commentItem.first_comment_id ? 'Update comment' : 'Post comment'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {viewingItem && (
                <div className={`fixed inset-0 z-40 flex justify-end bg-gray-900/45 ${viewMode === 'list' ? 'xl:hidden' : ''}`}>
                    <div
                        className="absolute inset-0"
                        onClick={() => setViewingId(null)}
                    />
                    <div className="relative flex h-full w-full max-w-2xl flex-col bg-white shadow-2xl">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-white px-5 py-3.5">
                            <div className="flex items-center gap-2 min-w-0">
                                <h2 className="truncate text-base font-semibold text-gray-900">
                                    Content details
                                </h2>
                                <span className="text-sm text-gray-500">#{viewingItem.id}</span>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => setViewingId(null)}
                                    aria-label="Close view drawer"
                                    className="btn btn-icon btn-ghost"
                                >
                                    <Icon name="close" />
                                </button>
                            </div>
                        </div>

                        <div className="flex-1 overflow-y-auto p-5">
                            {renderDetails(viewingItem)}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
