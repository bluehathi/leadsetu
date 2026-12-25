import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { socialApi } from '../api/social';
import DriveFilePickerModal from './DriveFilePickerModal';
import Icon from './icons';

function formatBytes(bytes) {
    if (!bytes) return '—';
    const units = ['B', 'KB', 'MB', 'GB'];
    let i = 0;
    let val = bytes;
    while (val >= 1024 && i < units.length - 1) {
        val /= 1024;
        i++;
    }
    return `${val.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

export default function GoogleDriveTab({ onImportVideo, onAttachThumbnail }) {
    const qc = useQueryClient();
    const [breadcrumbs, setBreadcrumbs] = useState([{ id: null, name: 'My Drive' }]);
    const [initializedDefault, setInitializedDefault] = useState(false);
    const [search, setSearch] = useState('');
    const [connecting, setConnecting] = useState(false);
    const [showUnlockModal, setShowUnlockModal] = useState(false);
    const [unlockPassword, setUnlockPassword] = useState('');
    const [unlockError, setUnlockError] = useState('');
    const [showNewFolder, setShowNewFolder] = useState(false);
    const [newFolderName, setNewFolderName] = useState('');
    const [renamingFile, setRenamingFile] = useState(null);
    const [renameValue, setRenameValue] = useState('');
    const [movingFile, setMovingFile] = useState(null);
    const [actionError, setActionError] = useState('');
    const fileInputRef = useRef(null);

    const currentFolder = breadcrumbs[breadcrumbs.length - 1];

    const { data: status, isLoading: statusLoading } = useQuery({
        queryKey: ['social-drive-status'],
        queryFn: socialApi.getDriveStatus,
    });

    const isLocked = Boolean(status?.lock_to_default_folder && status?.default_folder_id);
    const needsLockSetup = Boolean(status?.connected && !isLocked);

    // Open the user's default favorite folder automatically instead of My Drive root.
    useEffect(() => {
        if (!initializedDefault && status?.connected) {
            if (status.default_folder_id && status.default_folder_name) {
                setBreadcrumbs(
                    status.lock_to_default_folder
                        ? [{ id: status.default_folder_id, name: status.default_folder_name }]
                        : [
                              { id: null, name: 'My Drive' },
                              { id: status.default_folder_id, name: status.default_folder_name },
                          ]
                );
            }
            setInitializedDefault(true);
        }
    }, [status, initializedDefault]);

    const { data: filesData, isLoading: filesLoading, error: filesError } = useQuery({
        queryKey: ['social-drive-files', currentFolder.id, search, needsLockSetup],
        queryFn: () =>
            socialApi.listDriveFiles({
                ...(currentFolder.id && !search ? { folder_id: currentFolder.id } : {}),
                ...(search ? { search } : {}),
                ...(needsLockSetup ? { setup: 1 } : {}),
            }),
        enabled: Boolean(status?.connected),
    });

    const refreshMut = useMutation({
        mutationFn: () =>
            socialApi.listDriveFiles({
                ...(currentFolder.id && !search ? { folder_id: currentFolder.id } : {}),
                ...(search ? { search } : {}),
                ...(needsLockSetup ? { setup: 1 } : {}),
                refresh: 1,
            }),
        onSuccess: (fresh) => {
            setActionError('');
            qc.setQueryData(['social-drive-files', currentFolder.id, search, needsLockSetup], fresh);
        },
        onError: (err) => {
            setActionError(err?.response?.data?.message || 'Failed to refresh from Google Drive.');
        },
    });

    const toggleFavMut = useMutation({
        mutationFn: ({ folderId, folderName }) => socialApi.toggleDriveFavorite(folderId, folderName),
        onSuccess: (updated) => {
            qc.setQueryData(['social-drive-status'], (prev) => ({ ...(prev || {}), ...updated }));
        },
    });

    const setDefaultMut = useMutation({
        mutationFn: ({ folderId, folderName }) => socialApi.setDriveDefaultFolder(folderId, folderName),
        onSuccess: (updated) => {
            setActionError('');
            qc.setQueryData(['social-drive-status'], (prev) => ({ ...(prev || {}), ...updated }));
            qc.invalidateQueries({ queryKey: ['social-drive-files'] });
            if (updated.lock_to_default_folder && updated.default_folder_id) {
                setSearch('');
                setBreadcrumbs([{ id: updated.default_folder_id, name: updated.default_folder_name || 'Locked Folder' }]);
            }
        },
        onError: (err) => setActionError(err?.response?.data?.message || 'Failed to lock folder.'),
    });

    const toggleLockMut = useMutation({
        mutationFn: ({ locked, password }) => socialApi.setDriveFolderLock(locked, password),
        onSuccess: (updated) => {
            setUnlockError('');
            setUnlockPassword('');
            setShowUnlockModal(false);
            qc.setQueryData(['social-drive-status'], (prev) => ({ ...(prev || {}), ...updated }));
            if (updated.lock_to_default_folder && status?.default_folder_id) {
                setSearch('');
                setBreadcrumbs([{ id: status.default_folder_id, name: status.default_folder_name }]);
            } else if (!updated.lock_to_default_folder && status?.default_folder_id) {
                setBreadcrumbs([
                    { id: null, name: 'My Drive' },
                    { id: status.default_folder_id, name: status.default_folder_name },
                ]);
            }
        },
        onError: (err) => {
            setUnlockError(err?.response?.data?.message || 'Incorrect portal password.');
        },
    });

    const disconnectMut = useMutation({
        mutationFn: socialApi.disconnectDrive,
        onSuccess: () => {
            setBreadcrumbs([{ id: null, name: 'My Drive' }]);
            setInitializedDefault(false);
            qc.invalidateQueries({ queryKey: ['social-drive-status'] });
            qc.removeQueries({ queryKey: ['social-drive-files'] });
        },
    });

    const createFolderMut = useMutation({
        mutationFn: () => socialApi.createDriveFolder(newFolderName.trim(), currentFolder.id),
        onSuccess: () => {
            setActionError('');
            setNewFolderName('');
            setShowNewFolder(false);
            qc.invalidateQueries({ queryKey: ['social-drive-files'] });
        },
        onError: (err) => setActionError(err?.response?.data?.message || 'Failed to create folder.'),
    });

    const uploadFileMut = useMutation({
        mutationFn: (file) => socialApi.uploadDriveFile(file, currentFolder.id),
        onSuccess: () => {
            setActionError('');
            qc.invalidateQueries({ queryKey: ['social-drive-files'] });
        },
        onError: (err) => setActionError(err?.response?.data?.message || 'Failed to upload file.'),
    });

    const renameMut = useMutation({
        mutationFn: () => socialApi.renameDriveFile(renamingFile.id, renameValue.trim()),
        onSuccess: () => {
            setActionError('');
            setRenamingFile(null);
            setRenameValue('');
            qc.invalidateQueries({ queryKey: ['social-drive-files'] });
        },
        onError: (err) => setActionError(err?.response?.data?.message || 'Failed to rename item.'),
    });

    const moveMut = useMutation({
        mutationFn: ({ fileId, targetFolderId }) => socialApi.moveDriveFile(fileId, targetFolderId),
        onSuccess: () => {
            setActionError('');
            setMovingFile(null);
            qc.invalidateQueries({ queryKey: ['social-drive-files'] });
        },
        onError: (err) => setActionError(err?.response?.data?.message || 'Failed to move item.'),
    });

    const deleteMut = useMutation({
        mutationFn: (fileId) => socialApi.deleteDriveFile(fileId, false),
        onSuccess: () => {
            setActionError('');
            qc.invalidateQueries({ queryKey: ['social-drive-files'] });
        },
        onError: (err) => setActionError(err?.response?.data?.message || 'Failed to trash item.'),
    });

    const handleConnect = async () => {
        setConnecting(true);
        setActionError('');
        try {
            const { url } = await socialApi.getDriveOAuthUrl();
            window.location.href = url;
        } catch (err) {
            setActionError(err?.response?.data?.message || 'Failed to start Google Drive OAuth.');
            setConnecting(false);
        }
    };

    const files = filesData?.items ?? [];
    const filesSource = filesData?.source;
    const filesSyncedAt = filesData?.synced_at;
    const favorites = status?.favorite_folders ?? [];
    const filesErrorMessage = filesError?.response?.data?.message || '';
    const needsReconnect = Boolean(
        status?.needs_reconnect ||
        /reconnect|expired/i.test(actionError) ||
        /reconnect|expired/i.test(filesErrorMessage)
    );
    const reconnectMessage =
        status?.reconnect_reason ||
        (/reconnect|expired/i.test(actionError) ? actionError : '') ||
        (/reconnect|expired/i.test(filesErrorMessage) ? filesErrorMessage : '') ||
        'Google Drive token expired. Please reconnect Google Drive.';
    const isFav = (id) => favorites.some((f) => f.id === id);
    const isDefault = (id) => status?.default_folder_id === id;

    const jumpToFavorite = (fav) => {
        setSearch('');
        if (!fav) {
            setBreadcrumbs([{ id: null, name: 'My Drive' }]);
        } else {
            setBreadcrumbs([
                { id: null, name: 'My Drive' },
                { id: fav.id, name: fav.name },
            ]);
        }
    };

    if (statusLoading) {
        return <div className="card p-6 text-sm text-gray-500">Checking Google Drive connection…</div>;
    }

    if (!status?.connected) {
        return (
            <div className="card p-8 text-center shadow-sm space-y-3">
                <h2 className="text-lg font-semibold text-gray-900">Connect Google Drive</h2>
                <p className="mx-auto max-w-md text-sm text-gray-500">
                    Browse your Google Drive folders, import video & thumbnail files into Growth Studio content, and publish directly to YouTube.
                </p>
                <button
                    onClick={handleConnect}
                    disabled={connecting}
                    className="btn btn-primary"
                >
                    {connecting ? 'Redirecting to Google…' : 'Connect Google Drive'}
                </button>
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3 card p-4">
                <div>
                    <div className="flex items-center gap-2">
                        {needsReconnect ? (
                            <span className="rounded bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700">
                                Reconnect Required
                            </span>
                        ) : (
                            <span className="rounded bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700">Connected</span>
                        )}
                        <span className="text-sm font-semibold text-gray-900">{status.google_email || 'Google Drive'}</span>
                        {filesSource && (
                            <span className={`rounded px-2 py-0.5 text-xs ${filesSource === 'live' ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-600'}`}>
                                {filesSource === 'live' ? 'Live API' : 'DB Cache'}
                            </span>
                        )}
                        {isLocked && (
                            <span className="rounded bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800">
                                Locked to {status.default_folder_name}
                            </span>
                        )}
                    </div>
                    <p className="mt-0.5 text-xs text-gray-500">
                        Folder & file metadata is cached in DB (files are never copied).
                        {filesSyncedAt ? ` · Synced ${new Date(filesSyncedAt).toLocaleString()}` : ''}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {status.default_folder_id && (
                        <button
                            onClick={() => {
                                if (isLocked) {
                                    setUnlockError('');
                                    setUnlockPassword('');
                                    setShowUnlockModal(true);
                                } else {
                                    toggleLockMut.mutate({ locked: true });
                                }
                            }}
                            disabled={toggleLockMut.isPending}
                            className={`rounded-lg border px-3 py-1.5 text-xs font-medium ${
                                isLocked
                                    ? 'border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100'
                                    : 'border-gray-200 text-gray-700 hover:bg-gray-50'
                            }`}
                        >
                            {isLocked ? 'Unlock folder' : 'Lock to default folder'}
                        </button>
                    )}
                    <button
                        onClick={() => refreshMut.mutate()}
                        disabled={refreshMut.isPending}
                        className="btn btn-sm btn-primary"
                    >
                        {refreshMut.isPending ? 'Refreshing…' : 'Refresh from Drive'}
                    </button>
                    {needsReconnect && (
                        <button
                            onClick={handleConnect}
                            disabled={connecting}
                            className="btn btn-sm btn-primary"
                        >
                            {connecting ? 'Redirecting…' : 'Reconnect Google Drive'}
                        </button>
                    )}
                    {!isLocked && (
                        <>
                            <button
                                onClick={handleConnect}
                                disabled={connecting}
                                className="btn btn-sm btn-secondary"
                            >
                                Switch Account
                            </button>
                            <button
                                onClick={() => disconnectMut.mutate()}
                                disabled={disconnectMut.isPending}
                                className="btn btn-sm btn-danger"
                            >
                                Disconnect
                            </button>
                        </>
                    )}
                </div>
            </div>

            {needsReconnect && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900">
                    <div>
                        <div className="font-semibold">Google Drive Token Expired</div>
                        <p className="mt-0.5 text-amber-800">{reconnectMessage}</p>
                    </div>
                    <button
                        type="button"
                        onClick={handleConnect}
                        disabled={connecting}
                        className="btn btn-sm btn-primary"
                    >
                        {connecting ? 'Redirecting to Google…' : 'Reconnect Google Drive'}
                    </button>
                </div>
            )}

            {/* Favorite Folders Bar */}
            {!isLocked && (
                <div className="flex flex-wrap items-center gap-2 card px-4 py-3 shadow-sm">
                    <span className="text-xs font-semibold text-gray-500">Favorite Folders:</span>
                    <button
                        onClick={() => jumpToFavorite(null)}
                        className={`rounded-lg px-2.5 py-1 text-xs font-medium ${
                            currentFolder.id === null
                                ? 'bg-indigo-600 text-white'
                                : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                        }`}
                    >
                        My Drive
                    </button>
                    {favorites.map((fav) => (
                        <div key={fav.id} className="inline-flex items-center overflow-hidden rounded-lg border border-gray-200">
                            <button
                                onClick={() => jumpToFavorite(fav)}
                                className={`px-2.5 py-1 text-xs font-medium ${
                                    currentFolder.id === fav.id
                                        ? 'bg-indigo-600 text-white'
                                        : 'bg-white text-gray-700 hover:bg-gray-50'
                                }`}
                            >
                                {isDefault(fav.id) ? '★ ' : ''}
                                {fav.name}
                            </button>
                            {!isDefault(fav.id) && (
                                <button
                                    onClick={() => setDefaultMut.mutate({ folderId: fav.id, folderName: fav.name })}
                                    title="Make default folder"
                                    className="border-l border-gray-200 bg-gray-50 px-1.5 py-1 text-xs text-gray-500 hover:bg-indigo-50 hover:text-indigo-700"
                                >
                                    Default
                                </button>
                            )}
                            <button
                                onClick={() => toggleFavMut.mutate({ folderId: fav.id, folderName: fav.name })}
                                title="Remove from favorites"
                                className="border-l border-gray-200 bg-gray-50 px-1.5 py-1 text-xs text-gray-400 hover:bg-red-50 hover:text-red-600"
                            >
                                ×
                            </button>
                        </div>
                    ))}
                    {favorites.length === 0 && (
                        <span className="text-xs text-gray-500">
                            Star any folder below to pin it here & set it as your default view.
                        </span>
                    )}
                </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3 card p-4">
                <div className="flex flex-wrap items-center gap-1 text-sm">
                    {breadcrumbs.map((b, idx) => (
                        <span key={b.id || 'root'} className="flex items-center gap-1">
                            {idx > 0 && <span className="text-gray-500">/</span>}
                            <button
                                onClick={() => {
                                    setSearch('');
                                    setBreadcrumbs(breadcrumbs.slice(0, idx + 1));
                                }}
                                className={`rounded px-1.5 py-0.5 text-xs ${
                                    idx === breadcrumbs.length - 1
                                        ? 'font-semibold text-gray-900'
                                        : 'text-indigo-600 hover:underline'
                                }`}
                            >
                                {b.name}
                            </button>
                        </span>
                    ))}
                    {currentFolder.id && !isLocked && (
                        <div className="ml-2 flex items-center gap-1.5">
                            <button
                                onClick={() =>
                                    toggleFavMut.mutate({ folderId: currentFolder.id, folderName: currentFolder.name })
                                }
                                className={`rounded border px-2 py-0.5 text-xs ${
                                    isFav(currentFolder.id)
                                        ? 'border-amber-300 bg-amber-50 text-amber-800'
                                        : 'border-gray-200 text-gray-600 hover:bg-gray-50'
                                }`}
                            >
                                {isFav(currentFolder.id) ? '★ Favorited' : '☆ Favorite'}
                            </button>
                            <button
                                onClick={() =>
                                    setDefaultMut.mutate(
                                        isDefault(currentFolder.id)
                                            ? { folderId: null, folderName: null }
                                            : { folderId: currentFolder.id, folderName: currentFolder.name }
                                    )
                                }
                                className={`rounded border px-2 py-0.5 text-xs ${
                                    isDefault(currentFolder.id)
                                        ? 'border-indigo-300 bg-indigo-50 text-indigo-700'
                                        : 'border-gray-200 text-gray-600 hover:bg-gray-50'
                                }`}
                            >
                                {isDefault(currentFolder.id) ? 'Default Folder ✓' : 'Set as Default'}
                            </button>
                        </div>
                    )}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {!needsLockSetup && (
                        <>
                            <button
                                type="button"
                                onClick={() => {
                                    setActionError('');
                                    setShowNewFolder((v) => !v);
                                }}
                                className="btn btn-sm btn-secondary"
                            >
                                + New Folder
                            </button>
                            <button
                                type="button"
                                disabled={uploadFileMut.isPending}
                                onClick={() => fileInputRef.current?.click()}
                                className="btn btn-sm btn-primary"
                            >
                                {uploadFileMut.isPending ? 'Uploading…' : '↑ Upload File'}
                            </button>
                            <input
                                ref={fileInputRef}
                                type="file"
                                accept="video/*,image/*"
                                className="hidden"
                                onChange={(e) => {
                                    const file = e.target.files?.[0];
                                    if (file) {
                                        uploadFileMut.mutate(file);
                                        e.target.value = '';
                                    }
                                }}
                            />
                            <input
                                type="search"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Search files across Drive…"
                                className="control w-full sm:w-56"
                            />
                        </>
                    )}
                    {needsLockSetup && currentFolder.id && (
                        <button
                            type="button"
                            disabled={setDefaultMut.isPending}
                            onClick={() => setDefaultMut.mutate({ folderId: currentFolder.id, folderName: currentFolder.name })}
                            className="btn btn-sm btn-primary"
                        >
                            {setDefaultMut.isPending ? 'Locking…' : `Lock "${currentFolder.name}"`}
                        </button>
                    )}
                </div>
            </div>

            {needsLockSetup && (
                <div className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900">
                    <div className="font-semibold">Mandatory Google Drive Lock Required</div>
                    <p className="mt-1 text-amber-800">
                        All Google Drive features (browsing media, uploads, folder management, content attachments, MCP tools, and publishing) are disabled until you select and lock a folder below.
                    </p>
                </div>
            )}

            {showNewFolder && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (newFolderName.trim()) createFolderMut.mutate();
                    }}
                    className="flex flex-wrap items-center gap-2 rounded-xl border border-indigo-200 bg-indigo-50/60 p-3"
                >
                    <input
                        type="text"
                        autoFocus
                        value={newFolderName}
                        onChange={(e) => setNewFolderName(e.target.value)}
                        placeholder={`New folder inside ${currentFolder.name}…`}
                        className="control min-w-0 flex-1"
                    />
                    <button
                        type="submit"
                        disabled={!newFolderName.trim() || createFolderMut.isPending}
                        className="btn btn-sm btn-primary"
                    >
                        {createFolderMut.isPending ? 'Creating…' : 'Create Folder'}
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            setShowNewFolder(false);
                            setNewFolderName('');
                        }}
                        className="btn btn-sm btn-secondary"
                    >
                        Cancel
                    </button>
                </form>
            )}

            {actionError && (
                <div className="rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-700">
                    {actionError}
                </div>
            )}

            {filesError && (
                <div className="rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-700">
                    {filesError.response?.data?.message || 'Unable to load Google Drive files.'}
                </div>
            )}

            {filesLoading ? (
                <div className="card p-6 text-sm text-gray-500">Loading Drive files…</div>
            ) : files.length === 0 ? (
                <div className="card p-6 text-sm text-gray-500">
                    No folders, videos, or images found here.
                </div>
            ) : (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {files.map((file) => (
                        <div
                            key={file.id}
                            className="flex flex-col justify-between card p-4"
                        >
                            <div>
                                {file.thumbnail_url && !file.is_folder && (
                                    <img
                                        src={file.thumbnail_url}
                                        alt=""
                                        className="mb-2.5 aspect-video w-full rounded-lg border object-cover"
                                    />
                                )}
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <div className="flex items-center gap-1.5">
                                            <span className="text-sm">
                                                <Icon name={file.is_folder ? 'folder' : file.is_video ? 'film' : 'image'} className="h-4 w-4 text-gray-500" />
                                            </span>
                                            {file.is_folder ? (
                                                <button
                                                    onClick={() => {
                                                        setSearch('');
                                                        setBreadcrumbs([...breadcrumbs, { id: file.id, name: file.name }]);
                                                    }}
                                                    className="truncate text-sm font-semibold text-indigo-700 hover:underline"
                                                >
                                                    {file.name}
                                                </button>
                                            ) : (
                                                <span className="truncate text-sm font-semibold text-gray-900">{file.name}</span>
                                            )}
                                        </div>
                                        <p className="mt-1 text-xs text-gray-500">
                                            {file.is_folder ? 'Folder' : formatBytes(file.size)}
                                            {file.modified_time ? ` · ${new Date(file.modified_time).toLocaleDateString()}` : ''}
                                        </p>
                                    </div>
                                    {file.web_view_url && (
                                        <a
                                            href={file.web_view_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="text-xs text-gray-400 hover:text-gray-600"
                                            title="Open in Google Drive"
                                        >
<Icon name="external" />
                                        </a>
                                    )}
                                </div>
                            </div>

                            {file.is_folder ? (
                                needsLockSetup ? (
                                    <div className="mt-3 flex flex-wrap gap-2 border-t border-gray-100 pt-3">
                                        <button
                                            type="button"
                                            disabled={setDefaultMut.isPending}
                                            onClick={() => setDefaultMut.mutate({ folderId: file.id, folderName: file.name })}
                                            className="btn btn-sm btn-primary"
                                        >
                                            Lock This Folder
                                        </button>
                                    </div>
                                ) : (
                                <div className="mt-3 flex flex-wrap gap-1.5 border-t border-gray-100 pt-3">
                                    {!isLocked && (
                                        <>
                                            <button
                                                onClick={() => toggleFavMut.mutate({ folderId: file.id, folderName: file.name })}
                                                className={`rounded-lg border px-2.5 py-1 text-xs font-medium ${
                                                    isFav(file.id)
                                                        ? 'border-amber-300 bg-amber-50 text-amber-800'
                                                        : 'border-gray-200 text-gray-600 hover:bg-gray-50'
                                                }`}
                                            >
                                                {isFav(file.id) ? '★ Favorited' : '☆ Favorite'}
                                            </button>
                                            <button
                                                onClick={() =>
                                                    setDefaultMut.mutate(
                                                        isDefault(file.id)
                                                            ? { folderId: null, folderName: null }
                                                            : { folderId: file.id, folderName: file.name }
                                                    )
                                                }
                                                className={`rounded-lg border px-2.5 py-1 text-xs font-medium ${
                                                    isDefault(file.id)
                                                        ? 'border-indigo-300 bg-indigo-50 text-indigo-700'
                                                        : 'border-gray-200 text-gray-600 hover:bg-gray-50'
                                                }`}
                                            >
                                                {isDefault(file.id) ? 'Default ✓' : 'Set Default'}
                                            </button>
                                        </>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setRenamingFile(file);
                                            setRenameValue(file.name);
                                        }}
                                        className="btn btn-sm btn-secondary"
                                    >
                                        Rename
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setMovingFile(file)}
                                        className="btn btn-sm btn-secondary"
                                    >
                                        Move
                                    </button>
                                    <button
                                        type="button"
                                        disabled={deleteMut.isPending}
                                        onClick={() => {
                                            if (window.confirm(`Move folder "${file.name}" to Google Drive Trash?`)) {
                                                deleteMut.mutate(file.id);
                                            }
                                        }}
                                        className="btn btn-sm btn-danger"
                                    >
                                        Trash
                                    </button>
                                </div>
                                )
                            ) : (
                                <div className="mt-3 flex flex-wrap gap-1.5 border-t border-gray-100 pt-3">
                                    {file.is_video && (
                                        <button
                                            onClick={() => onImportVideo(file)}
                                            className="btn btn-sm btn-primary"
                                        >
                                            Import Video to Content
                                        </button>
                                    )}
                                    {file.is_image && (
                                        <button
                                            onClick={() => onAttachThumbnail(file)}
                                            className="btn btn-sm btn-secondary"
                                        >
                                            Use as Thumbnail
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setRenamingFile(file);
                                            setRenameValue(file.name);
                                        }}
                                        className="btn btn-sm btn-secondary"
                                    >
                                        Rename
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setMovingFile(file)}
                                        className="btn btn-sm btn-secondary"
                                    >
                                        Move
                                    </button>
                                    <button
                                        type="button"
                                        disabled={deleteMut.isPending}
                                        onClick={() => {
                                            if (window.confirm(`Move "${file.name}" to Google Drive Trash?`)) {
                                                deleteMut.mutate(file.id);
                                            }
                                        }}
                                        className="btn btn-sm btn-danger"
                                    >
                                        Trash
                                    </button>
                                </div>
                            )}
                        </div>
                    ))}
                </div>
            )}

            {showUnlockModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/45 p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            toggleLockMut.mutate({ locked: false, password: unlockPassword });
                        }}
                        className="w-full max-w-sm rounded-2xl bg-white p-5 shadow-xl space-y-4"
                    >
                        <div>
                            <h3 className="text-base font-semibold text-gray-900">Unlock Google Drive Folder</h3>
                            <p className="mt-1 text-xs text-gray-500">
                                Enter your LeadSetu portal password to unlock access beyond {status.default_folder_name}.
                            </p>
                        </div>

                        {unlockError && (
                            <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                                {unlockError}
                            </div>
                        )}

                        <input
                            type="password"
                            required
                            autoFocus
                            value={unlockPassword}
                            onChange={(e) => setUnlockPassword(e.target.value)}
                            placeholder="Portal password"
                            className="control w-full"
                        />

                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShowUnlockModal(false)}
                                className="btn btn-sm btn-secondary"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={toggleLockMut.isPending}
                                className="btn btn-sm btn-primary"
                            >
                                {toggleLockMut.isPending ? 'Verifying…' : 'Unlock'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
            {renamingFile && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/45 p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (renameValue.trim()) renameMut.mutate();
                        }}
                        className="w-full max-w-sm rounded-2xl bg-white p-5 shadow-xl space-y-4"
                    >
                        <h3 className="text-base font-semibold text-gray-900">Rename {renamingFile.is_folder ? 'Folder' : 'File'}</h3>
                        <input
                            type="text"
                            required
                            autoFocus
                            value={renameValue}
                            onChange={(e) => setRenameValue(e.target.value)}
                            className="control w-full"
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setRenamingFile(null)}
                                className="btn btn-sm btn-secondary"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={!renameValue.trim() || renameMut.isPending}
                                className="btn btn-sm btn-primary"
                            >
                                {renameMut.isPending ? 'Saving…' : 'Save Name'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {movingFile && (
                <DriveFilePickerModal
                    mode="folder"
                    onClose={() => setMovingFile(null)}
                    onSelect={(targetFolder) => {
                        moveMut.mutate({ fileId: movingFile.id, targetFolderId: targetFolder.id });
                    }}
                />
            )}
        </div>
    );
}
