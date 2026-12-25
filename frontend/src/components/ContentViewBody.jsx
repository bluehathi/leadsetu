import { useState } from 'react';
import { Link } from 'react-router-dom';
import PlatformPreviewCard from './PlatformPreviewCard';
import Icon from './icons';
import { Badge, Notice, PlatformTag, scoreTone } from './studio';

const POST_STATUS_LABELS = {
    idea: 'Idea',
    competitor_idea: 'Competitor Idea',
    draft: 'Draft',
    scheduled: 'Scheduled',
    published: 'Published',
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

function CopyButton({ text, label = 'Copy' }) {
    const [copied, setCopied] = useState(false);
    if (!text) return null;

    const handleCopy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        } catch {
            // ignore clipboard errors
        }
    };

    return (
        <button
            type="button"
            onClick={handleCopy}
            className="btn btn-sm btn-ghost -my-1"
        >
            <Icon name={copied ? 'check' : 'copy'} />{copied ? 'Copied' : label}
        </button>
    );
}

export default function ContentViewBody({
    item,
    workspaceTz = 'Asia/Kolkata',
    fullPage = false,
    canManage = false,
    onApproveScript = null,
    approvingScript = false,
    hideAlerts = false,
}) {
    if (!item) return null;

    const thumbUrl = item.drive_thumbnail_meta?.thumbnail_url || item.thumbnail_url || null;
    const tags = Array.isArray(item.tags) ? item.tags : [];
    const hashtags = Array.isArray(item.hashtags) ? item.hashtags : [];
    const slides = Array.isArray(item.drive_media) ? item.drive_media : [];
    const assets = item.production_assets || null;
    const seoBreakdown = Array.isArray(item.seo_breakdown) ? item.seo_breakdown : [];
    const videoId = item.platform === 'youtube' ? item.youtube_video_id : item.platform === 'instagram' ? item.instagram_media_id : null;

    const formatTime = (iso) => {
        if (!iso) return null;
        try {
            return new Intl.DateTimeFormat('en-IN', {
                timeZone: workspaceTz,
                dateStyle: 'medium',
                timeStyle: 'short',
            }).format(new Date(iso));
        } catch {
            return new Date(iso).toLocaleString();
        }
    };

    const previewForm = {
        platform: item.platform,
        content_type: item.content_type,
        title: item.title || '',
        description: item.description || '',
        tagsText: tags.join(', '),
        hashtagsText: hashtags.join(' '),
        contains_ai_content: Boolean(item.contains_ai_content),
        drive_file_name: item.drive_file_name || null,
        drive_thumbnail_name: item.drive_thumbnail_meta?.name || null,
    };

    const mainSection = (
        <div className="space-y-4">
            {/* Title & Badges */}
            <div className="space-y-2">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <PlatformTag platform={item.platform} />
                    <span className="text-xs capitalize text-gray-600">{item.content_type}</span>
                    <span className="text-xs tabular-nums text-gray-500">#{item.id}</span>
                    <Badge tone={item.status === 'published' ? 'success' : item.status === 'scheduled' ? 'accent' : 'neutral'}>{POST_STATUS_LABELS[item.status] || item.status}</Badge>
                    <Badge tone={scoreTone(item.seo_score || 0)}>SEO {item.seo_score || 0}/100</Badge>
                    {item.contains_ai_content && <Badge icon="sparkle">AI label</Badge>}
                    {item.platform === 'instagram' && item.is_trial_reel && (
                        <Badge icon="flask">Trial reel ({item.trial_graduation_strategy === 'MANUAL' ? 'manual' : 'auto'})</Badge>
                    )}
                </div>

                <h2 className={`${fullPage ? 'text-xl sm:text-2xl' : 'text-xl'} font-semibold text-gray-900 break-words`}>
                    {item.title}
                </h2>

                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500">
                    {item.account && (
                        <span>
                            {item.account.account_name} ({item.account.handle})
                        </span>
                    )}
                    {item.target_keyword && (
                        <span>
                            Keyword: <strong className="text-gray-700">{item.target_keyword}</strong>
                        </span>
                    )}
                    {item.scheduled_at && (
                        <span>
                            Scheduled: <strong className="text-gray-700">{formatTime(item.scheduled_at)}</strong> ({workspaceTz})
                        </span>
                    )}
                    {item.published_at && (
                        <span>
                            Published: <strong className="text-green-700">{formatTime(item.published_at)}</strong> ({workspaceTz})
                        </span>
                    )}
                </div>
            </div>

            {/* Publish / Pre-Publish Alerts */}
            {!hideAlerts && item.publish_error && (
                <Notice tone="danger"><strong>Publish error:</strong> {item.publish_error}</Notice>
            )}
            {!hideAlerts && item.status === 'scheduled' && Array.isArray(item.pre_publish_issues) && item.pre_publish_issues.length > 0 && (
                <Notice tone="warning"><strong>Pre-publish check issues:</strong> {item.pre_publish_issues.join(' · ')}</Notice>
            )}
            {!hideAlerts && item.status === 'scheduled' && item.pre_publish_checked_at && (!item.pre_publish_issues || item.pre_publish_issues.length === 0) && (
                <Notice tone="success">Pre-publish check passed ({formatTime(item.pre_publish_checked_at)})</Notice>
            )}

            {/* Published Metrics */}
            {(item.status === 'published' || item.published_url || videoId) && (
                <div className="flex flex-wrap items-end gap-x-9 gap-y-3 border-t border-gray-200 pt-4">
                    {item.status === 'published' && [
                        ['Views', item.views_count || 0],
                        ['Likes', item.likes_count || 0],
                        ['Comments', item.comments_count || 0],
                        ...(item.reposts_count != null ? [['Reposts', item.reposts_count]] : []),
                    ].map(([label, value]) => (
                        <div key={label}>
                            <div className="text-xs text-gray-500">{label}</div>
                            <div className="mt-0.5 text-xl font-semibold tabular-nums text-gray-900">{value.toLocaleString()}</div>
                        </div>
                    ))}
                    <div className="ml-auto flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        {(item.published_url || item.youtube_video_id) && (
                            <a href={item.published_url || `https://www.youtube.com/watch?v=${item.youtube_video_id}`} target="_blank" rel="noreferrer" className="link inline-flex items-center gap-1">
                                View live<Icon name="external" className="h-3.5 w-3.5" />
                            </a>
                        )}
                        {videoId && item.social_account_id && (
                            <Link to={`/social/accounts/${item.social_account_id}/videos/${videoId}/analytics`} className="link">Video analytics</Link>
                        )}
                    </div>
                </div>
            )}

            {/* Internal Notes */}
            {item.notes && (
                <div className="border-t border-gray-200 pt-4">
                    <div className="mb-1 flex items-center justify-between gap-2">
                        <span className="text-sm font-semibold text-gray-900">Internal notes</span>
                        <CopyButton text={item.notes} />
                    </div>
                    <p className="whitespace-pre-line text-sm text-gray-700 break-words">{item.notes}</p>
                </div>
            )}

            {/* Hook */}
            {item.hook && (
                <div className="border-t border-gray-200 pt-4">
                    <div className="mb-1 flex items-center justify-between gap-2">
                        <span className="text-sm font-semibold text-gray-900">Opening hook</span>
                        <CopyButton text={item.hook} />
                    </div>
                    <p className="whitespace-pre-line text-sm text-gray-800 break-words">{item.hook}</p>
                </div>
            )}

            {/* Description */}
            {item.description && (
                <div className="border-t border-gray-200 pt-4">
                    <div className="mb-1 flex items-center justify-between gap-2">
                        <span className="text-sm font-semibold text-gray-900">Description</span>
                        <CopyButton text={item.description} />
                    </div>
                    <p className="whitespace-pre-line text-sm text-gray-800 break-words">{item.description}</p>
                </div>
            )}

            {/* Script */}
            {item.script && (
                <div className="border-t border-gray-200 pt-4">
                    <div className="mb-1 flex items-center justify-between gap-2">
                        <span className="text-sm font-semibold text-gray-900">Script</span>
                        <CopyButton text={item.script} />
                    </div>
                    <p className="whitespace-pre-line text-sm text-gray-800 break-words">{item.script}</p>
                </div>
            )}

            {/* First Comment */}
            {item.first_comment && (
                <div className="border-t border-gray-200 pt-4">
                    <div className="mb-1 flex items-center justify-between gap-2">
                        <span className="text-sm font-semibold text-gray-900">
                            First comment {item.first_comment_id ? '(posted)' : item.pin_first_comment ? '(pin intent)' : ''}
                        </span>
                        <CopyButton text={item.first_comment} />
                    </div>
                    <p className="whitespace-pre-line text-sm text-gray-800 break-words">{item.first_comment}</p>
                    {item.first_comment_error && (
                        <p className="mt-1.5 text-xs text-amber-700">{item.first_comment_error}</p>
                    )}
                </div>
            )}

            {/* Tags & Hashtags */}
            {(tags.length > 0 || hashtags.length > 0) && (
                <div className="grid gap-3 sm:grid-cols-2">
                    {tags.length > 0 && (
                        <div className="border-t border-gray-200 pt-4">
                            <div className="mb-2 flex items-center justify-between gap-2">
                                <span className="text-sm font-semibold text-gray-900">Tags ({tags.length})</span>
                                <CopyButton text={tags.join(', ')} />
                            </div>
                            <div className="flex flex-wrap gap-1.5">
                                {tags.map((t) => (
                                    <span key={t} className="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs text-gray-700">
                                        {t}
                                    </span>
                                ))}
                            </div>
                        </div>
                    )}
                    {hashtags.length > 0 && (
                        <div className="border-t border-gray-200 pt-4">
                            <div className="mb-2 flex items-center justify-between gap-2">
                                <span className="text-sm font-semibold text-gray-900">Hashtags ({hashtags.length})</span>
                                <CopyButton text={hashtags.join(' ')} />
                            </div>
                            <div className="flex flex-wrap gap-1.5">
                                {hashtags.map((h) => (
                                    <span key={h} className="rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs text-indigo-700">
                                        {h}
                                    </span>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            )}

            {/* Drive Assets & Media */}
            <div className="space-y-3 border-t border-gray-200 pt-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="text-sm font-semibold text-gray-900">Drive files</span>
                    {assets && (
                        <div className="flex flex-wrap gap-1.5 text-xs">
                            <span className={`rounded px-1.5 py-0.5 ${assets.has_script ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                {assets.has_script ? '✓' : '–'} Script
                            </span>
                            <span className={`rounded px-1.5 py-0.5 ${assets.has_audio ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                {assets.has_audio ? '✓' : '–'} Audio
                            </span>
                            <span className={`rounded px-1.5 py-0.5 ${assets.has_video ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                {assets.has_video ? '✓' : '–'} Video
                            </span>
                            <span className={`rounded px-1.5 py-0.5 ${assets.has_thumbnail ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                                {assets.has_thumbnail ? '✓' : '–'} Thumbnail
                            </span>
                        </div>
                    )}
                </div>

                {item.drive_folder_id && (
                    <div className="text-xs text-gray-600">
                        Folder:{' '}
                        <a
                            href={`https://drive.google.com/drive/folders/${item.drive_folder_id}`}
                            target="_blank"
                            rel="noreferrer"
                            className="font-medium underline"
                        >
                            {item.drive_folder_name || item.drive_folder_id}
                        </a>
                    </div>
                )}

                {item.drive_file_id && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-gray-100 px-3 py-2 text-xs text-gray-800">
                        <span className="truncate font-medium">{item.drive_file_name || item.drive_file_id}</span>
                        {item.drive_file_url && (
                            <a href={item.drive_file_url} target="_blank" rel="noreferrer" className="link">
                                Open in Drive
                            </a>
                        )}
                    </div>
                )}

                {(thumbUrl || item.drive_thumbnail_file_id) && (
                    <div className="flex flex-wrap items-center gap-3 rounded-lg bg-gray-100 p-2.5 text-xs text-gray-800">
                        {thumbUrl && (
                            <img
                                src={thumbUrl}
                                alt="Thumbnail preview"
                                className="h-20 w-36 shrink-0 rounded border border-gray-200 bg-white object-cover"
                            />
                        )}
                        <div className="min-w-0 flex-1 space-y-1">
                            <div className="truncate font-medium">
                                {item.drive_thumbnail_meta?.name || 'Thumbnail'}
                            </div>
                            <div className="flex flex-wrap items-center gap-2 text-xs text-gray-600">
                                {item.drive_thumbnail_meta?.mime_type && (
                                    <span className="uppercase">{item.drive_thumbnail_meta.mime_type.replace('image/', '')}</span>
                                )}
                                {formatFileBytes(item.drive_thumbnail_meta?.size) && (
                                    <span>{formatFileBytes(item.drive_thumbnail_meta.size)}</span>
                                )}
                                {item.drive_thumbnail_meta?.web_view_url && (
                                    <a
                                        href={item.drive_thumbnail_meta.web_view_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="underline"
                                    >
                                        Open in Drive
                                    </a>
                                )}
                            </div>
                            {item.thumbnail_status === 'uploaded' && (
                                <span className="inline-block rounded bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">
                                    Thumbnail applied
                                </span>
                            )}
                            {item.thumbnail_status === 'ignored_on_short' && (
                                <span className="inline-block rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                                    Sent (Shorts use video frame)
                                </span>
                            )}
                            {item.thumbnail_status === 'failed' && (
                                <span className="inline-block rounded bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700">
                                    Thumbnail failed: {item.thumbnail_error || 'Upload error'}
                                </span>
                            )}
                        </div>
                    </div>
                )}

                {slides.length > 0 && (
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        {slides.map((s, idx) => (
                            <div key={s.id || idx} className="overflow-hidden rounded-lg border border-gray-200 bg-gray-50 p-1.5 text-xs">
                                {s.thumbnail_url && (
                                    <img src={s.thumbnail_url} alt="" className="mb-1 h-20 w-full rounded object-cover" />
                                )}
                                <div className="truncate text-gray-700">
                                    {idx + 1}. {s.name || s.id}
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                {!item.drive_folder_id && !item.drive_file_id && !thumbUrl && slides.length === 0 && (
                    <p className="text-xs text-gray-500">No Google Drive files attached yet.</p>
                )}
            </div>
        </div>
    );

    const sideSection = (
        <div className="space-y-4">
            <PlatformPreviewCard form={previewForm} account={item.account} />

            {seoBreakdown.length > 0 && (
                <div className="card p-3.5 space-y-2">
                    <div className="flex items-center justify-between">
                        <span className="text-sm font-semibold text-gray-900">SEO breakdown</span>
                        <Badge tone={scoreTone(item.seo_score || 0)}>{item.seo_score || 0}/100</Badge>
                    </div>
                    <div className="divide-y divide-gray-100">
                        {seoBreakdown.map((b, i) => (
                            <div key={b.key || b.label || i} className="flex items-center justify-between gap-2 py-1.5 text-xs">
                                <span className="flex items-center gap-1.5 text-gray-700">
                                    <span className={b.passed ? 'text-green-600' : 'text-red-500'}>
                                        <Icon name={b.passed ? 'check' : 'close'} className="h-3.5 w-3.5" title={b.passed ? 'Passed' : 'Missing'} />
                                    </span>
                                    {b.label}
                                </span>
                                {b.points !== undefined && (
                                    <span className="text-xs text-gray-500">
                                        {b.passed ? `+${b.points}` : `0/${b.points}`}
                                    </span>
                                )}
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );

    if (fullPage) {
        return (
            <div className="grid gap-6 lg:grid-cols-3">
                <div className="lg:col-span-2">{mainSection}</div>
                <div>{sideSection}</div>
            </div>
        );
    }

    return (
        <div className="space-y-4">
            {mainSection}
            {sideSection}
        </div>
    );
}
