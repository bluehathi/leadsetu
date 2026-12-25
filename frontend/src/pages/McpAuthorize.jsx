import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../api/client';
import { login } from '../api/auth';
import { useMe } from '../hooks/useMe';
import { useQueryClient } from '@tanstack/react-query';

export default function McpAuthorize() {
    const [params] = useSearchParams();
    const { me, isLoading } = useMe();
    const qc = useQueryClient();

    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [allowContentWrite, setAllowContentWrite] = useState(false);
    const [authError, setAuthError] = useState('');
    const [submitting, setSubmitting] = useState(false);

    const clientId = params.get('client_id') || '';
    const redirectUri = params.get('redirect_uri') || '';
    const state = params.get('state') || '';
    const codeChallenge = params.get('code_challenge') || '';
    const codeChallengeMethod = params.get('code_challenge_method') || 'S256';

    const handleLogin = async (e) => {
        e.preventDefault();
        setAuthError('');
        setSubmitting(true);
        try {
            await login({ email, password });
            await qc.invalidateQueries({ queryKey: ['me'] });
        } catch (err) {
            setAuthError(err?.response?.data?.message || 'Invalid credentials.');
        } finally {
            setSubmitting(false);
        }
    };

    const handleApprove = async () => {
        setAuthError('');
        setSubmitting(true);
        try {
            const res = await api.post('/mcp/oauth/approve', {
                client_id: clientId,
                redirect_uri: redirectUri,
                state,
                code_challenge: codeChallenge || null,
                code_challenge_method: codeChallengeMethod,
                allow_content_write: allowContentWrite,
            });
            window.location.href = res.data.data.redirect_to;
        } catch (err) {
            setAuthError(err?.response?.data?.message || 'Failed to authorize connector.');
            setSubmitting(false);
        }
    };

    if (isLoading) {
        return <div className="flex min-h-screen items-center justify-center bg-gray-50 text-sm text-gray-500">Loading…</div>;
    }

    return (
        <div className="flex min-h-screen items-center justify-center bg-gray-50 p-4">
            <div className="w-full max-w-md card p-6 space-y-5">
                <div>
                    <h1 className="text-xl font-semibold text-gray-900">Authorize AI Agent Access</h1>
                    <p className="mt-1 text-xs text-gray-500">
                        Grant read-only MCP access to your LeadSetu workspace (CRM, Analytics, Content Planner, and cached Drive metadata).
                    </p>
                </div>

                {authError && (
                    <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                        {authError}
                    </div>
                )}

                {!me ? (
                    <form onSubmit={handleLogin} className="space-y-3">
                        <p className="text-xs font-medium text-gray-700">Sign in to your LeadSetu account to continue:</p>
                        <input
                            type="email"
                            required
                            value={email}
                            onChange={(e) => setEmail(e.target.value)}
                            placeholder="Email"
                            className="control w-full"
                        />
                        <input
                            type="password"
                            required
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                            placeholder="Password"
                            className="control w-full"
                        />
                        <button
                            type="submit"
                            disabled={submitting}
                            className="btn btn-primary w-full"
                        >
                            {submitting ? 'Signing in…' : 'Sign In'}
                        </button>
                    </form>
                ) : (
                    <div className="space-y-4">
                        <div className="rounded-lg border border-gray-100 bg-gray-50 p-3 text-xs text-gray-700 space-y-1">
                            <div>
                                <span className="font-medium">Signed in as:</span> {me.name} ({me.email})
                            </div>
                            <div>
                                <span className="font-medium">Workspace:</span> {me.workspace?.name || `#${me.workspace_id}`}
                            </div>
                            <div>
                                <span className="font-medium">Permissions:</span> Read-only{allowContentWrite ? ' + Manage Content Planner' : ''}
                            </div>
                        </div>

                        <label className="flex items-start gap-2 rounded-lg border border-gray-200 p-3 text-xs text-gray-700">
                            <input
                                type="checkbox"
                                checked={allowContentWrite}
                                onChange={(e) => setAllowContentWrite(e.target.checked)}
                                className="mt-0.5"
                            />
                            <span>
                                <strong>Allow managing Content Planner</strong> (create, edit, schedule, and attach Google Drive videos/thumbnails)
                            </span>
                        </label>

                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={handleApprove}
                                disabled={submitting || !clientId || !redirectUri}
                                className="btn btn-primary flex-1"
                            >
                                {submitting ? 'Authorizing…' : 'Approve & Connect'}
                            </button>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
