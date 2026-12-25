<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Contact;
use App\Models\GoogleDriveConnection;
use App\Models\GoogleDriveFile;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\SocialAccount;
use App\Models\SocialBrand;
use App\Models\SocialCompetitor;
use App\Models\SocialContent;
use App\Models\SocialStory;
use App\Models\SocialVideoAnalytic;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use InvalidArgumentException;

class McpServerService
{
    public function __construct(
        protected SocialOAuthSyncService $socialSync,
        protected GoogleDriveService $driveService,
        protected SocialPublishService $publisher,
        protected SocialGrowthService $growthService,
        protected ActivityLogService $audit,
        protected VideoRetentionService $retentionService,
        protected CompetitorSyncService $competitorSync,
        protected McpGrowthToolsService $growthTools,
        protected ProductionStageService $stageService,
        protected SocialStoryService $storyService,
    ) {
    }

    /**
     * MCP tool definitions exposed to authenticated AI agents based on token scopes.
     */
    public function tools(array $scopes = ['readonly']): array
    {
        $tools = [
            [
                'name' => 'get_workspace_summary',
                'description' => 'Get read-only summary counts for the LeadSetu workspace (leads, contacts, companies, invoices, social channels, planned content, and cached Drive files).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'list_leads',
                'description' => 'List CRM leads in the workspace (read-only).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'description' => 'Filter by status (new, contacted, qualified, unqualified, lost, won)'],
                        'search' => ['type' => 'string', 'description' => 'Search by name, email, or company'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows to return (1-100, default 25)'],
                    ],
                ],
            ],
            [
                'name' => 'list_contacts',
                'description' => 'List CRM contacts in the workspace (read-only).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'search' => ['type' => 'string', 'description' => 'Search by name or email'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows to return (1-100, default 25)'],
                    ],
                ],
            ],
            [
                'name' => 'list_companies',
                'description' => 'List companies/customers in the workspace (read-only).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'search' => ['type' => 'string', 'description' => 'Search by company name'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows to return (1-100, default 25)'],
                    ],
                ],
            ],
            [
                'name' => 'list_invoices',
                'description' => 'List billing invoices in the workspace (read-only).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'description' => 'Filter by invoice status'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows to return (1-100, default 25)'],
                    ],
                ],
            ],
            [
                'name' => 'get_growth_overview',
                'description' => 'Get overall Growth Studio summary across all channels (total accounts, YT/IG/FB breakdown, total followers, total views, avg SEO score, open ideas, scheduled & published counts).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'platform' => ['type' => 'string', 'description' => 'Optional filter: youtube, instagram, facebook'],
                    ],
                ],
            ],
            [
                'name' => 'list_social_brands',
                'description' => 'List Social Brands that group YouTube, Instagram, and Facebook channels together (e.g. Krishna Motivation).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'get_brand_analytics',
                'description' => 'Get combined analytics for a Social Brand across its YouTube, Instagram, and Facebook channels (reads DB cache by default, or pass refresh=true to sync live).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'brand_id' => ['type' => 'integer', 'description' => 'SocialBrand ID from list_social_brands'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to fetch live analytics from connected platforms and refresh DB cache'],
                    ],
                    'required' => ['brand_id'],
                ],
            ],
            [
                'name' => 'list_social_accounts',
                'description' => 'List connected YouTube and Instagram accounts with summary metrics (read-only).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'platform' => ['type' => 'string', 'description' => 'Optional filter: youtube or instagram'],
                    ],
                ],
            ],
            [
                'name' => 'get_channel_analytics',
                'description' => 'Get channel analytics (subscribers, views, 28-day watch time, traffic sources, recent uploads) for a social account (reads DB cache by default, or pass refresh=true to sync live).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'account_id' => ['type' => 'integer', 'description' => 'SocialAccount ID from list_social_accounts'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to fetch live channel analytics and refresh DB cache'],
                    ],
                    'required' => ['account_id'],
                ],
            ],
            [
                'name' => 'get_video_analytics',
                'description' => 'Get per-video analytics (views, likes, comments, SEO score, tags, 28-day trends) for a video/post (reads DB cache by default, or pass refresh=true to sync live).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'account_id' => ['type' => 'integer', 'description' => 'SocialAccount ID'],
                        'video_id' => ['type' => 'string', 'description' => 'YouTube video ID or platform media ID'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to fetch live video analytics and refresh DB cache'],
                    ],
                    'required' => ['account_id', 'video_id'],
                ],
            ],
            [
                'name' => 'get_video_retention',
                'description' => 'Get audience retention data for a YouTube video (100-point second-by-second curve + top 3 biggest drop seconds) or Instagram Reel (reels_skip_rate, avg_watch_time, total_watch_time, completion_ratio, plus the retention graph if one was saved with save_reel_retention_curve). Reads DB cache by default, or pass refresh=true to sync live.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'account_id' => ['type' => 'integer', 'description' => 'SocialAccount ID'],
                        'video_id' => ['type' => 'string', 'description' => 'YouTube video ID or Instagram media ID'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to fetch live retention from YouTube Analytics / Instagram Insights and refresh DB cache'],
                    ],
                    'required' => ['account_id', 'video_id'],
                ],
            ],
            [
                'name' => 'list_stories',
                'description' => 'List Stories (videos being produced across multiple platform posts) with their production stage (script, voiceover, video, thumbnail, ready, published, hold, dropped), suggested stage, series, labels, Drive folder, total_views, total_likes, platforms_live, and platform_statuses. Supports filtering by published stories missing on a platform and sorting by total_views.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'brand_id' => ['type' => 'integer', 'description' => 'Filter by SocialBrand ID from list_social_brands'],
                        'production_stage' => ['type' => 'string', 'description' => 'Filter by production stage: script, voiceover, video, thumbnail, ready, published, hold, dropped'],
                        'missing_platform' => ['type' => 'string', 'description' => 'Filter published stories that are not yet live on this platform: instagram, facebook, youtube'],
                        'series' => ['type' => 'string', 'description' => 'Filter by exact series name'],
                        'label' => ['type' => 'string', 'description' => 'Filter by label (e.g. "3D", "loyalty")'],
                        'sort' => ['type' => 'string', 'description' => 'Sort order: newest (default) or total_views'],
                        'search' => ['type' => 'string', 'description' => 'Search by story title, series, or notes'],
                        'page' => ['type' => 'integer', 'description' => 'Page number (1-indexed, default 1)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows per page (1-100, default 25)'],
                    ],
                ],
            ],
            [
                'name' => 'get_story',
                'description' => 'Get full details of one Story: metadata, linked Drive folder files (videos, thumbnails, audio, scripts, and ignored files like publish/hooks/sfx_only/final_audio), suggested production stage, and all linked platform posts.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'story_id' => ['type' => 'integer', 'description' => 'SocialStory ID from list_stories'],
                    ],
                    'required' => ['story_id'],
                ],
            ],
            [
                'name' => 'list_content_planner',
                'description' => 'List Growth Studio Content Planner items (ideas, drafts, scheduled, published) with channel/brand/platform/story/production_stage filters, search, and pagination. Posts linked to a story also return story_id, story_title, and story_stage.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'social_account_id' => ['type' => 'integer', 'description' => 'Filter by SocialAccount ID from list_social_accounts'],
                        'brand_id' => ['type' => 'integer', 'description' => 'Filter by SocialBrand ID from list_social_brands'],
                        'story_id' => ['type' => 'integer', 'description' => 'Filter by SocialStory ID from list_stories'],
                        'platform' => ['type' => 'string', 'description' => 'Filter by platform: youtube, instagram, facebook'],
                        'status' => ['type' => 'string', 'description' => 'Filter by stage: idea, competitor_idea, draft, scheduled, published'],
                        'production_stage' => ['type' => 'string', 'description' => 'Filter by production stage (uses story stage when linked to a story): script, voiceover, video, thumbnail, ready, hold, dropped'],
                        'search' => ['type' => 'string', 'description' => 'Search by title or target keyword'],
                        'page' => ['type' => 'integer', 'description' => 'Page number (1-indexed, default 1)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows per page (1-100, default 25)'],
                    ],
                ],
            ],
            [
                'name' => 'list_drive_files',
                'description' => 'List Google Drive folders and media files (reads DB cache by default, or pass refresh=true to sync live from Google Drive; respects folder lock if enabled).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'folder_id' => ['type' => 'string', 'description' => 'Optional Google Drive folder ID'],
                        'search' => ['type' => 'string', 'description' => 'Optional filename search'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to fetch live files from Google Drive API and refresh cache'],
                    ],
                ],
            ],
            [
                'name' => 'get_best_posting_times',
                'description' => 'Analyze historical post performance by day-of-week and hour-of-day to recommend the best posting times for a Brand, Channel, or Platform (reads DB cache by default, or pass refresh=true to sync live first).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'brand_id' => ['type' => 'integer', 'description' => 'Optional SocialBrand ID from list_social_brands'],
                        'account_id' => ['type' => 'integer', 'description' => 'Optional SocialAccount ID from list_social_accounts'],
                        'platform' => ['type' => 'string', 'description' => 'Optional filter: youtube, instagram, facebook'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to refresh matching channels from live platform APIs before computing best posting times'],
                    ],
                ],
            ],
            [
                'name' => 'list_competitors',
                'description' => 'List tracked social competitors with followers, avg views, engagement rate, posting frequency, top video, and benchmark comparison against your own channel (reads DB cache by default, or pass refresh=true to sync live).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'platform' => ['type' => 'string', 'description' => 'Optional filter: youtube, instagram, facebook'],
                        'brand_id' => ['type' => 'integer', 'description' => 'Optional SocialBrand ID filter'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to refresh competitors from live platform APIs'],
                    ],
                ],
            ],
            [
                'name' => 'get_competitor_details',
                'description' => 'Get detailed competitor insights including recent videos/Reels, historical snapshots, and side-by-side benchmark vs your own channel (reads DB cache by default, or pass refresh=true to sync live).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'competitor_id' => ['type' => 'integer', 'description' => 'SocialCompetitor ID from list_competitors'],
                        'refresh' => ['type' => 'boolean', 'description' => 'Set true to fetch live competitor data and refresh DB cache'],
                    ],
                    'required' => ['competitor_id'],
                ],
            ],
        ];

        $tools = array_merge($tools, $this->growthTools->readTools());

        if (in_array('content:write', $scopes, true)) {
            $tools = array_merge($tools, $this->growthTools->writeTools(), [
                [
                    'name' => 'create_story',
                    'description' => 'Create a new Story representing one video/concept that can have many platform Posts (IG, FB, YT). Production stage defaults to "script". Stage "ready" requires at least one video and one thumbnail in the linked Drive folder; stage "published" does not require Drive files.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'brand_id' => ['type' => 'integer', 'description' => 'SocialBrand ID from list_social_brands'],
                            'title' => ['type' => 'string', 'description' => 'Story title'],
                            'drive_folder_id' => ['type' => 'string', 'description' => 'Optional Google Drive folder ID containing this story\'s script/audio/video/thumbnail'],
                            'production_stage' => ['type' => 'string', 'description' => 'script, voiceover, video, thumbnail, ready, published, hold, or dropped (default: script)'],
                            'notes' => ['type' => 'string', 'description' => 'Internal production notes shared across all posts of this story'],
                            'series' => ['type' => 'string', 'description' => 'Optional series name to group related stories'],
                            'labels' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional labels (e.g. ["3D", "loyalty"])'],
                        ],
                        'required' => ['brand_id', 'title'],
                    ],
                ],
                [
                    'name' => 'update_story',
                    'description' => 'Update a Story\'s title, Drive folder, production_stage (script, voiceover, video, thumbnail, ready, published, hold, dropped), notes, series, labels, or script approval. Moving to "ready" requires a video and thumbnail in Drive; moving to "published" does NOT require Drive files. Moving away from "ready" (to a stage other than "published") with scheduled posts keeps them scheduled and returns a warning.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'story_id' => ['type' => 'integer', 'description' => 'SocialStory ID from list_stories'],
                            'brand_id' => ['type' => 'integer', 'description' => 'Optional new SocialBrand ID'],
                            'title' => ['type' => 'string'],
                            'drive_folder_id' => ['type' => 'string'],
                            'production_stage' => ['type' => 'string', 'description' => 'script, voiceover, video, thumbnail, ready, published, hold, or dropped'],
                            'script_approved' => ['type' => 'boolean', 'description' => 'Set true when the user has approved the script (allows suggesting voiceover); false clears approval'],
                            'notes' => ['type' => 'string'],
                            'series' => ['type' => 'string'],
                            'labels' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['story_id'],
                    ],
                ],
                [
                    'name' => 'link_posts_to_story',
                    'description' => 'Link existing Content Planner posts to a Story (logs every change for undo). Rejects posts from a different brand. Refuses to move a post already linked to another story unless force=true. Never modifies title, caption, status, or publish date.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'story_id' => ['type' => 'integer', 'description' => 'Target SocialStory ID'],
                            'post_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'description' => 'SocialContent IDs to link'],
                            'force' => ['type' => 'boolean', 'description' => 'Allow moving a post that is already linked to another story (default false)'],
                        ],
                        'required' => ['story_id', 'post_ids'],
                    ],
                ],
                [
                    'name' => 'unlink_post_from_story',
                    'description' => 'Unlink a Content Planner post from its Story (records an undo log). Never deletes the post or changes its status, title, or publish date.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'post_id' => ['type' => 'integer', 'description' => 'SocialContent ID to unlink'],
                        ],
                        'required' => ['post_id'],
                    ],
                ],
                [
                    'name' => 'create_story_posts',
                    'description' => 'Atomically create draft platform posts (IG, FB, YT) linked to a Story. Creates drafts only — never schedules or publishes. All posts are saved or none are saved (if any account already has an unpublished post on this story or any field is invalid, the entire batch fails).',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'story_id' => ['type' => 'integer', 'description' => 'SocialStory ID from list_stories'],
                            'posts' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 20,
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'social_account_id' => ['type' => 'integer'],
                                        'content_type' => ['type' => 'string', 'description' => 'video, short, reel, post, or carousel'],
                                        'title' => ['type' => 'string'],
                                        'description' => ['type' => 'string'],
                                        'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                                        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                                        'hook' => ['type' => 'string'],
                                        'first_comment' => ['type' => 'string'],
                                        'pin_first_comment' => ['type' => 'boolean'],
                                        'is_trial_reel' => ['type' => 'boolean'],
                                        'contains_ai_content' => ['type' => 'boolean'],
                                        'drive_file_id' => ['type' => 'string'],
                                        'drive_thumbnail_file_id' => ['type' => 'string'],
                                    ],
                                    'required' => ['social_account_id', 'title'],
                                ],
                            ],
                        ],
                        'required' => ['story_id', 'posts'],
                    ],
                ],
                [
                    'name' => 'create_content_plan',
                    'description' => 'Create a new Content Planner item (idea, draft, or scheduled) with automatic SEO scoring and optional Story link or Google Drive video/thumbnail attachment.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'social_account_id' => ['type' => 'integer', 'description' => 'Target SocialAccount ID'],
                            'story_id' => ['type' => 'integer', 'description' => 'Optional SocialStory ID to link this post to a Story'],
                            'title' => ['type' => 'string', 'description' => 'Video or post title'],
                            'content_type' => ['type' => 'string', 'description' => 'video, short, reel, carousel, or post (default: video)'],
                            'target_keyword' => ['type' => 'string', 'description' => 'Primary SEO target keyword'],
                            'hook' => ['type' => 'string', 'description' => 'Opening hook (first 3-15 sec)'],
                            'description' => ['type' => 'string', 'description' => 'Video description or caption'],
                            'notes' => ['type' => 'string', 'description' => 'Internal production notes (e.g. "Part 2 waits for Part 1")'],
                            'first_comment' => ['type' => 'string', 'description' => 'Optional first comment to post automatically on publish'],
                            'pin_first_comment' => ['type' => 'boolean', 'description' => 'Whether to mark the first comment as pinned (default true)'],
                            'contains_ai_content' => ['type' => 'boolean', 'description' => 'Mark true if content is AI-generated/altered (applies YouTube Altered Content & Instagram AI Info label)'],
                            'is_trial_reel' => ['type' => 'boolean', 'description' => 'Instagram Reels only: publish as a Trial Reel (shown to non-followers first)'],
                            'trial_graduation_strategy' => ['type' => 'string', 'description' => 'Trial Reel graduation strategy: SS_PERFORMANCE (auto-graduate on performance, default) or MANUAL'],
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'List of tags'],
                            'hashtags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'List of hashtags'],
                            'status' => ['type' => 'string', 'description' => 'idea, competitor_idea, draft, or scheduled (default: draft). Only ready items can be scheduled.'],
                            'production_stage' => ['type' => 'string', 'description' => 'Production stage: script, voiceover, video, thumbnail, ready, hold, dropped (auto-detected from Drive if omitted)'],
                            'scheduled_at' => ['type' => 'string', 'description' => 'Optional schedule datetime in workspace timezone (e.g. 2026-11-28 19:00:00 or ISO 8601 with offset)'],
                            'drive_folder_id' => ['type' => 'string', 'description' => 'Optional Google Drive folder ID to link with this content'],
                            'drive_file_id' => ['type' => 'string', 'description' => 'Optional Google Drive video file ID from list_drive_files'],
                            'drive_thumbnail_file_id' => ['type' => 'string', 'description' => 'Optional Google Drive thumbnail image file ID'],
                            'drive_media_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20, 'description' => 'Google Drive file IDs in display order. For Instagram, set content_type to carousel and give 2-20 slides (JPG, PNG, WebP, MP4 or MOV). Instagram crops every slide to the shape of the first one, so use the same size for all, between 4:5 and 1.91:1. For a Facebook photo post, give 1-20 images (no videos); they replace any attached video.'],
                        ],
                        'required' => ['social_account_id', 'title'],
                    ],
                ],
                [
                    'name' => 'update_content_plan',
                    'description' => 'Update an existing Content Planner item (title, description, tags, status, schedule, or Google Drive attachments) and re-compute SEO score.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'SocialContent ID from list_content_planner'],
                            'story_id' => ['type' => ['integer', 'null'], 'description' => 'Optional SocialStory ID to link or unlink (null) this post'],
                            'title' => ['type' => 'string'],
                            'content_type' => ['type' => 'string'],
                            'target_keyword' => ['type' => 'string'],
                            'hook' => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                            'notes' => ['type' => 'string', 'description' => 'Internal production notes'],
                            'is_trial_reel' => ['type' => 'boolean'],
                            'trial_graduation_strategy' => ['type' => 'string', 'description' => 'SS_PERFORMANCE or MANUAL'],
                            'first_comment' => ['type' => 'string'],
                            'pin_first_comment' => ['type' => 'boolean'],
                            'contains_ai_content' => ['type' => 'boolean', 'description' => 'Mark true if content is AI-generated/altered'],
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'status' => ['type' => 'string', 'description' => 'idea, draft, scheduled, or published (only ready items can be scheduled)'],
                            'production_stage' => ['type' => 'string', 'description' => 'script, voiceover, video, thumbnail, ready, hold, dropped'],
                            'scheduled_at' => ['type' => 'string', 'description' => 'Schedule datetime in workspace timezone (e.g. 2026-11-28 19:00:00 or ISO 8601 with offset)'],
                            'youtube_video_id' => ['type' => 'string', 'description' => 'Optional live YouTube video ID to link with this planner item'],
                            'instagram_media_id' => ['type' => 'string', 'description' => 'Optional live Instagram media ID to link with this planner item'],
                            'published_url' => ['type' => 'string', 'description' => 'Optional live post/video URL'],
                            'push_to_youtube' => ['type' => 'boolean', 'description' => 'If true and youtube_video_id is linked, also push updated title/description/tags live to YouTube'],
                            'drive_folder_id' => ['type' => 'string', 'description' => 'Optional Google Drive folder ID to link with this content (pass empty string to clear)'],
                            'drive_file_id' => ['type' => 'string'],
                            'drive_thumbnail_file_id' => ['type' => 'string'],
                            'drive_media_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20, 'description' => 'Google Drive file IDs in display order. For Instagram, set content_type to carousel and give 2-20 slides (JPG, PNG, WebP, MP4 or MOV). Instagram crops every slide to the shape of the first one, so use the same size for all, between 4:5 and 1.91:1. For a Facebook photo post, give 1-20 images (no videos); they replace any attached video. Replaces all current slides; an empty list removes them.'],
                        ],
                        'required' => ['content_id'],
                    ],
                ],
                [
                    'name' => 'delete_content_plan',
                    'description' => 'Delete an unpublished Content Planner entry (idea, draft, or scheduled). Deleting published/live YouTube videos is not allowed via MCP.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'SocialContent ID'],
                        ],
                        'required' => ['content_id'],
                    ],
                ],
                [
                    'name' => 'duplicate_content_plan',
                    'description' => 'Duplicate an existing Content Planner item into a fresh draft (default status: draft), copying caption, hook, script, tags, hashtags, and Drive media/thumbnail links while clearing schedule, publish IDs, errors, and metrics.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'Source SocialContent ID to duplicate'],
                            'title' => ['type' => 'string', 'description' => 'Optional custom title for the duplicated draft (defaults to "<source title> (Copy)")'],
                        ],
                        'required' => ['content_id'],
                    ],
                ],
                [
                    'name' => 'create_social_brand',
                    'description' => 'Create a Social Brand grouping YouTube, Instagram, and Facebook channels together.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Brand name (e.g. Krishna Motivation)'],
                            'niche' => ['type' => 'string', 'description' => 'Optional brand niche'],
                            'description' => ['type' => 'string'],
                            'notes' => ['type' => 'string', 'description' => 'Internal production notes'],
                            'is_trial_reel' => ['type' => 'boolean'],
                            'trial_graduation_strategy' => ['type' => 'string', 'description' => 'SS_PERFORMANCE or MANUAL'],
                            'made_for_kids' => ['type' => 'boolean', 'description' => 'YouTube COPPA setting for this brand (defaults to false)'],
                            'account_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Optional SocialAccount IDs to link to this brand'],
                        ],
                        'required' => ['name'],
                    ],
                ],
                [
                    'name' => 'share_content_to_brand',
                    'description' => 'Cross-post/clone an existing Content Planner item to all other channels in a Social Brand (YouTube, Instagram, Facebook).',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'Source SocialContent ID from list_content_planner'],
                            'brand_id' => ['type' => 'integer', 'description' => 'Target SocialBrand ID from list_social_brands'],
                        ],
                        'required' => ['content_id', 'brand_id'],
                    ],
                ],
                [
                    'name' => 'update_first_comment',
                    'description' => 'Post or update the first comment on an already-published YouTube, Instagram, or Facebook Content Planner item.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'Published SocialContent ID from list_content_planner'],
                            'first_comment' => ['type' => 'string', 'description' => 'Comment text to post or update'],
                            'pin_first_comment' => ['type' => 'boolean', 'description' => 'Optional pin intent flag'],
                            'youtube_video_id' => ['type' => 'string', 'description' => 'Optional live YouTube video ID to link if not already linked'],
                        ],
                        'required' => ['content_id', 'first_comment'],
                    ],
                ],
                [
                    'name' => 'update_live_youtube_video',
                    'description' => 'Update a live YouTube video’s title, description, tags, hashtags, Drive thumbnail, or privacy status directly on YouTube (and sync the planner item). Can also link a youtube_video_id if not yet linked.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'SocialContent ID from list_content_planner'],
                            'youtube_video_id' => ['type' => 'string', 'description' => 'Optional live YouTube video ID (e.g. from YouTube URL) to link if not already set'],
                            'title' => ['type' => 'string', 'description' => 'New YouTube video title (max 100 chars)'],
                            'description' => ['type' => 'string', 'description' => 'New YouTube video description'],
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Updated YouTube tags'],
                            'hashtags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Updated hashtags appended to description'],
                            'drive_thumbnail_file_id' => ['type' => 'string', 'description' => 'Optional Google Drive image file ID to push as live YouTube thumbnail'],
                            'contains_ai_content' => ['type' => 'boolean', 'description' => 'Toggle YouTube Altered/Synthetic media label live on YouTube'],
                            'privacy_status' => ['type' => 'string', 'enum' => ['public', 'unlisted', 'private'], 'description' => 'Optional new privacy status'],
                        ],
                        'required' => ['content_id'],
                    ],
                ],
                [
                    'name' => 'update_live_facebook_post',
                    'description' => 'Update the caption/message on an already-published Facebook Page post.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'Published Facebook SocialContent ID'],
                            'title' => ['type' => 'string', 'description' => 'Updated headline/first line'],
                            'description' => ['type' => 'string', 'description' => 'Updated Facebook post caption/message'],
                            'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['content_id'],
                    ],
                ],
                [
                    'name' => 'sync_youtube_to_planner',
                    'description' => 'Sync existing live YouTube channel videos into Content Planner, automatically linking matching unlinked items by title and importing missing videos with their real youtube_video_id.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'social_account_id' => ['type' => 'integer', 'description' => 'YouTube SocialAccount ID from list_social_accounts'],
                            'limit' => ['type' => 'integer', 'description' => 'Number of recent videos to sync (1-500, default 200)'],
                        ],
                        'required' => ['social_account_id'],
                    ],
                ],
                [
                    'name' => 'update_channel_strategy',
                    'description' => 'Configure per-platform growth strategy (goal, cadence, best_times, title_or_hook_rule, default_tags, default_hashtags, description_footer, default_first_comment) for a YouTube, Instagram, or Facebook channel.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'social_account_id' => ['type' => 'integer', 'description' => 'SocialAccount ID from list_social_accounts'],
                            'goal' => ['type' => 'string'],
                            'cadence' => ['type' => 'string'],
                            'best_times' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'content_focus' => ['type' => 'string'],
                            'title_or_hook_rule' => ['type' => 'string'],
                            'default_tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'default_hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'description_footer' => ['type' => 'string'],
                            'default_first_comment' => ['type' => 'string'],
                            'pin_first_comment' => ['type' => 'boolean'],
                        ],
                        'required' => ['social_account_id'],
                    ],
                ],
                [
                    'name' => 'publish_content_now',
                    'description' => 'Immediately publish (or retry publishing) a draft, scheduled, or failed Content Planner item to YouTube, Instagram, or Facebook. Carousels and Facebook posts with several photos publish in the background: the reply says queued, so check list_content_planner after a minute.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'content_id' => ['type' => 'integer', 'description' => 'SocialContent ID from list_content_planner'],
                            'privacy_status' => [
                                'type' => 'string',
                                'enum' => ['public', 'unlisted', 'private'],
                                'description' => 'YouTube privacy status (default: public). Ignored for Instagram/Facebook.',
                            ],
                        ],
                        'required' => ['content_id'],
                    ],
                ],
                [
                    'name' => 'create_drive_folder',
                    'description' => 'Create a new folder in connected Google Drive (respects folder lock if enabled).',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'New folder name'],
                            'parent_folder_id' => ['type' => 'string', 'description' => 'Optional parent Google Drive folder ID (defaults to default/root folder)'],
                        ],
                        'required' => ['name'],
                    ],
                ],
                [
                    'name' => 'rename_drive_file',
                    'description' => 'Rename a file or folder in connected Google Drive.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'file_id' => ['type' => 'string', 'description' => 'Google Drive file or folder ID from list_drive_files'],
                            'name' => ['type' => 'string', 'description' => 'New name for the file or folder'],
                        ],
                        'required' => ['file_id', 'name'],
                    ],
                ],
                [
                    'name' => 'move_drive_file',
                    'description' => 'Move a file or folder to another folder in connected Google Drive.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'file_id' => ['type' => 'string', 'description' => 'Google Drive file or folder ID to move'],
                            'target_folder_id' => ['type' => 'string', 'description' => 'Destination Google Drive folder ID'],
                        ],
                        'required' => ['file_id', 'target_folder_id'],
                    ],
                ],
                [
                    'name' => 'delete_drive_file',
                    'description' => 'Move a Google Drive file or folder to Trash (default) or permanently delete it.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'file_id' => ['type' => 'string', 'description' => 'Google Drive file or folder ID to trash/delete'],
                            'permanent' => ['type' => 'boolean', 'description' => 'Set true to permanently delete instead of moving to Trash (default: false)'],
                        ],
                        'required' => ['file_id'],
                    ],
                ],
                [
                    'name' => 'add_competitor',
                    'description' => 'Track a YouTube or Instagram competitor by @handle or channel URL (automatically fetches live stats & recent videos).',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'platform' => ['type' => 'string', 'description' => 'youtube or instagram'],
                            'handle' => ['type' => 'string', 'description' => 'Competitor @handle, channel URL, or UC... channel ID'],
                            'social_brand_id' => ['type' => 'integer', 'description' => 'Optional SocialBrand ID to associate with'],
                            'social_account_id' => ['type' => 'integer', 'description' => 'Optional SocialAccount ID to benchmark against'],
                        ],
                        'required' => ['platform', 'handle'],
                    ],
                ],
                [
                    'name' => 'remove_competitor',
                    'description' => 'Stop tracking a competitor.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'competitor_id' => ['type' => 'integer', 'description' => 'SocialCompetitor ID to remove'],
                        ],
                        'required' => ['competitor_id'],
                    ],
                ],
                [
                    'name' => 'reply_to_comment',
                    'description' => 'Reply directly to a comment on a YouTube video or Instagram post/Reel.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'account_id' => ['type' => 'integer', 'description' => 'SocialAccount ID'],
                            'comment_id' => ['type' => 'string', 'description' => 'Comment ID from get_video_analytics recent_comments'],
                            'text' => ['type' => 'string', 'description' => 'Reply message text'],
                        ],
                        'required' => ['account_id', 'comment_id', 'text'],
                    ],
                ],
            ]);
        }

        return $tools;
    }

    public function callTool(string $name, array $args, array $scopes = ['readonly']): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 25)));
        $canWriteContent = in_array('content:write', $scopes, true);

        $writeTools = [
            'create_story',
            'update_story',
            'create_story_posts',
            'link_posts_to_story',
            'unlink_post_from_story',
            'create_content_plan',
            'update_content_plan',
            'delete_content_plan',
            'duplicate_content_plan',
            'create_social_brand',
            'share_content_to_brand',
            'update_first_comment',
            'update_live_youtube_video',
            'update_live_facebook_post',
            'sync_youtube_to_planner',
            'update_channel_strategy',
            'publish_content_now',
            'create_drive_folder',
            'rename_drive_file',
            'move_drive_file',
            'delete_drive_file',
            'add_competitor',
            'remove_competitor',
            'reply_to_comment',
            ...McpGrowthToolsService::WRITE_TOOLS,
        ];
        if (in_array($name, $writeTools, true) && ! $canWriteContent) {
            throw new InvalidArgumentException("Tool '{$name}' requires the 'content:write' scope. Enable Content Planner write access for this MCP token in LeadSetu Workspace.");
        }

        $result = $this->growthTools->handles($name) ? $this->growthTools->call($name, $args, $limit) : match ($name) {
            'get_workspace_summary' => $this->getWorkspaceSummary(),
            'list_leads' => $this->listLeads($args, $limit),
            'list_contacts' => $this->listContacts($args, $limit),
            'list_companies' => $this->listCompanies($args, $limit),
            'list_invoices' => $this->listInvoices($args, $limit),
            'get_growth_overview' => $this->growthService->overview(isset($args['platform']) ? (string) $args['platform'] : null),
            'list_social_brands' => $this->listSocialBrands(),
            'get_brand_analytics' => $this->getBrandAnalytics($args),
            'list_social_accounts' => $this->listSocialAccounts($args),
            'get_channel_analytics' => $this->getChannelAnalytics($args),
            'get_video_analytics' => $this->getVideoAnalytics($args),
            'get_video_retention' => $this->getVideoRetention($args),
            'list_stories' => $this->listStories($args, $limit),
            'get_story' => $this->getStory($args),
            'create_story' => $this->createStory($args),
            'update_story' => $this->updateStory($args),
            'create_story_posts' => $this->createStoryPosts($args),
            'link_posts_to_story' => $this->linkPostsToStory($args),
            'unlink_post_from_story' => $this->unlinkPostFromStory($args),
            'list_content_planner' => $this->listContentPlanner($args, $limit),
            'list_drive_files' => $this->listDriveFiles($args),
            'get_best_posting_times' => $this->getBestPostingTimes($args),
            'list_competitors' => $this->listCompetitors($args),
            'get_competitor_details' => $this->getCompetitorDetails($args),
            'add_competitor' => $this->addCompetitor($args),
            'remove_competitor' => $this->removeCompetitor($args),
            'reply_to_comment' => $this->replyToComment($args),
            'create_content_plan' => $this->createContentPlan($args),
            'update_content_plan' => $this->updateContentPlan($args),
            'delete_content_plan' => $this->deleteContentPlan($args),
            'duplicate_content_plan' => $this->duplicateContentPlan($args),
            'create_social_brand' => $this->createSocialBrand($args),
            'share_content_to_brand' => $this->shareContentToBrand($args),
            'update_first_comment' => $this->updateFirstComment($args),
            'update_live_youtube_video' => $this->updateLiveYouTubeVideo($args),
            'update_live_facebook_post' => $this->updateLiveFacebookPost($args),
            'sync_youtube_to_planner' => $this->syncYouTubeToPlanner($args),
            'update_channel_strategy' => $this->updateChannelStrategy($args),
            'publish_content_now' => $this->publishContentNow($args),
            'create_drive_folder' => $this->createDriveFolder($args),
            'rename_drive_file' => $this->renameDriveFile($args),
            'move_drive_file' => $this->moveDriveFile($args),
            'delete_drive_file' => $this->deleteDriveFile($args),
            default => throw new InvalidArgumentException("Unknown MCP tool: {$name}"),
        };

        return [
            [
                'type' => 'text',
                'text' => json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ],
        ];
    }

    protected function workspaceTimezone(): string
    {
        return Workspace::find(WorkspaceContext::id())?->resolvedTimezone() ?? 'Asia/Kolkata';
    }

    protected function getWorkspaceSummary(): array
    {
        $workspace = Workspace::find(WorkspaceContext::id());

        return [
            'workspace' => [
                'id' => $workspace?->id,
                'name' => $workspace?->name,
                'description' => $workspace?->description,
                'timezone' => $workspace?->resolvedTimezone() ?? 'Asia/Kolkata',
            ],
            'counts' => [
                'leads' => Lead::count(),
                'contacts' => Contact::count(),
                'companies' => Company::count(),
                'invoices' => Invoice::count(),
                'social_accounts' => SocialAccount::count(),
                'planned_contents' => SocialContent::count(),
                'cached_drive_files' => GoogleDriveFile::count(),
            ],
        ];
    }

    protected function listLeads(array $args, int $limit): array
    {
        $q = Lead::query();
        if (! empty($args['status'])) {
            $q->where('status', $args['status']);
        }
        if (! empty($args['production_stage'])) {
            $q->where('production_stage', $args['production_stage']);
        }
        if (! empty($args['search'])) {
            $s = $args['search'];
            $q->where(fn ($sub) => $sub->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")->orWhere('company', 'like', "%{$s}%"));
        }

        return $q->latest()->limit($limit)->get([
            'id', 'name', 'email', 'phone', 'company', 'status', 'source', 'priority', 'deal_value', 'expected_close', 'created_at',
        ])->toArray();
    }

    protected function listContacts(array $args, int $limit): array
    {
        $q = Contact::query();
        if (! empty($args['search'])) {
            $s = $args['search'];
            $q->where(fn ($sub) => $sub->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%"));
        }

        return $q->latest()->limit($limit)->get()->toArray();
    }

    protected function listCompanies(array $args, int $limit): array
    {
        $q = Company::query();
        if (! empty($args['search'])) {
            $q->where('name', 'like', "%{$args['search']}%");
        }

        return $q->latest()->limit($limit)->get()->toArray();
    }

    protected function listInvoices(array $args, int $limit): array
    {
        $q = Invoice::query();
        if (! empty($args['status'])) {
            $q->where('status', $args['status']);
        }
        if (! empty($args['production_stage'])) {
            $q->where('production_stage', $args['production_stage']);
        }

        return $q->latest()->limit($limit)->get()->toArray();
    }

    protected function listSocialBrands(): array
    {
        return SocialBrand::query()
            ->with('accounts:id,social_brand_id,platform,account_name,handle,followers_count,views_count,engagement_rate,status')
            ->orderBy('name')
            ->get()
            ->toArray();
    }

    protected function getBrandAnalytics(array $args): array
    {
        $brand = SocialBrand::findOrFail((int) ($args['brand_id'] ?? 0));
        $refresh = (bool) ($args['refresh'] ?? false);
        $accounts = $brand->accounts()->get();

        $channels = [];
        $totalFollowers = 0;
        $totalViews = 0;
        foreach ($accounts as $acc) {
            if ($refresh) {
                $live = $this->socialSync->getChannelAnalytics($acc, true);
                $summary = $live['summary'] ?? [];
                $topItems = $live['top_items'] ?? [];
                $recentItems = $live['recent_items'] ?? [];
                $deepAnalytics = $live['deep_analytics'] ?? null;
                $syncedAt = $live['synced_at'] ?? now()->toIso8601String();
                $channelSource = $live['source'] ?? 'live';
            } else {
                $cache = is_array($acc->analytics_cache) ? $acc->analytics_cache : [];
                $summary = $cache['summary'] ?? [];
                $topItems = $cache['top_items'] ?? [];
                $recentItems = $cache['recent_items'] ?? [];
                $deepAnalytics = $cache['deep_analytics'] ?? null;
                $syncedAt = $acc->analytics_synced_at?->toIso8601String();
                $channelSource = 'cache';
            }

            $followers = (int) ($summary['followers_count'] ?? $acc->followers_count);
            $views = (int) ($summary['views_count'] ?? $acc->views_count);
            $totalFollowers += $followers;
            $totalViews += $views;

            $channels[] = [
                'account_id' => $acc->id,
                'platform' => $acc->platform,
                'account_name' => $acc->account_name,
                'handle' => $acc->handle,
                'source' => $channelSource,
                'followers_count' => $followers,
                'views_count' => $views,
                'engagement_rate' => $summary['engagement_rate'] ?? $acc->engagement_rate,
                'synced_at' => $syncedAt,
                'deep_analytics' => $deepAnalytics,
                'top_items' => $topItems,
                'recent_items' => $recentItems,
            ];
        }

        return [
            'brand' => ['id' => $brand->id, 'name' => $brand->name, 'niche' => $brand->niche],
            'source' => $refresh ? 'live' : 'cache',
            'totals' => [
                'channels_count' => count($channels),
                'followers_count' => $totalFollowers,
                'views_count' => $totalViews,
            ],
            'channels' => $channels,
        ];
    }

    protected function listSocialAccounts(array $args): array
    {
        $q = SocialAccount::query();
        if (! empty($args['platform'])) {
            $q->where('platform', $args['platform']);
        }

        return $q->latest()->get([
            'id', 'platform', 'account_name', 'handle', 'external_id', 'niche', 'followers_count', 'views_count', 'posts_count', 'engagement_rate', 'status', 'growth_strategy', 'last_synced_at', 'analytics_synced_at',
        ])->map(function (SocialAccount $acc) {
            $arr = $acc->toArray();
            $arr['growth_strategy'] = $acc->resolvedGrowthStrategy();
            return $arr;
        })->all();
    }

    protected function getChannelAnalytics(array $args): array
    {
        $accountId = (int) ($args['account_id'] ?? 0);
        $refresh = (bool) ($args['refresh'] ?? false);
        $account = SocialAccount::findOrFail($accountId);

        if ($refresh) {
            $live = $this->socialSync->getChannelAnalytics($account, true);
            unset($live['account']);

            return array_merge($live, [
                'account_id' => $account->id,
                'account_name' => $account->account_name,
                'handle' => $account->handle,
            ]);
        }

        if (is_array($account->analytics_cache)) {
            return array_merge($account->analytics_cache, [
                'account_id' => $account->id,
                'account_name' => $account->account_name,
                'handle' => $account->handle,
                'source' => 'cache',
                'synced_at' => $account->analytics_synced_at?->toIso8601String(),
            ]);
        }

        return [
            'account_id' => $account->id,
            'account_name' => $account->account_name,
            'source' => 'cache',
            'message' => 'No cached analytics yet. Pass refresh=true, open Channel Analytics, or run social:sync first.',
        ];
    }

    protected function getVideoAnalytics(array $args): array
    {
        $accountId = (int) ($args['account_id'] ?? 0);
        $videoId = (string) ($args['video_id'] ?? '');
        $refresh = (bool) ($args['refresh'] ?? false);
        $account = SocialAccount::findOrFail($accountId);

        if ($refresh) {
            return $this->socialSync->getMediaAnalytics($account, $videoId, true);
        }

        $cached = SocialVideoAnalytic::where('social_account_id', $account->id)
            ->where('external_video_id', $videoId)
            ->first();

        if (! $cached) {
            return [
                'account_id' => $account->id,
                'video_id' => $videoId,
                'message' => 'No cached video analytics found yet. Pass refresh=true or open the video analytics page in LeadSetu once to cache it.',
            ];
        }

        return array_merge($cached->payload ?? [], [
            'source' => 'cache',
            'synced_at' => $cached->synced_at?->toIso8601String(),
        ]);
    }

    protected function getVideoRetention(array $args): array
    {
        $accountId = (int) ($args['account_id'] ?? 0);
        $videoId = (string) ($args['video_id'] ?? '');
        $refresh = (bool) ($args['refresh'] ?? false);
        $account = SocialAccount::findOrFail($accountId);

        return $this->retentionService->getVideoRetention($account, $videoId, $refresh);
    }

    protected function getBestPostingTimes(array $args): array
    {
        $brandId = isset($args['brand_id']) ? (int) $args['brand_id'] : null;
        $accountId = isset($args['account_id']) ? (int) $args['account_id'] : null;
        $platform = isset($args['platform']) ? (string) $args['platform'] : null;
        $refresh = (bool) ($args['refresh'] ?? false);

        if ($refresh) {
            $accountsQuery = SocialAccount::query();
            if ($brandId) {
                $accountsQuery->where('social_brand_id', $brandId);
            }
            if ($accountId) {
                $accountsQuery->where('id', $accountId);
            }
            if ($platform && in_array($platform, SocialAccount::PLATFORMS, true)) {
                $accountsQuery->where('platform', $platform);
            }

            foreach ($accountsQuery->get() as $acc) {
                $this->socialSync->getChannelAnalytics($acc, true);
            }
        }

        $result = $this->growthService->getBestPostingTimes($brandId, $accountId, $platform);
        $result['refreshed'] = $refresh;

        return $result;
    }

    protected function listStories(array $args, int $limit): array
    {
        $q = SocialStory::query()->with([
            'brand:id,name',
            'posts' => fn ($pq) => $pq->with('account:id,platform,account_name,handle,analytics_synced_at,last_synced_at')->orderBy('id'),
        ]);

        if (! empty($args['brand_id'])) {
            $q->where('social_brand_id', (int) $args['brand_id']);
        }
        if (! empty($args['production_stage'])) {
            $q->where('production_stage', (string) $args['production_stage']);
        }
        if (! empty($args['missing_platform'])) {
            $mp = (string) $args['missing_platform'];
            $q->where('production_stage', 'published')
                ->whereDoesntHave('posts', fn ($pq) => $pq->where('platform', $mp)->where('status', 'published'));
        }
        if (! empty($args['series'])) {
            $q->where('series', (string) $args['series']);
        }
        if (! empty($args['label'])) {
            $q->whereJsonContains('labels', (string) $args['label']);
        }
        if (! empty($args['search'])) {
            $term = trim((string) $args['search']);
            $q->where(function ($sub) use ($term) {
                $sub->where('title', 'like', "%{$term}%")
                    ->orWhere('series', 'like', "%{$term}%")
                    ->orWhere('notes', 'like', "%{$term}%");
            });
        }

        $page = max(1, (int) ($args['page'] ?? 1));
        $models = $q->latest()->get();
        $inspections = $this->stageService->inspectStories($models);
        $presented = $models->map(fn (SocialStory $s) => $this->storyService->present($s, $inspections[$s->id] ?? null));

        if (($args['sort'] ?? null) === 'total_views') {
            $presented = $presented->sortByDesc(fn ($s) => $s['total_views'] ?? -1)->values();
        }

        $total = $presented->count();
        $totalPages = max(1, (int) ceil($total / $limit));

        return [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $totalPages,
            'has_more' => $page < $totalPages,
            'stories' => $presented->slice(($page - 1) * $limit, $limit)->values()->all(),
        ];
    }

    protected function getStory(array $args): array
    {
        $story = SocialStory::query()
            ->with([
                'brand:id,name',
                'posts' => fn ($pq) => $pq->with('account:id,platform,account_name,handle,analytics_synced_at,last_synced_at')->orderBy('id'),
            ])
            ->findOrFail((int) ($args['story_id'] ?? 0));

        return $this->storyService->present($story, null, true);
    }

    protected function createStory(array $args): array
    {
        $story = $this->storyService->create([
            'social_brand_id' => $args['brand_id'] ?? 0,
            'title' => $args['title'] ?? '',
            'drive_folder_id' => $args['drive_folder_id'] ?? null,
            'production_stage' => $args['production_stage'] ?? 'script',
            'notes' => $args['notes'] ?? null,
            'series' => $args['series'] ?? null,
            'labels' => $args['labels'] ?? [],
        ]);
        $this->audit->log('social_story_created', $story, "MCP created story: {$story->title}");

        return $this->storyService->present($story, null, true);
    }

    protected function updateStory(array $args): array
    {
        $story = SocialStory::findOrFail((int) ($args['story_id'] ?? 0));
        $data = [];
        foreach (['title', 'drive_folder_id', 'production_stage', 'notes', 'series', 'labels'] as $field) {
            if (array_key_exists($field, $args)) {
                $data[$field] = $args[$field];
            }
        }
        if (array_key_exists('brand_id', $args)) {
            $data['social_brand_id'] = (int) $args['brand_id'];
        }
        $scriptApproved = array_key_exists('script_approved', $args) ? (bool) $args['script_approved'] : null;

        $result = $this->storyService->update($story, $data, $scriptApproved);
        $this->audit->log('social_story_updated', $result['story'], "MCP updated story: {$result['story']->title}");

        $out = $this->storyService->present($result['story'], $result['inspection'], true);
        if ($result['warning']) {
            $out['warning'] = $result['warning'];
        }

        return $out;
    }

    protected function createStoryPosts(array $args): array
    {
        $story = SocialStory::findOrFail((int) ($args['story_id'] ?? 0));
        $postsInput = is_array($args['posts'] ?? null) ? $args['posts'] : [];
        $created = $this->storyService->createPosts($story, $postsInput);
        $this->audit->log('social_story_posts_created', $story, "MCP created " . count($created) . " draft post(s) for story: {$story->title}");

        return [
            'story_id' => $story->id,
            'created_count' => count($created),
            'posts' => collect($created)->map(fn (SocialContent $p) => $p->toArray())->all(),
        ];
    }

    protected function linkPostsToStory(array $args): array
    {
        $story = SocialStory::findOrFail((int) ($args['story_id'] ?? 0));
        $postIds = is_array($args['post_ids'] ?? null) ? $args['post_ids'] : [];
        $force = (bool) ($args['force'] ?? false);

        $res = $this->storyService->linkPosts($story, $postIds, $force, 'mcp');
        $this->audit->log('social_story_posts_linked', $story, 'MCP linked '.count($res['linked'])." post(s) to story: {$story->title}");

        return $res;
    }

    protected function unlinkPostFromStory(array $args): array
    {
        $post = SocialContent::findOrFail((int) ($args['post_id'] ?? 0));
        $res = $this->storyService->unlinkPost($post, 'mcp');
        $this->audit->log('social_story_post_unlinked', $post, "MCP unlinked post #{$post->id} from story");

        return $res;
    }

    protected function listContentPlanner(array $args, int $limit): array
    {
        $q = SocialContent::query()->with([
            'account:id,platform,account_name,handle',
            'story:id,title,production_stage,notes,series,labels,drive_folder_id,script_approved_at',
        ]);

        if (! empty($args['social_account_id'])) {
            $q->where('social_account_id', (int) $args['social_account_id']);
        }
        if (! empty($args['brand_id'])) {
            $accountIds = SocialAccount::where('social_brand_id', (int) $args['brand_id'])->pluck('id');
            $q->whereIn('social_account_id', $accountIds);
        }
        if (! empty($args['story_id'])) {
            $q->where('story_id', (int) $args['story_id']);
        }
        if (! empty($args['platform'])) {
            $q->where('platform', $args['platform']);
        }
        if (! empty($args['status'])) {
            $q->where('status', $args['status']);
        }
        if (! empty($args['production_stage'])) {
            $stage = (string) $args['production_stage'];
            $q->where(function ($sub) use ($stage) {
                $sub->whereHas('story', fn ($sq) => $sq->where('production_stage', $stage))
                    ->orWhere(fn ($pq) => $pq->whereNull('story_id')->where('production_stage', $stage));
            });
        }
        if (! empty($args['search'])) {
            $term = trim((string) $args['search']);
            $q->where(function ($sub) use ($term) {
                $sub->where('title', 'like', "%{$term}%")
                    ->orWhere('target_keyword', 'like', "%{$term}%");
            });
        }

        $tz = $this->workspaceTimezone();
        $page = max(1, (int) ($args['page'] ?? 1));
        $total = (clone $q)->count();
        $totalPages = max(1, (int) ceil($total / $limit));
        $models = $q->latest()
            ->offset(($page - 1) * $limit)
            ->limit($limit)
            ->get([
                'id', 'social_account_id', 'story_id', 'platform', 'content_type', 'title', 'target_keyword', 'hook', 'notes', 'first_comment', 'pin_first_comment', 'first_comment_id', 'contains_ai_content', 'is_trial_reel', 'trial_graduation_strategy', 'status', 'production_stage', 'seo_score', 'scheduled_at', 'published_at', 'drive_folder_id', 'drive_folder_name', 'drive_file_name', 'drive_thumbnail_file_id', 'drive_media', 'thumbnail_status', 'thumbnail_error', 'thumbnail_synced_at', 'pre_publish_issues', 'pre_publish_checked_at', 'youtube_video_id', 'instagram_media_id', 'published_url', 'publish_state', 'publish_error', 'publish_last_error', 'publish_attempts', 'next_publish_attempt_at', 'first_comment_error',
            ]);

        $stageInfo = $this->stageService->inspectMany($models);

        $items = $models
            ->map(function (SocialContent $item) use ($tz, $stageInfo) {
                $arr = $item->toArray();
                $arr['scheduled_at_local'] = $item->scheduled_at
                    ? $item->scheduled_at->copy()->timezone($tz)->format('Y-m-d h:i A T')
                    : null;
                $arr['story_title'] = $item->story?->title;
                $arr['story_stage'] = $item->story?->production_stage;
                if ($item->story_id && $item->story) {
                    $arr['production_stage'] = $item->story->production_stage ?: 'script';
                    $arr['notes'] = $item->story->notes;
                }
                $info = $stageInfo[$item->id] ?? null;
                $arr['suggested_production_stage'] = $info['suggested_stage'] ?? $arr['production_stage'];
                return $arr;
            })
            ->toArray();

        return [
            'timezone' => $tz,
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $totalPages,
            'has_more' => $page < $totalPages,
            'items' => $items,
        ];
    }

    protected function listDriveFiles(array $args): array
    {
        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return ['connected' => false, 'items' => []];
        }
        if (! $conn->lock_to_default_folder || ! $conn->default_folder_id) {
            return [
                'connected' => true,
                'locked_to_default_folder' => false,
                'error' => 'Google Drive is disabled until a default folder is selected and locked in Growth Studio.',
                'items' => [],
            ];
        }

        $folderId = $args['folder_id'] ?? null;
        $search = $args['search'] ?? null;
        $refresh = (bool) ($args['refresh'] ?? false);

        if ($refresh) {
            $live = $this->driveService->listFiles($conn, $folderId, $search, true);

            return [
                'connected' => true,
                'locked_to_default_folder' => (bool) $conn->lock_to_default_folder,
                'source' => $live['source'] ?? 'live',
                'synced_at' => $live['synced_at'] ?? null,
                'items' => $live['items'] ?? [],
            ];
        }

        // Read from DB metadata cache (strictly enforcing locked default folder tree).
        $resolvedFolderId = $folderId ?: ($conn->default_folder_id ?: 'root');
        if ($conn->lock_to_default_folder) {
            if (! $conn->default_folder_id) {
                throw new InvalidArgumentException('Drive access is locked, but no default Google Drive folder is configured.');
            }
            if (! $folderId || $folderId === 'root') {
                $resolvedFolderId = $conn->default_folder_id;
            } elseif (! $this->driveService->isFolderWithinTree($conn->workspace_id, $conn->default_folder_id, $folderId)) {
                throw new InvalidArgumentException('Access is locked to the default Google Drive folder.');
            }
        }

        $q = GoogleDriveFile::query();
        if ($search) {
            $q->where('name', 'like', "%{$search}%");
            if ($conn->lock_to_default_folder && $conn->default_folder_id) {
                $allowedParents = $this->driveService->getDescendantFolderIds($conn->workspace_id, $conn->default_folder_id);
                $q->whereIn('parent_folder_id', $allowedParents);
            }
        } else {
            $q->where('parent_folder_id', $resolvedFolderId);
        }

        return [
            'connected' => true,
            'locked_to_default_folder' => (bool) $conn->lock_to_default_folder,
            'source' => 'cache',
            'items' => $q->orderByDesc('is_folder')->orderByDesc('modified_time')->limit(60)->get([
                'drive_file_id', 'parent_folder_id', 'name', 'mime_type', 'is_folder', 'is_video', 'is_image', 'size', 'web_view_url', 'modified_time', 'synced_at',
            ])->toArray(),
        ];
    }

    protected function createContentPlan(array $args): array
    {
        $account = SocialAccount::findOrFail((int) ($args['social_account_id'] ?? 0));
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('title is required.');
        }

        $status = in_array($args['status'] ?? 'draft', ['idea', 'competitor_idea', 'draft', 'scheduled'], true)
            ? ($args['status'] ?? 'draft')
            : 'draft';
        $contentType = in_array($args['content_type'] ?? 'video', SocialContent::TYPES, true)
            ? ($args['content_type'] ?? 'video')
            : 'video';

        $storyId = isset($args['story_id']) && $args['story_id'] !== null ? (int) $args['story_id'] : null;
        if ($storyId) {
            SocialStory::findOrFail($storyId);
        }

        $data = [
            'social_account_id' => $account->id,
            'story_id' => $storyId,
            'platform' => $account->platform,
            'content_type' => $contentType,
            'title' => $title,
            'target_keyword' => $args['target_keyword'] ?? null,
            'hook' => $args['hook'] ?? null,
            'description' => $args['description'] ?? null,
            'notes' => $args['notes'] ?? null,
            'first_comment' => $args['first_comment'] ?? null,
            'pin_first_comment' => array_key_exists('pin_first_comment', $args) ? (bool) $args['pin_first_comment'] : true,
            'contains_ai_content' => (bool) ($args['contains_ai_content'] ?? false),
            'is_trial_reel' => (bool) ($args['is_trial_reel'] ?? false),
            'trial_graduation_strategy' => in_array($args['trial_graduation_strategy'] ?? '', SocialContent::TRIAL_STRATEGIES, true)
                ? $args['trial_graduation_strategy']
                : 'SS_PERFORMANCE',
            'tags' => is_array($args['tags'] ?? null) ? array_values($args['tags']) : [],
            'hashtags' => is_array($args['hashtags'] ?? null) ? array_values($args['hashtags']) : [],
            'status' => $status,
            'production_stage' => isset($args['production_stage']) && in_array($args['production_stage'], SocialContent::PRODUCTION_STAGES, true)
                ? $args['production_stage']
                : 'script',
            'scheduled_at' => Workspace::parseInTimezone($args['scheduled_at'] ?? null, $this->workspaceTimezone()),
        ];

        $data = array_merge($data, $this->resolveDriveAttachments($args), $this->resolveSlides($args, $account->platform));
        $inspection = $this->stageService->inspect(new SocialContent($data));
        $explicitStage = isset($args['production_stage']) && in_array($args['production_stage'], SocialContent::PRODUCTION_STAGES, true);
        $data['production_stage'] = $this->stageService->resolveAutoStage($data['production_stage'], $inspection['assets'], $explicitStage);

        if ($storyId) {
            if ($data['status'] !== 'published') {
                $this->storyService->assertUniqueUnpublishedAccount($storyId, $account->id);
            }
            if ($data['status'] === 'scheduled') {
                $this->storyService->assertStoryReadyForPost($storyId, 'scheduled');
            }
        } elseif ($data['status'] === 'scheduled' && $data['production_stage'] !== 'ready') {
            throw new InvalidArgumentException("Only items in the 'ready' production stage can be scheduled (current stage: {$data['production_stage']}).");
        }

        $scored = $this->growthService->scoreContent($data);

        $content = SocialContent::create(array_merge($data, $scored));
        $this->audit->log('social_content_created', $content, "MCP created {$content->platform} content: {$content->title}");

        $tz = $this->workspaceTimezone();
        $isScheduled = $content->status === 'scheduled' && $content->scheduled_at;
        app(NotificationService::class)->notifyWorkspace(
            (int) $content->workspace_id,
            'mcp',
            $isScheduled ? 'mcp_content_scheduled' : 'mcp_content_created',
            'info',
            $isScheduled ? ('AI scheduled ' . ucfirst($content->platform) . ' post') : ('AI created ' . ucfirst($content->platform) . " {$content->status}"),
            $isScheduled
                ? "'{$content->title}' scheduled for " . $content->scheduled_at->copy()->setTimezone($tz)->format('M d, H:i') . " ({$tz})."
                : "'{$content->title}' added to Content Planner (#{$content->id}).",
            '/social?tab=content',
            ['social_content_id' => $content->id, 'platform' => $content->platform]
        );

        return $content->load('account:id,platform,account_name,handle')->toArray();
    }

    protected function updateContentPlan(array $args): array
    {
        $content = SocialContent::findOrFail((int) ($args['content_id'] ?? 0));
        if ($content->isPublishLocked()) {
            throw new InvalidArgumentException('This post is being published. Wait for it to finish, then try again.');
        }

        $updates = [];
        foreach (['title', 'target_keyword', 'hook', 'description', 'notes', 'first_comment', 'youtube_video_id', 'instagram_media_id', 'published_url'] as $field) {
            if (array_key_exists($field, $args)) {
                $updates[$field] = $args[$field];
            }
        }
        if (array_key_exists('story_id', $args)) {
            $nextStory = $args['story_id'] !== null ? SocialStory::findOrFail((int) $args['story_id'])->id : null;
            $updates['story_id'] = $nextStory;
        }
        if (array_key_exists('scheduled_at', $args)) {
            $updates['scheduled_at'] = Workspace::parseInTimezone($args['scheduled_at'], $this->workspaceTimezone());
        }
        if (array_key_exists('pin_first_comment', $args)) {
            $updates['pin_first_comment'] = (bool) $args['pin_first_comment'];
        }
        if (array_key_exists('contains_ai_content', $args)) {
            $updates['contains_ai_content'] = (bool) $args['contains_ai_content'];
        }
        if (array_key_exists('is_trial_reel', $args)) {
            $updates['is_trial_reel'] = (bool) $args['is_trial_reel'];
        }
        if (isset($args['trial_graduation_strategy']) && in_array($args['trial_graduation_strategy'], SocialContent::TRIAL_STRATEGIES, true)) {
            $updates['trial_graduation_strategy'] = $args['trial_graduation_strategy'];
        }
        if (isset($args['content_type']) && in_array($args['content_type'], SocialContent::TYPES, true)) {
            $updates['content_type'] = $args['content_type'];
        }
        if (isset($args['status']) && in_array($args['status'], SocialContent::STATUSES, true)) {
            $updates['status'] = $args['status'];
        }
        $explicitStage = false;
        if (isset($args['production_stage'])) {
            if (! in_array($args['production_stage'], SocialContent::PRODUCTION_STAGES, true)) {
                throw new InvalidArgumentException('production_stage must be one of: ' . implode(', ', SocialContent::PRODUCTION_STAGES));
            }
            $updates['production_stage'] = $args['production_stage'];
            $explicitStage = true;
        }
        if (isset($args['tags']) && is_array($args['tags'])) {
            $updates['tags'] = array_values($args['tags']);
        }
        if (isset($args['hashtags']) && is_array($args['hashtags'])) {
            $updates['hashtags'] = array_values($args['hashtags']);
        }
        if (array_key_exists('contains_ai_content', $args)) {
            $updates['contains_ai_content'] = (bool) $args['contains_ai_content'];
        }
        if (array_key_exists('is_trial_reel', $args)) {
            $updates['is_trial_reel'] = (bool) $args['is_trial_reel'];
        }
        if (isset($args['trial_graduation_strategy']) && in_array($args['trial_graduation_strategy'], SocialContent::TRIAL_STRATEGIES, true)) {
            $updates['trial_graduation_strategy'] = $args['trial_graduation_strategy'];
        }

        $updates = array_merge($updates, $this->resolveDriveAttachments($args), $this->resolveSlides($args, $content->platform));
        $merged = array_merge($content->toArray(), $updates);
        $inspection = $this->stageService->inspect(new SocialContent($merged));
        $updates['production_stage'] = $this->stageService->resolveAutoStage(
            $updates['production_stage'] ?? $content->production_stage,
            $inspection['assets'],
            $explicitStage
        );

        $nextStatus = $updates['status'] ?? $content->status;
        $nextStoryId = array_key_exists('story_id', $updates) ? $updates['story_id'] : $content->story_id;
        if ($nextStoryId) {
            if ($nextStatus !== 'published') {
                $this->storyService->assertUniqueUnpublishedAccount((int) $nextStoryId, (int) $content->social_account_id, $content->id);
            }
            if ($nextStatus === 'scheduled') {
                $this->storyService->assertStoryReadyForPost((int) $nextStoryId, 'scheduled');
            }
        } elseif ($nextStatus === 'scheduled' && $updates['production_stage'] !== 'ready') {
            throw new InvalidArgumentException("Only items in the 'ready' production stage can be scheduled (current stage: {$updates['production_stage']}).");
        }

        $merged = array_merge($content->toArray(), $updates);
        $scored = $this->growthService->scoreContent($merged);

        $content->update(array_merge($updates, $scored));
        $this->audit->log('social_content_updated', $content, "MCP updated {$content->platform} content: {$content->title}");

        if ((array_key_exists('scheduled_at', $updates) || ($updates['status'] ?? null) === 'scheduled') && $content->status === 'scheduled' && $content->scheduled_at) {
            $tz = $this->workspaceTimezone();
            app(NotificationService::class)->notifyWorkspace(
                (int) $content->workspace_id,
                'mcp',
                'mcp_content_scheduled',
                'info',
                'AI scheduled ' . ucfirst($content->platform) . ' post',
                "'{$content->title}' scheduled for " . $content->scheduled_at->copy()->setTimezone($tz)->format('M d, H:i') . " ({$tz}).",
                '/social?tab=content',
                ['social_content_id' => $content->id, 'platform' => $content->platform]
            );
        }

        if (! empty($args['push_to_youtube'])) {
            $content = $this->driveService->updateLiveYouTubeVideo($content->fresh());
        }

        return $content->fresh()->load('account:id,platform,account_name,handle')->toArray();
    }

    protected function deleteContentPlan(array $args): array
    {
        if (! empty($args['delete_from_youtube'])) {
            throw new InvalidArgumentException('Not allowed: MCP is not allowed to delete YouTube videos.');
        }

        $content = SocialContent::findOrFail((int) ($args['content_id'] ?? 0));
        if ($content->isPublishLocked()) {
            throw new InvalidArgumentException('This post is being published. Wait for it to finish, then try again.');
        }
        if ($content->platform === 'youtube' && (! empty($content->youtube_video_id) || $content->status === 'published')) {
            throw new InvalidArgumentException('Not allowed: MCP cannot delete published/live YouTube videos. Only unpublished planner entries (idea, draft, scheduled) can be deleted.');
        }

        $title = $content->title;
        $id = $content->id;
        $content->delete();
        $this->audit->log('social_content_deleted', $content, "MCP deleted social content: {$title}");

        return ['deleted' => true, 'id' => $id, 'title' => $title];
    }

    protected function duplicateContentPlan(array $args): array
    {
        $source = SocialContent::findOrFail((int) ($args['content_id'] ?? 0));
        $customTitle = trim((string) ($args['title'] ?? ''));
        $copyTitle = $customTitle !== ''
            ? mb_substr($customTitle, 0, 255)
            : mb_substr($source->title ?: 'Untitled', 0, 248) . ' (Copy)';

        $data = [
            'social_account_id' => $source->social_account_id,
            'platform' => $source->platform,
            'content_type' => $source->content_type,
            'title' => $copyTitle,
            'description' => $source->description,
            'first_comment' => $source->first_comment,
            'pin_first_comment' => $source->pin_first_comment,
            'contains_ai_content' => $source->contains_ai_content,
            'is_trial_reel' => $source->is_trial_reel,
            'trial_graduation_strategy' => $source->trial_graduation_strategy ?: 'SS_PERFORMANCE',
            'hook' => $source->hook,
            'script' => $source->script,
            'tags' => $source->tags ?? [],
            'hashtags' => $source->hashtags ?? [],
            'thumbnail_url' => $source->thumbnail_url,
            'drive_folder_id' => $source->drive_folder_id,
            'drive_folder_name' => $source->drive_folder_name,
            'drive_file_id' => $source->drive_file_id,
            'drive_file_name' => $source->drive_file_name,
            'drive_file_url' => $source->drive_file_url,
            'drive_mime_type' => $source->drive_mime_type,
            'drive_thumbnail_file_id' => $source->drive_thumbnail_file_id,
            'drive_media' => $source->drive_media,
            'target_keyword' => $source->target_keyword,
            'status' => 'draft',
            'scheduled_at' => null,
            'published_at' => null,
            'youtube_video_id' => null,
            'instagram_media_id' => null,
            'published_url' => null,
            'first_comment_id' => null,
            'publish_error' => null,
            'first_comment_error' => null,
            'views_count' => 0,
            'likes_count' => 0,
            'comments_count' => 0,
        ];

        $scored = $this->growthService->scoreContent($data);
        $copy = SocialContent::create(array_merge($data, $scored));
        $this->audit->log('social_content_duplicated', $copy, "MCP duplicated #{$source->id} as #{$copy->id}: {$copy->title}");

        app(NotificationService::class)->notifyWorkspace(
            (int) $copy->workspace_id,
            'mcp',
            'mcp_content_duplicated',
            'info',
            'AI duplicated content as draft',
            "Duplicated #{$source->id} as #{$copy->id}: '{$copy->title}'.",
            '/social?tab=content',
            ['social_content_id' => $copy->id, 'source_content_id' => $source->id, 'platform' => $copy->platform]
        );

        return $copy->load('account:id,platform,account_name,handle')->toArray();
    }

    protected function createSocialBrand(array $args): array
    {
        $name = trim((string) ($args['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('name is required.');
        }

        $brand = SocialBrand::create([
            'name' => $name,
            'niche' => $args['niche'] ?? null,
            'description' => $args['description'] ?? null,
            'made_for_kids' => (bool) ($args['made_for_kids'] ?? false),
        ]);

        if (! empty($args['account_ids']) && is_array($args['account_ids'])) {
            SocialAccount::whereIn('id', $args['account_ids'])
                ->update(['social_brand_id' => $brand->id]);
        }

        $this->audit->log('social_brand_created', $brand, "MCP created social brand {$brand->name}");

        return $brand->load('accounts:id,social_brand_id,platform,account_name,handle')->toArray();
    }

    protected function shareContentToBrand(array $args): array
    {
        $source = SocialContent::findOrFail((int) ($args['content_id'] ?? 0));
        $brand = SocialBrand::findOrFail((int) ($args['brand_id'] ?? 0));

        $targets = $brand->accounts()
            ->where('id', '!=', $source->social_account_id)
            ->get();

        $created = [];
        foreach ($targets as $target) {
            $data = $this->growthService->adaptContentForAccount($source, $target);

            $scored = $this->growthService->scoreContent($data);
            $clone = SocialContent::create(array_merge($data, $scored));
            $created[] = $clone->load('account:id,platform,account_name,handle')->toArray();
        }

        $this->audit->log('social_content_shared', $source, "MCP shared '{$source->title}' to brand {$brand->name}");

        return [
            'brand' => $brand->name,
            'created_count' => count($created),
            'created' => $created,
        ];
    }

    protected function updateFirstComment(array $args): array
    {
        $content = SocialContent::findOrFail((int) ($args['content_id'] ?? 0));
        $text = trim((string) ($args['first_comment'] ?? ''));
        if ($text === '') {
            throw new InvalidArgumentException('first_comment is required.');
        }

        $updatePayload = [
            'first_comment' => $text,
            'pin_first_comment' => array_key_exists('pin_first_comment', $args)
                ? (bool) $args['pin_first_comment']
                : $content->pin_first_comment,
        ];
        if (! empty($args['youtube_video_id'])) {
            $updatePayload['youtube_video_id'] = trim((string) $args['youtube_video_id']);
        }

        $content->update($updatePayload);

        $updated = $this->driveService->postOrUpdateFirstComment($content->fresh());
        $this->audit->log('social_first_comment_updated', $updated, "MCP updated first comment on '{$updated->title}'");

        return $updated->toArray();
    }

    protected function updateLiveYouTubeVideo(array $args): array
    {
        $content = SocialContent::with('account')->findOrFail((int) ($args['content_id'] ?? 0));

        $updates = [];
        foreach (['title', 'description', 'youtube_video_id'] as $field) {
            if (array_key_exists($field, $args) && $args[$field] !== null) {
                $updates[$field] = $args[$field];
            }
        }
        if (isset($args['tags']) && is_array($args['tags'])) {
            $updates['tags'] = array_values($args['tags']);
        }
        if (isset($args['hashtags']) && is_array($args['hashtags'])) {
            $updates['hashtags'] = array_values($args['hashtags']);
        }
        if (array_key_exists('contains_ai_content', $args)) {
            $updates['contains_ai_content'] = (bool) $args['contains_ai_content'];
        }
        if (array_key_exists('is_trial_reel', $args)) {
            $updates['is_trial_reel'] = (bool) $args['is_trial_reel'];
        }
        if (isset($args['trial_graduation_strategy']) && in_array($args['trial_graduation_strategy'], SocialContent::TRIAL_STRATEGIES, true)) {
            $updates['trial_graduation_strategy'] = $args['trial_graduation_strategy'];
        }
        if (! empty($args['drive_thumbnail_file_id'])) {
            $updates = array_merge($updates, $this->resolveDriveAttachments([
                'drive_thumbnail_file_id' => $args['drive_thumbnail_file_id'],
            ]));
        }
        if (! empty($updates)) {
            $merged = array_merge($content->toArray(), $updates);
            $scored = $this->growthService->scoreContent($merged);
            $content->update(array_merge($updates, $scored));
        }

        $privacy = isset($args['privacy_status']) ? (string) $args['privacy_status'] : null;
        if ($privacy !== null && ! in_array($privacy, ['public', 'unlisted', 'private'], true)) {
            throw new InvalidArgumentException("privacy_status must be 'public', 'unlisted', or 'private'.");
        }

        $updated = $this->driveService->updateLiveYouTubeVideo($content->fresh(), $privacy);
        $this->audit->log('youtube_video_updated', $updated, "MCP updated live YouTube video '{$updated->title}' ({$updated->youtube_video_id})");

        return $updated->toArray();
    }

    protected function updateLiveFacebookPost(array $args): array
    {
        $content = SocialContent::with('account')->findOrFail((int) ($args['content_id'] ?? 0));

        $updates = [];
        foreach (['title', 'description'] as $field) {
            if (array_key_exists($field, $args) && $args[$field] !== null) {
                $updates[$field] = $args[$field];
            }
        }
        if (isset($args['hashtags']) && is_array($args['hashtags'])) {
            $updates['hashtags'] = array_values($args['hashtags']);
        }
        if (array_key_exists('contains_ai_content', $args)) {
            $updates['contains_ai_content'] = (bool) $args['contains_ai_content'];
        }
        if (array_key_exists('is_trial_reel', $args)) {
            $updates['is_trial_reel'] = (bool) $args['is_trial_reel'];
        }
        if (isset($args['trial_graduation_strategy']) && in_array($args['trial_graduation_strategy'], SocialContent::TRIAL_STRATEGIES, true)) {
            $updates['trial_graduation_strategy'] = $args['trial_graduation_strategy'];
        }
        if (! empty($updates)) {
            $merged = array_merge($content->toArray(), $updates);
            $scored = $this->growthService->scoreContent($merged);
            $content->update(array_merge($updates, $scored));
        }

        $updated = $this->driveService->updateLiveFacebookPost($content->fresh());
        $this->audit->log('facebook_post_updated', $updated, "MCP updated live Facebook post '{$updated->title}'");

        return $updated->toArray();
    }

    protected function syncYouTubeToPlanner(array $args): array
    {
        $account = SocialAccount::findOrFail((int) ($args['social_account_id'] ?? 0));
        $limit = max(1, min(500, (int) ($args['limit'] ?? 200)));

        $result = $this->driveService->syncYouTubeVideosToPlanner($account, $limit);
        $this->audit->log('youtube_videos_synced_to_planner', $account, "MCP synced YouTube videos to Content Planner ({$result['linked']} linked, {$result['imported']} imported)");

        return $result;
    }

    protected function updateChannelStrategy(array $args): array
    {
        $account = SocialAccount::findOrFail((int) ($args['social_account_id'] ?? 0));
        $strategy = $account->resolvedGrowthStrategy();

        foreach (['goal', 'cadence', 'content_focus', 'title_or_hook_rule', 'description_footer', 'default_first_comment'] as $strField) {
            if (array_key_exists($strField, $args)) {
                $strategy[$strField] = (string) ($args[$strField] ?? '');
            }
        }
        foreach (['best_times', 'default_tags', 'default_hashtags'] as $arrField) {
            if (isset($args[$arrField]) && is_array($args[$arrField])) {
                $strategy[$arrField] = array_values(array_filter(array_map('strval', $args[$arrField])));
            }
        }
        if (array_key_exists('pin_first_comment', $args)) {
            $strategy['pin_first_comment'] = (bool) $args['pin_first_comment'];
        }

        $account->update(['growth_strategy' => $strategy]);
        $this->audit->log('social_channel_strategy_updated', $account, "MCP updated {$account->platform} growth strategy for {$account->account_name}");

        return [
            'id' => $account->id,
            'platform' => $account->platform,
            'account_name' => $account->account_name,
            'growth_strategy' => $account->fresh()->resolvedGrowthStrategy(),
        ];
    }

    protected function publishContentNow(array $args): array
    {
        $content = SocialContent::with('account')->findOrFail((int) ($args['content_id'] ?? 0));
        $privacy = (string) ($args['privacy_status'] ?? 'public');
        if (! in_array($privacy, ['public', 'unlisted', 'private'], true)) {
            throw new InvalidArgumentException("privacy_status must be 'public', 'unlisted', or 'private'.");
        }

        if ($content->usesSlides()) {
            // Uploading many slides can outlast an MCP request.
            if ($problem = $content->slidesProblem()) {
                throw new InvalidArgumentException($problem);
            }
            $queued = $this->publisher->queue($content, $privacy);
            $this->audit->log('social_content_publish_queued', $queued, "MCP queued '{$queued->title}'");

            return $queued->toArray() + ['note' => 'Publishing in the background. Check list_content_planner in about a minute.'];
        }

        $updated = $this->publisher->publishNow($content, $privacy);
        $this->audit->log('social_content_published_now', $updated, "MCP published '{$updated->title}' to {$updated->platform}");
        app(NotificationService::class)->notifyWorkspace(
            (int) $updated->workspace_id,
            'mcp',
            'mcp_content_published',
            'success',
            'AI published to ' . ucfirst($updated->platform),
            "'{$updated->title}' is now live.",
            '/social?tab=content',
            ['social_content_id' => $updated->id, 'platform' => $updated->platform]
        );

        return $updated->toArray();
    }

    protected function requireDriveConnection(): GoogleDriveConnection
    {
        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            throw new InvalidArgumentException('Google Drive is not connected in this workspace.');
        }

        return $conn;
    }

    protected function createDriveFolder(array $args): array
    {
        $conn = $this->requireDriveConnection();
        $folder = $this->driveService->createFolder(
            $conn,
            (string) ($args['name'] ?? ''),
            isset($args['parent_folder_id']) ? (string) $args['parent_folder_id'] : null
        );

        $this->audit->log('google_drive_folder_created', $conn, "MCP created Google Drive folder '{$folder['name']}' ({$folder['drive_file_id']})");

        return $folder;
    }

    protected function renameDriveFile(array $args): array
    {
        $conn = $this->requireDriveConnection();
        $fileId = trim((string) ($args['file_id'] ?? ''));
        if ($fileId === '') {
            throw new InvalidArgumentException('file_id is required.');
        }

        $updated = $this->driveService->renameFile($conn, $fileId, (string) ($args['name'] ?? ''));
        $this->audit->log('google_drive_file_renamed', $conn, "MCP renamed Google Drive item {$fileId} to '{$updated['name']}'");

        return $updated;
    }

    protected function moveDriveFile(array $args): array
    {
        $conn = $this->requireDriveConnection();
        $fileId = trim((string) ($args['file_id'] ?? ''));
        $targetFolderId = trim((string) ($args['target_folder_id'] ?? ''));
        if ($fileId === '' || $targetFolderId === '') {
            throw new InvalidArgumentException('file_id and target_folder_id are required.');
        }

        $updated = $this->driveService->moveFile($conn, $fileId, $targetFolderId);
        $this->audit->log('google_drive_file_moved', $conn, "MCP moved Google Drive item {$fileId} to folder {$targetFolderId}");

        return $updated;
    }

    protected function deleteDriveFile(array $args): array
    {
        $conn = $this->requireDriveConnection();
        $fileId = trim((string) ($args['file_id'] ?? ''));
        if ($fileId === '') {
            throw new InvalidArgumentException('file_id is required.');
        }

        $permanent = (bool) ($args['permanent'] ?? false);
        $result = $this->driveService->deleteFile($conn, $fileId, $permanent);
        $this->audit->log('google_drive_file_deleted', $conn, "MCP ".($permanent ? 'permanently deleted' : 'trashed')." Google Drive item {$fileId}");

        return $result;
    }

    protected function resolveSlides(array $args, string $platform): array
    {
        if (! isset($args['drive_media_ids'])) {
            return [];
        }
        if (! is_array($args['drive_media_ids'])) {
            throw new InvalidArgumentException('drive_media_ids must be a list of Google Drive file IDs.');
        }
        if ($args['drive_media_ids'] && $platform === 'youtube') {
            throw new InvalidArgumentException('YouTube does not support photo posts. Use drive_file_id for the video.');
        }
        $conn = $args['drive_media_ids'] ? $this->requireDriveConnection() : null;

        return ['drive_media' => $this->driveService->resolveSlides($conn, $args['drive_media_ids'], $platform) ?: null];
    }

    protected function resolveDriveAttachments(array $args): array
    {
        $extra = [];
        $hasDriveInput = array_key_exists('drive_folder_id', $args)
            || ! empty($args['drive_file_id'])
            || ! empty($args['drive_thumbnail_file_id']);

        $conn = null;
        if ($hasDriveInput) {
            $conn = $this->requireDriveConnection();
            $this->driveService->assertDriveLocked($conn);
        }

        if (array_key_exists('drive_folder_id', $args)) {
            $folderId = trim((string) ($args['drive_folder_id'] ?? ''));
            if ($folderId === '') {
                $extra['drive_folder_id'] = null;
                $extra['drive_folder_name'] = null;
            } else {
                $folder = $this->driveService->findOrFetchFile($conn, $folderId);
                if ($conn && $conn->lock_to_default_folder && $folderId !== $conn->default_folder_id && ! $this->driveService->isParentAllowedInLockedTree($conn, $folder?->parent_folder_id)) {
                    throw new InvalidArgumentException('Access is locked to the default Google Drive folder.');
                }
                $extra['drive_folder_id'] = $folderId;
                $extra['drive_folder_name'] = $folder?->name ?? ($conn?->default_folder_id === $folderId ? $conn?->default_folder_name : null);
            }
        }

        if (! empty($args['drive_file_id'])) {
            $file = $this->driveService->findOrFetchFile($conn, (string) $args['drive_file_id']);
            if (! $file || ! $file->is_video) {
                throw new InvalidArgumentException('drive_file_id must refer to a Google Drive video file.');
            }
            if (! $this->driveService->isParentAllowedInLockedTree($conn, $file->parent_folder_id)) {
                throw new InvalidArgumentException('Access is locked to the default Google Drive folder.');
            }
            $extra['drive_file_id'] = $file->drive_file_id;
            $extra['drive_file_name'] = $file->name;
            $extra['drive_file_url'] = $file->web_view_url;
            $extra['drive_mime_type'] = $file->mime_type;
        }
        if (! empty($args['drive_thumbnail_file_id'])) {
            $thumb = $this->driveService->findOrFetchFile($conn, (string) $args['drive_thumbnail_file_id']);
            if (! $thumb || ! $thumb->is_image) {
                throw new InvalidArgumentException('drive_thumbnail_file_id must refer to a Google Drive image file.');
            }
            if (! $this->driveService->isParentAllowedInLockedTree($conn, $thumb->parent_folder_id)) {
                throw new InvalidArgumentException('Access is locked to the default Google Drive folder.');
            }
            $extra['drive_thumbnail_file_id'] = $thumb->drive_file_id;
        }

        return $extra;
    }

    protected function listCompetitors(array $args): array
    {
        $q = SocialCompetitor::query()
            ->with([
                'account:id,platform,account_name,handle,followers_count,views_count,posts_count,engagement_rate,analytics_cache',
                'brand:id,name',
            ]);

        if (! empty($args['platform'])) {
            $q->where('platform', (string) $args['platform']);
        }
        if (! empty($args['brand_id'])) {
            $q->where('social_brand_id', (int) $args['brand_id']);
        }

        $refresh = (bool) ($args['refresh'] ?? false);
        $items = $q->latest()->get()->map(function (SocialCompetitor $c) use ($refresh) {
            if ($refresh && in_array($c->platform, ['youtube', 'instagram'], true)) {
                try {
                    $c = $this->competitorSync->syncCompetitor($c);
                } catch (\Throwable) {
                    // sync_error is recorded on the competitor model
                }
            }
            $arr = $c->toArray();
            $arr['benchmark'] = $this->competitorSync->buildBenchmark($c);
            return $arr;
        })->all();

        return [
            'source' => $refresh ? 'live' : 'cache',
            'items' => $items,
        ];
    }

    protected function getCompetitorDetails(array $args): array
    {
        $competitor = SocialCompetitor::findOrFail((int) ($args['competitor_id'] ?? 0));
        $refresh = (bool) ($args['refresh'] ?? false);

        if ($refresh) {
            $competitor = $this->competitorSync->syncCompetitor($competitor);
        } else {
            $competitor->load([
                'account:id,platform,account_name,handle,followers_count,views_count,posts_count,engagement_rate,analytics_cache',
                'brand:id,name',
                'snapshots' => fn ($q) => $q->latest('recorded_date')->limit(30),
            ]);
        }

        $arr = $competitor->toArray();
        $arr['source'] = $refresh ? 'live' : 'cache';
        $arr['benchmark'] = $this->competitorSync->buildBenchmark($competitor);

        return $arr;
    }

    protected function addCompetitor(array $args): array
    {
        $platform = (string) ($args['platform'] ?? '');
        if (! in_array($platform, SocialCompetitor::PLATFORMS, true)) {
            throw new InvalidArgumentException('platform must be youtube, instagram, or facebook.');
        }

        $handle = trim((string) ($args['handle'] ?? ''));
        if ($handle === '') {
            throw new InvalidArgumentException('handle is required.');
        }

        $competitor = SocialCompetitor::create([
            'platform' => $platform,
            'handle' => $handle,
            'channel_name' => ltrim($handle, '@'),
            'social_brand_id' => isset($args['social_brand_id']) ? (int) $args['social_brand_id'] : null,
            'social_account_id' => isset($args['social_account_id']) ? (int) $args['social_account_id'] : null,
            'last_checked_at' => now(),
        ]);

        if (in_array($platform, ['youtube', 'instagram'], true)) {
            try {
                $competitor = $this->competitorSync->syncCompetitor($competitor);
            } catch (\Throwable $e) {
                $competitor->delete();
                throw $e;
            }
        }

        $this->audit->log('competitor_added', $competitor, "MCP added competitor {$competitor->channel_name} ({$competitor->platform})");

        $arr = $competitor->toArray();
        $arr['benchmark'] = $this->competitorSync->buildBenchmark($competitor);

        return $arr;
    }

    protected function removeCompetitor(array $args): array
    {
        $competitor = SocialCompetitor::findOrFail((int) ($args['competitor_id'] ?? 0));
        $id = $competitor->id;
        $name = $competitor->channel_name;
        $competitor->delete();

        return ['deleted' => true, 'id' => $id, 'channel_name' => $name];
    }

    protected function replyToComment(array $args): array
    {
        $account = SocialAccount::findOrFail((int) ($args['account_id'] ?? 0));
        $commentId = trim((string) ($args['comment_id'] ?? ''));
        $text = trim((string) ($args['text'] ?? ''));

        $reply = $this->socialSync->replyToMediaComment($account, $commentId, $text);
        $this->audit->log('social_comment_replied', $account, "MCP replied to {$account->platform} comment {$commentId}");

        return $reply;
    }
}
