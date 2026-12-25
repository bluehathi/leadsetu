import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { socialApi } from '../api/social';
import DriveFilePickerModal from './DriveFilePickerModal';

const STAGES = [
    { id: 'script', label: '📝 Script' },
    { id: 'voiceover', label: '🎙️ Voiceover' },
    { id: 'video', label: '🎬 Video' },
    { id: 'thumbnail', label: '🖼️ Thumbnail' },
    { id: 'ready', label: '✅ Ready' },
    { id: 'published', label: '🚀 Published' },
    { id: 'hold', label: '⏸️ Hold' },
    { id: 'dropped', label: '🗑️ Dropped' },
];

const fmtMetric = (val) => (val === null || val === undefined ? 'not available' : Number(val).toLocaleString());

const PLATFORM_SHORT = {
    instagram: 'IG',
    facebook: 'FB',
    youtube: 'YT',
};

const PLATFORM_BADGE = {
    instagram: 'bg-pink-100 text-pink-700',
    facebook: 'bg-blue-100 text-blue-700',
    youtube: 'bg-red-100 text-red-700',
};

function defaultContentType(platform) {
    if (platform === 'youtube') return 'short';
    return 'reel';
}

export default function StoryDrawer({
    storyId,
    brands = [],
    accounts = [],
    defaultBrandId = '',
    canManage = false,
    workspaceTz = 'Asia/Kolkata',
    onClose,
    onSaved,
    onViewPost,
    onEditPost,
}) {
    const isNew = !storyId;
    const { data: storyDetail, isLoading, refetch } = useQuery({
        queryKey: ['social', 'story', storyId],
        queryFn: () => socialApi.getStory(storyId),
        enabled: Boolean(storyId),
    });

    const [form, setForm] = useState({
        social_brand_id: defaultBrandId || (brands[0]?.id ? String(brands[0].id) : ''),
        title: '',
        drive_folder_id: '',
        production_stage: 'script',
        notes: '',
        series: '',
        labelsText: '',
        script_approved: false,
    });
    const [folderPickerOpen, setFolderPickerOpen] = useState(false);
    const [errorMsg, setErrorMsg] = useState('');
    const [warning, setWarning] = useState(null);
    const [successMsg, setSuccessMsg] = useState('');

    // Create posts section
    const [createPostsOpen, setCreatePostsOpen] = useState(false);
    const [selectedAccountIds, setSelectedAccountIds] = useState([]);
    const [selectedVideoId, setSelectedVideoId] = useState('');
    const [linkPostIdInput, setLinkPostIdInput] = useState('');

    useEffect(() => {
        if (storyDetail) {
            setForm({
                social_brand_id: String(storyDetail.social_brand_id || ''),
                title: storyDetail.title || '',
                drive_folder_id: storyDetail.drive_folder_id || '',
                production_stage: storyDetail.production_stage || 'script',
                notes: storyDetail.notes || '',
                series: storyDetail.series || '',
                labelsText: (storyDetail.labels || []).join(', '),
                script_approved: Boolean(storyDetail.script_approved_at),
            });
            const videos = storyDetail.drive_files?.videos || [];
            if (videos.length === 1) {
                setSelectedVideoId(videos[0].id);
            } else {
                setSelectedVideoId('');
            }
        }
    }, [storyDetail]);

    const saveMut = useMutation({
        mutationFn: async (payload) => {
            if (isNew) {
                return { data: await socialApi.createStory(payload), warning: null };
            }
            return socialApi.updateStory(storyId, payload);
        },
        onSuccess: (res) => {
            setErrorMsg('');
            setWarning(res.warning || null);
            setSuccessMsg(isNew ? 'Story created.' : 'Story saved.');
            onSaved?.(res.data);
            if (!isNew) refetch();
            else onClose();
        },
        onError: (err) => {
            setSuccessMsg('');
            setErrorMsg(err?.response?.data?.message || err.message || 'Could not save story.');
        },
    });

    const deleteMut = useMutation({
        mutationFn: () => socialApi.deleteStory(storyId),
        onSuccess: () => {
            onSaved?.(null);
            onClose();
        },
        onError: (err) => {
            setErrorMsg(err?.response?.data?.message || 'Could not delete story.');
        },
    });

    const createPostsMut = useMutation({
        mutationFn: (posts) => socialApi.createStoryPosts(storyId, posts),
        onSuccess: (created) => {
            setErrorMsg('');
            setSuccessMsg(`Created ${created.length} draft post(s).`);
            setCreatePostsOpen(false);
            setSelectedAccountIds([]);
            refetch();
            onSaved?.(storyDetail);
        },
        onError: (err) => {
            setSuccessMsg('');
            setErrorMsg(err?.response?.data?.message || 'Could not create posts.');
        },
    });

    const linkPostMut = useMutation({
        mutationFn: (postId) => socialApi.linkStoryPosts(storyId, [Number(postId)], false),
        onSuccess: () => {
            setErrorMsg('');
            setSuccessMsg('Post linked to story.');
            setLinkPostIdInput('');
            refetch();
            onSaved?.(storyDetail);
        },
        onError: (err) => {
            setSuccessMsg('');
            setErrorMsg(err?.response?.data?.message || 'Could not link post.');
        },
    });

    const unlinkPostMut = useMutation({
        mutationFn: (postId) => socialApi.unlinkStoryPost(postId),
        onSuccess: () => {
            setErrorMsg('');
            setSuccessMsg('Post unlinked from story.');
            refetch();
            onSaved?.(storyDetail);
        },
        onError: (err) => {
            setSuccessMsg('');
            setErrorMsg(err?.response?.data?.message || 'Could not unlink post.');
        },
    });

    const files = storyDetail?.drive_files || { videos: [], thumbnails: [], audios: [], scripts: [], ignored: [] };
    const videos = files.videos || [];
    const thumbnails = files.thumbnails || [];
    const brandAccounts = useMemo(() => {
        const bId = form.social_brand_id ? String(form.social_brand_id) : '';
        return accounts.filter((a) => !bId || String(a.social_brand_id) === bId);
    }, [accounts, form.social_brand_id]);

    const unpublishedAccountIds = useMemo(() => {
        const set = new Set();
        (storyDetail?.posts || []).forEach((p) => {
            if (p.status !== 'published') {
                set.add(String(p.social_account_id));
            }
        });
        return set;
    }, [storyDetail]);

    const handleSave = (e) => {
        e.preventDefault();
        const labels = form.labelsText
            .split(',')
            .map((s) => s.trim())
            .filter(Boolean);

        saveMut.mutate({
            social_brand_id: Number(form.social_brand_id),
            title: form.title.trim(),
            drive_folder_id: form.drive_folder_id.trim() || null,
            production_stage: form.production_stage,
            notes: form.notes.trim() || null,
            series: form.series.trim() || null,
            labels,
            script_approved: form.script_approved,
        });
    };

    const handleCreatePosts = () => {
        if (selectedAccountIds.length === 0) {
            setErrorMsg('Select at least one platform account.');
            return;
        }
        if (videos.length > 1 && !selectedVideoId) {
            setErrorMsg('This folder has multiple videos. Please choose which video to attach.');
            return;
        }

        const chosenVideo = videos.length === 1 ? videos[0] : videos.find((v) => v.id === selectedVideoId) || null;
        const chosenThumb = thumbnails[0] || null;

        const posts = selectedAccountIds.map((accId) => {
            const acc = accounts.find((a) => String(a.id) === String(accId));
            return {
                social_account_id: Number(accId),
                content_type: defaultContentType(acc?.platform),
                title: storyDetail.title,
                drive_file_id: chosenVideo?.id || null,
                drive_file_name: chosenVideo?.name || null,
                drive_file_url: chosenVideo?.web_view_url || null,
                drive_mime_type: chosenVideo?.mime_type || null,
                drive_thumbnail_file_id: chosenThumb?.id || null,
            };
        });

        createPostsMut.mutate(posts);
    };

    const toggleAccount = (id) => {
        const key = String(id);
        setSelectedAccountIds((prev) =>
            prev.includes(key) ? prev.filter((x) => x !== key) : [...prev, key]
        );
    };

    return (
        <div className="fixed inset-0 z-50 flex justify-end bg-black/40">
            <div className="absolute inset-0" onClick={onClose} />
            <div className="relative flex h-full w-full max-w-2xl flex-col bg-gray-50 shadow-2xl">
                <div className="flex items-center justify-between gap-2 border-b border-gray-200 bg-white px-5 py-3.5">
                    <div className="flex items-center gap-2 min-w-0">
                        <h2 className="truncate text-base font-semibold text-gray-900">
                            {isNew ? 'New Story' : storyDetail?.title || `Story #${storyId}`}
                        </h2>
                        {!isNew && (
                            <span className="rounded bg-gray-100 px-2 py-0.5 font-mono text-xs font-semibold text-gray-600">
                                #{storyId}
                            </span>
                        )}
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg px-2 py-1 text-sm text-gray-500 hover:bg-gray-100 hover:text-gray-800"
                    >
                        ✕
                    </button>
                </div>

                <div className="flex-1 overflow-y-auto p-5 space-y-4">
                    {errorMsg && (
                        <div className="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-700">
                            {errorMsg}
                        </div>
                    )}
                    {successMsg && (
                        <div className="rounded-xl border border-green-200 bg-green-50 px-3.5 py-2.5 text-xs text-green-700">
                            {successMsg}
                        </div>
                    )}
                    {warning && (
                        <div className="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900 space-y-1">
                            <div className="font-semibold">⚠ {warning.message}</div>
                            {(warning.scheduled_posts || []).map((p) => (
                                <div key={p.id} className="text-[11px]">
                                    • #{p.id} {PLATFORM_SHORT[p.platform] || p.platform} ({p.account}): {p.title}
                                </div>
                            ))}
                        </div>
                    )}

                    {!isNew && isLoading ? (
                        <div className="py-10 text-center text-sm text-gray-500">Loading story…</div>
                    ) : (
                        <>
                            <form onSubmit={handleSave} className="space-y-3 rounded-2xl border border-gray-200 bg-white p-4">
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <label className="block text-xs">
                                        <span className="font-medium text-gray-700">Brand</span>
                                        <select
                                            required
                                            disabled={!canManage}
                                            value={form.social_brand_id}
                                            onChange={(e) => setForm({ ...form, social_brand_id: e.target.value })}
                                            className="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-sm"
                                        >
                                            <option value="">Select brand…</option>
                                            {brands.map((b) => (
                                                <option key={b.id} value={b.id}>{b.name}</option>
                                            ))}
                                        </select>
                                    </label>
                                    <label className="block text-xs">
                                        <span className="font-medium text-gray-700">Production Stage</span>
                                        <select
                                            disabled={!canManage}
                                            value={form.production_stage}
                                            onChange={(e) => setForm({ ...form, production_stage: e.target.value })}
                                            className="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-sm"
                                        >
                                            {STAGES.map((s) => (
                                                <option key={s.id} value={s.id}>{s.label}</option>
                                            ))}
                                        </select>
                                    </label>
                                </div>

                                {!isNew && storyDetail?.suggested_production_stage && storyDetail.suggested_production_stage !== form.production_stage && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-100 bg-indigo-50 px-3 py-2 text-xs text-indigo-800">
                                        <span>
                                            Suggested from Drive: <strong>{storyDetail.suggested_production_stage}</strong>
                                        </span>
                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={() => setForm({ ...form, production_stage: storyDetail.suggested_production_stage })}
                                                className="rounded border border-indigo-200 bg-white px-2 py-0.5 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-100"
                                            >
                                                Apply Suggestion
                                            </button>
                                        )}
                                    </div>
                                )}

                                <label className="block text-xs">
                                    <span className="font-medium text-gray-700">Story Title</span>
                                    <input
                                        type="text"
                                        required
                                        disabled={!canManage}
                                        value={form.title}
                                        onChange={(e) => setForm({ ...form, title: e.target.value })}
                                        placeholder="e.g. Dog Loyalty Story - Rainy Day"
                                        className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-1.5 text-sm"
                                    />
                                </label>

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <label className="block text-xs">
                                        <span className="font-medium text-gray-700">Series (optional)</span>
                                        <input
                                            type="text"
                                            disabled={!canManage}
                                            value={form.series}
                                            onChange={(e) => setForm({ ...form, series: e.target.value })}
                                            placeholder="e.g. Moral Stories S2"
                                            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-1.5 text-sm"
                                        />
                                    </label>
                                    <label className="block text-xs">
                                        <span className="font-medium text-gray-700">Labels (comma-separated)</span>
                                        <input
                                            type="text"
                                            disabled={!canManage}
                                            value={form.labelsText}
                                            onChange={(e) => setForm({ ...form, labelsText: e.target.value })}
                                            placeholder="3D, loyalty, Hindi"
                                            className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-1.5 text-sm"
                                        />
                                    </label>
                                </div>

                                <div className="text-xs">
                                    <span className="font-medium text-gray-700">Drive Folder ID</span>
                                    <div className="mt-1 flex gap-2">
                                        <input
                                            type="text"
                                            disabled={!canManage}
                                            value={form.drive_folder_id}
                                            onChange={(e) => setForm({ ...form, drive_folder_id: e.target.value })}
                                            placeholder="Paste Drive folder ID or pick…"
                                            className="flex-1 rounded-lg border border-gray-200 px-3 py-1.5 text-sm font-mono"
                                        />
                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={() => setFolderPickerOpen(true)}
                                                className="rounded-lg border border-gray-200 bg-gray-50 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-100"
                                            >
                                                Browse Drive
                                            </button>
                                        )}
                                        {form.drive_folder_id.trim() && (
                                            <a
                                                href={`https://drive.google.com/drive/folders/${form.drive_folder_id.trim()}`}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-800 hover:bg-amber-100"
                                            >
                                                Open ↗
                                            </a>
                                        )}
                                    </div>
                                </div>

                                <label className="flex items-center gap-2 text-xs text-gray-700">
                                    <input
                                        type="checkbox"
                                        disabled={!canManage}
                                        checked={form.script_approved}
                                        onChange={(e) => setForm({ ...form, script_approved: e.target.checked })}
                                        className="rounded border-gray-300"
                                    />
                                    <span>Script approved (allows suggesting Voiceover stage)</span>
                                </label>

                                <label className="block text-xs">
                                    <span className="font-medium text-gray-700">Production Notes</span>
                                    <textarea
                                        rows={3}
                                        disabled={!canManage}
                                        value={form.notes}
                                        onChange={(e) => setForm({ ...form, notes: e.target.value })}
                                        placeholder="Shared notes across all posts (e.g. Part 2 waits for Part 1)…"
                                        className="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                                    />
                                </label>

                                {canManage && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-100">
                                        {!isNew ? (
                                            <button
                                                type="button"
                                                disabled={deleteMut.isPending}
                                                onClick={() => {
                                                    if (window.confirm('Delete this story? Its posts will be kept as standalone posts.')) {
                                                        deleteMut.mutate();
                                                    }
                                                }}
                                                className="text-xs font-medium text-red-600 hover:underline"
                                            >
                                                Delete Story (keep posts)
                                            </button>
                                        ) : <span />}
                                        <button
                                            type="submit"
                                            disabled={saveMut.isPending}
                                            className="rounded-xl bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                                        >
                                            {saveMut.isPending ? 'Saving…' : isNew ? 'Create Story' : 'Save Story'}
                                        </button>
                                    </div>
                                )}
                            </form>

                            {!isNew && storyDetail && (
                                <>
                                    {/* Drive Assets */}
                                    <div className="rounded-2xl border border-gray-200 bg-white p-4 space-y-2">
                                        <div className="flex items-center justify-between">
                                            <h3 className="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                                Drive Assets
                                            </h3>
                                            <span className="text-[11px] text-gray-400">
                                                {storyDetail.drive_folder_id ? (
                                                    <a
                                                        href={`https://drive.google.com/drive/folders/${storyDetail.drive_folder_id}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="font-medium text-amber-700 hover:underline"
                                                    >
                                                        📁 Open Drive Folder ↗
                                                    </a>
                                                ) : (
                                                    'No folder linked'
                                                )}
                                            </span>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5 text-[11px]">
                                            <span className={`rounded px-2 py-0.5 font-medium ${storyDetail.production_assets?.has_script ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                                Script: {files.scripts?.length || 0}
                                            </span>
                                            <span className={`rounded px-2 py-0.5 font-medium ${storyDetail.production_assets?.has_audio ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                                Voiceover: {files.audios?.length || 0}
                                            </span>
                                            <span className={`rounded px-2 py-0.5 font-medium ${storyDetail.production_assets?.has_video ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                                Video: {videos.length}
                                            </span>
                                            <span className={`rounded px-2 py-0.5 font-medium ${storyDetail.production_assets?.has_thumbnail ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                                Thumbnail: {thumbnails.length}
                                            </span>
                                            {files.ignored?.length > 0 && (
                                                <span className="rounded bg-amber-50 px-2 py-0.5 font-medium text-amber-700">
                                                    Ignored: {files.ignored.length}
                                                </span>
                                            )}
                                        </div>
                                    </div>

                                    {/* Totals across platforms (no reach sum) */}
                                    <div className="rounded-2xl border border-gray-200 bg-white p-4 grid grid-cols-2 gap-3 text-xs">
                                        <div className="rounded-xl bg-gray-50 p-3">
                                            <div className="text-[11px] font-medium text-gray-500">Total Views (all platforms)</div>
                                            <div className="mt-0.5 text-lg font-bold text-gray-900">{fmtMetric(storyDetail.total_views)}</div>
                                        </div>
                                        <div className="rounded-xl bg-gray-50 p-3">
                                            <div className="text-[11px] font-medium text-gray-500">Total Likes (all platforms)</div>
                                            <div className="mt-0.5 text-lg font-bold text-gray-900">{fmtMetric(storyDetail.total_likes)}</div>
                                        </div>
                                    </div>

                                    {/* Posts */}
                                    <div className="rounded-2xl border border-gray-200 bg-white p-4 space-y-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <h3 className="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                                Posts ({storyDetail.posts?.length || 0})
                                            </h3>
                                            {canManage && (
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <div className="flex items-center gap-1">
                                                        <input
                                                            type="number"
                                                            min="1"
                                                            value={linkPostIdInput}
                                                            onChange={(e) => setLinkPostIdInput(e.target.value)}
                                                            placeholder="Post ID…"
                                                            className="w-24 rounded-lg border border-gray-200 px-2 py-1 text-xs"
                                                        />
                                                        <button
                                                            type="button"
                                                            disabled={!linkPostIdInput || linkPostMut.isPending}
                                                            onClick={() => linkPostMut.mutate(linkPostIdInput)}
                                                            className="rounded-lg border border-gray-200 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                                        >
                                                            Link Post
                                                        </button>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        onClick={() => setCreatePostsOpen((v) => !v)}
                                                        className="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                                                    >
                                                        {createPostsOpen ? 'Cancel' : '+ Create Posts'}
                                                    </button>
                                                </div>
                                            )}
                                        </div>

                                        {createPostsOpen && (
                                            <div className="rounded-xl border border-indigo-100 bg-indigo-50/40 p-3 space-y-3">
                                                <p className="text-[11px] text-gray-600">
                                                    Select platforms to create <strong>draft</strong> posts. Existing unpublished posts for the same account are skipped/disabled.
                                                </p>
                                                <div className="flex flex-wrap gap-2">
                                                    {brandAccounts.map((acc) => {
                                                        const taken = unpublishedAccountIds.has(String(acc.id));
                                                        const checked = selectedAccountIds.includes(String(acc.id));
                                                        return (
                                                            <label
                                                                key={acc.id}
                                                                className={`flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs ${
                                                                    taken
                                                                        ? 'cursor-not-allowed border-gray-200 bg-gray-100 text-gray-400'
                                                                        : checked
                                                                            ? 'cursor-pointer border-indigo-400 bg-white text-indigo-800 shadow-sm'
                                                                            : 'cursor-pointer border-gray-200 bg-white text-gray-700'
                                                                }`}
                                                            >
                                                                <input
                                                                    type="checkbox"
                                                                    disabled={taken}
                                                                    checked={checked}
                                                                    onChange={() => toggleAccount(acc.id)}
                                                                />
                                                                <span className="font-semibold uppercase">{PLATFORM_SHORT[acc.platform] || acc.platform}</span>
                                                                <span>{acc.account_name}</span>
                                                                {taken && <span className="text-[10px]">(exists)</span>}
                                                            </label>
                                                        );
                                                    })}
                                                </div>

                                                {videos.length > 1 && (
                                                    <label className="block text-xs">
                                                        <span className="font-medium text-gray-700">
                                                            Multiple videos found — choose which video to attach:
                                                        </span>
                                                        <select
                                                            value={selectedVideoId}
                                                            onChange={(e) => setSelectedVideoId(e.target.value)}
                                                            className="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs"
                                                        >
                                                            <option value="">Select video…</option>
                                                            {videos.map((v) => (
                                                                <option key={v.id} value={v.id}>{v.name}</option>
                                                            ))}
                                                        </select>
                                                    </label>
                                                )}

                                                {thumbnails.length > 0 && (
                                                    <div className="text-[11px] text-gray-600">
                                                        Thumbnail to attach: <strong>{thumbnails[0].name}</strong>
                                                    </div>
                                                )}

                                                <div className="flex justify-end">
                                                    <button
                                                        type="button"
                                                        disabled={createPostsMut.isPending}
                                                        onClick={handleCreatePosts}
                                                        className="rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                                                    >
                                                        {createPostsMut.isPending ? 'Creating…' : `Create ${selectedAccountIds.length || ''} Draft(s)`}
                                                    </button>
                                                </div>
                                            </div>
                                        )}

                                        {(storyDetail.posts || []).length === 0 ? (
                                            <p className="text-xs text-gray-500">No posts created for this story yet.</p>
                                        ) : (
                                            <div className="space-y-2">
                                                {storyDetail.posts.map((p) => (
                                                    <div
                                                        key={p.id}
                                                        className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2.5 text-xs space-y-1.5"
                                                    >
                                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                                            <div className="flex flex-wrap items-center gap-2 min-w-0">
                                                                <span className={`rounded px-1.5 py-0.5 text-[10px] font-bold uppercase ${PLATFORM_BADGE[p.platform] || 'bg-gray-200 text-gray-700'}`}>
                                                                    {PLATFORM_SHORT[p.platform] || p.platform}
                                                                </span>
                                                                <span className="truncate font-medium text-gray-900">{p.title}</span>
                                                                <span className="rounded bg-white px-1.5 py-0.5 text-[10px] font-medium text-gray-600 border border-gray-200">
                                                                    {p.status}
                                                                </span>
                                                                {p.is_trial_reel && (
                                                                    <span className="rounded bg-pink-100 px-1.5 py-0.5 text-[10px] font-semibold text-pink-700">
                                                                        Trial
                                                                    </span>
                                                                )}
                                                                {p.published_url && (
                                                                    <a
                                                                        href={p.published_url}
                                                                        target="_blank"
                                                                        rel="noreferrer"
                                                                        className="text-[11px] font-medium text-indigo-600 hover:underline"
                                                                    >
                                                                        Live ↗
                                                                    </a>
                                                                )}
                                                                {p.scheduled_at && p.status !== 'published' && (
                                                                    <span className="text-[11px] text-blue-700">
                                                                        {new Intl.DateTimeFormat(undefined, {
                                                                            timeZone: workspaceTz,
                                                                            dateStyle: 'short',
                                                                            timeStyle: 'short',
                                                                        }).format(new Date(p.scheduled_at))}
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <div className="flex items-center gap-1.5">
                                                                {onViewPost && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => onViewPost(p.id)}
                                                                        className="rounded border border-gray-200 bg-white px-2 py-0.5 text-[11px] text-gray-700 hover:bg-gray-100"
                                                                    >
                                                                        View
                                                                    </button>
                                                                )}
                                                                {canManage && onEditPost && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => onEditPost(p.id)}
                                                                        className="rounded border border-gray-200 bg-white px-2 py-0.5 text-[11px] text-gray-700 hover:bg-gray-100"
                                                                    >
                                                                        Edit
                                                                    </button>
                                                                )}
                                                                {canManage && (
                                                                    <button
                                                                        type="button"
                                                                        disabled={unlinkPostMut.isPending}
                                                                        onClick={() => unlinkPostMut.mutate(p.id)}
                                                                        className="rounded border border-red-200 bg-white px-2 py-0.5 text-[11px] text-red-600 hover:bg-red-50 disabled:opacity-50"
                                                                    >
                                                                        Unlink
                                                                    </button>
                                                                )}
                                                            </div>
                                                        </div>
                                                        <div className="flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-gray-500">
                                                            <span>Views: <strong className="text-gray-700">{fmtMetric(p.views)}</strong></span>
                                                            <span>Likes: <strong className="text-gray-700">{fmtMetric(p.likes)}</strong></span>
                                                            <span>Comments: <strong className="text-gray-700">{fmtMetric(p.comments)}</strong></span>
                                                            <span>Shares: <strong className="text-gray-700">{fmtMetric(p.shares)}</strong></span>
                                                            <span>Saves: <strong className="text-gray-700">{fmtMetric(p.saves)}</strong></span>
                                                            <span>Reposts: <strong className="text-gray-700">{fmtMetric(p.reposts)}</strong></span>
                                                            {p.published_at && (
                                                                <span>
                                                                    Published: {new Intl.DateTimeFormat(undefined, { timeZone: workspaceTz, dateStyle: 'short' }).format(new Date(p.published_at))}
                                                                </span>
                                                            )}
                                                            {p.last_synced_at && (
                                                                <span>
                                                                    Synced: {new Intl.DateTimeFormat(undefined, { timeZone: workspaceTz, dateStyle: 'short', timeStyle: 'short' }).format(new Date(p.last_synced_at))}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                </>
                            )}
                        </>
                    )}
                </div>
            </div>

            {folderPickerOpen && (
                <DriveFilePickerModal
                    mode="folder"
                    onClose={() => setFolderPickerOpen(false)}
                    onSelect={(file) => {
                        setForm((f) => ({ ...f, drive_folder_id: file.id }));
                        setFolderPickerOpen(false);
                    }}
                />
            )}
        </div>
    );
}
