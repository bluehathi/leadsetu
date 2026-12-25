import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { socialApi } from '../api/social';
import ContentViewBody from '../components/ContentViewBody';
import { useMe } from '../hooks/useMe';

export default function ContentDetail() {
    const { id } = useParams();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const { me, can } = useMe();
    const workspaceTz = me?.workspace?.timezone || 'Asia/Kolkata';
    const canManage = can('create_social_contents') || can('edit_social_contents');
    const [notice, setNotice] = useState(null);

    const { data: item, isLoading, isError, error } = useQuery({
        queryKey: ['social-content', id],
        queryFn: () => socialApi.getContent(id),
        enabled: Boolean(id),
    });

    const refresh = () => {
        qc.invalidateQueries({ queryKey: ['social-content', id] });
        qc.invalidateQueries({ queryKey: ['social-contents'] });
    };

    const approveScriptMut = useMutation({
        mutationFn: () => socialApi.updateContent(id, { production_stage: 'voiceover' }),
        onSuccess: () => {
            setNotice({ ok: true, text: 'Script approved — moved to Voiceover.' });
            refresh();
        },
        onError: (err) => setNotice({ ok: false, text: err?.response?.data?.message || 'Failed to update stage.' }),
    });

    const detectStageMut = useMutation({
        mutationFn: () => socialApi.detectProductionStage(id),
        onSuccess: (res) => {
            setNotice({
                ok: true,
                text: `Stage checked: current '${res.production_stage}', Drive suggests '${res.suggested_production_stage}'.`,
            });
            refresh();
        },
        onError: (err) => setNotice({ ok: false, text: err?.response?.data?.message || 'Failed to detect stage.' }),
    });

    const preCheckMut = useMutation({
        mutationFn: () => socialApi.prePublishCheck(id),
        onSuccess: (res) => {
            setNotice({
                ok: res.ok,
                text: res.ok
                    ? 'Pre-publish check passed — token & Drive media are ready.'
                    : `Pre-publish issues: ${res.issues.join(' · ')}`,
            });
            refresh();
        },
        onError: (err) => setNotice({ ok: false, text: err?.response?.data?.message || 'Pre-publish check failed.' }),
    });

    const duplicateMut = useMutation({
        mutationFn: () => socialApi.duplicateContent(id),
        onSuccess: (copy) => {
            qc.invalidateQueries({ queryKey: ['social-contents'] });
            navigate(`/social/contents/${copy.id}`);
        },
        onError: (err) => setNotice({ ok: false, text: err?.response?.data?.message || 'Failed to duplicate.' }),
    });

    if (isLoading) {
        return <div className="p-6 text-sm text-gray-500">Loading content item…</div>;
    }

    if (isError || !item) {
        return (
            <div className="space-y-4">
                <Link to="/social?tab=content" className="text-sm text-indigo-600 hover:underline">
                    ← Back to Content Planner
                </Link>
                <div className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                    {error?.response?.data?.message || 'Content planner item not found.'}
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Link to="/social?tab=content" className="text-sm font-medium text-indigo-600 hover:underline">
                    ← Back to Content Planner
                </Link>
                <div className="flex flex-wrap items-center gap-2">
                    {canManage && (
                        <>
                            <button
                                type="button"
                                onClick={() => detectStageMut.mutate()}
                                disabled={detectStageMut.isPending}
                                className="rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                            >
                                {detectStageMut.isPending ? 'Checking Drive…' : 'Detect Stage'}
                            </button>
                            <button
                                type="button"
                                onClick={() => preCheckMut.mutate()}
                                disabled={preCheckMut.isPending}
                                className="rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                            >
                                {preCheckMut.isPending ? 'Checking…' : 'Check Ready'}
                            </button>
                            <button
                                type="button"
                                onClick={() => duplicateMut.mutate()}
                                disabled={duplicateMut.isPending}
                                className="rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                            >
                                Duplicate
                            </button>
                        </>
                    )}
                </div>
            </div>

            {notice && (
                <div
                    className={`rounded-xl border px-3.5 py-2 text-xs ${
                        notice.ok ? 'border-green-200 bg-green-50 text-green-800' : 'border-red-200 bg-red-50 text-red-700'
                    }`}
                >
                    {notice.text}
                </div>
            )}

            <div className="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                <ContentViewBody
                    item={item}
                    workspaceTz={workspaceTz}
                    fullPage
                    canManage={canManage}
                    onApproveScript={() => approveScriptMut.mutate()}
                    approvingScript={approveScriptMut.isPending}
                />
            </div>
        </div>
    );
}
