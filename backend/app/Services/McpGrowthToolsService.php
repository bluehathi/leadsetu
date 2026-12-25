<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Models\SocialIdea;
use App\Models\SocialKeyword;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * MCP tools for ideas, keywords and publishing problems. LeadSetu stores the research;
 * the connected AI does it, so nothing here generates ideas or metrics.
 */
class McpGrowthToolsService
{
    public const WRITE_TOOLS = [
        'save_ideas', 'update_idea', 'convert_idea_to_draft', 'save_keywords', 'delete_keyword', 'resolve_publish_review',
    ];

    /** A due post still waiting after this long means the server's scheduler is not running. */
    protected const OVERDUE_MINUTES = 10;

    public function __construct(
        protected SocialGrowthService $growth,
        protected SocialPublishService $publisher,
        protected ActivityLogService $audit,
    ) {
    }

    public function readTools(): array
    {
        $platform = ['type' => 'string', 'enum' => SocialContent::PLATFORMS];
        $limit = ['type' => 'integer', 'description' => 'Max rows (1-100, default 25)'];

        return [
            $this->tool('get_attention_items', 'List everything that needs the user: failed, retrying, overdue or unconfirmed posts, failed first comments, scheduled posts that would fail, and disconnected channels. The user rarely opens LeadSetu, so call this at the start of Growth Studio work and tell them about anything it returns.'),
            $this->tool('list_ideas', 'List saved content ideas. Check these before researching new ones.', [
                'status' => ['type' => 'string', 'enum' => SocialIdea::STATUSES],
                'platform' => $platform,
                'social_account_id' => ['type' => 'integer'],
                'limit' => $limit,
            ]),
            $this->tool('list_keywords', 'List saved keyword research. A null metric means it was never measured.', [
                'platform' => ['type' => 'string', 'enum' => SocialKeyword::PLATFORMS],
                'search' => ['type' => 'string'],
                'limit' => $limit,
            ]),
        ];
    }

    public function writeTools(): array
    {
        return [
            $this->tool('save_ideas', 'Save content ideas you researched for a channel. First read the channel strategy (list_social_accounts), its results (get_channel_analytics), competitors (list_competitors) and existing ideas (list_ideas). Write in the channel\'s own language and niche. Ideas whose title is already saved for the channel are skipped.', [
                'social_account_id' => ['type' => 'integer', 'description' => 'Channel the ideas are for, from list_social_accounts'],
                'ideas' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 20,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'hook' => ['type' => 'string', 'description' => 'Opening line'],
                            'angle' => ['type' => 'string', 'description' => 'Short label for the approach'],
                            'target_keyword' => ['type' => 'string'],
                            'rationale' => ['type' => 'string', 'description' => 'The evidence for this idea, e.g. the past post, competitor video or trend it builds on'],
                            'source' => ['type' => 'string', 'description' => 'Where the evidence came from, e.g. channel analytics, competitor, vidIQ'],
                            'predicted_score' => ['type' => 'integer', 'description' => '0-100. Only from a scoring tool; leave out otherwise'],
                        ],
                        'required' => ['title', 'rationale'],
                    ],
                ],
            ], ['social_account_id', 'ideas']),
            $this->tool('update_idea', 'Edit an idea, or save or dismiss it.', [
                'idea_id' => ['type' => 'integer'],
                'status' => ['type' => 'string', 'enum' => ['new', 'saved', 'dismissed']],
                'title' => ['type' => 'string'],
                'hook' => ['type' => 'string'],
                'angle' => ['type' => 'string'],
                'target_keyword' => ['type' => 'string'],
                'rationale' => ['type' => 'string'],
            ], ['idea_id']),
            $this->tool('convert_idea_to_draft', 'Turn an idea into a Content Planner draft. Then complete it with update_content_plan.', [
                'idea_id' => ['type' => 'integer'],
                'social_account_id' => ['type' => 'integer', 'description' => 'Target channel (default: the channel the idea was saved for)'],
            ], ['idea_id']),
            $this->tool('save_keywords', 'Save keyword research. Existing keywords are updated, and only with the fields you send. Metrics must come from a real tool such as vidIQ or YouTube, named in source. Never estimate them: leave out what you did not measure.', [
                'keywords' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 50,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'keyword' => ['type' => 'string'],
                            'platform' => ['type' => 'string', 'enum' => SocialKeyword::PLATFORMS],
                            'social_account_id' => ['type' => 'integer'],
                            'search_volume' => ['type' => 'integer', 'description' => 'Monthly searches'],
                            'competition_score' => ['type' => 'integer', 'description' => '0-100'],
                            'overall_score' => ['type' => 'integer', 'description' => '0-100'],
                            'trend' => ['type' => 'string', 'enum' => SocialKeyword::TRENDS],
                            'related_tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'source' => ['type' => 'string', 'description' => 'Tool the metrics came from. Required with any metric'],
                            'notes' => ['type' => 'string'],
                        ],
                        'required' => ['keyword', 'platform'],
                    ],
                ],
            ], ['keywords']),
            $this->tool('delete_keyword', 'Delete a saved keyword.', ['keyword_id' => ['type' => 'integer']], ['keyword_id']),
            $this->tool('resolve_publish_review', 'Settle a post in publish_state needs_review, which may or may not be live. Only call this after the user has checked the channel, or you have seen the post there yourself. is_live=false publishes it again, so a wrong answer posts it twice.', [
                'content_id' => ['type' => 'integer'],
                'is_live' => ['type' => 'boolean'],
                'published_url' => ['type' => 'string', 'description' => 'Link to the live post, if known'],
            ], ['content_id', 'is_live']),
        ];
    }

    public function handles(string $name): bool
    {
        return in_array($name, self::WRITE_TOOLS, true) || in_array($name, ['get_attention_items', 'list_ideas', 'list_keywords'], true);
    }

    public function call(string $name, array $args, int $limit): array
    {
        return match ($name) {
            'get_attention_items' => $this->attentionItems(),
            'list_ideas' => $this->listIdeas($args, $limit),
            'list_keywords' => $this->listKeywords($args, $limit),
            'save_ideas' => $this->saveIdeas($args),
            'update_idea' => $this->updateIdea($args),
            'convert_idea_to_draft' => $this->convertIdea($args),
            'save_keywords' => $this->saveKeywords($args),
            'delete_keyword' => $this->deleteKeyword($args),
            'resolve_publish_review' => $this->resolveReview($args),
        };
    }

    protected function attentionItems(): array
    {
        $posts = SocialContent::query()->with('account:id,platform,account_name,handle')
            ->where(function ($q) {
                $q->whereIn('publish_state', ['failed', 'needs_review', 'retrying'])
                    ->orWhereNotNull('publish_error')
                    ->orWhere(fn ($q) => $q->where('status', 'published')->whereNotNull('first_comment_error')
                        ->where('published_at', '>=', now()->subDays(7)))
                    ->orWhere(fn ($q) => $q->where('status', 'scheduled')->whereNull('publish_state')
                        ->where('scheduled_at', '<', now()->subMinutes(self::OVERDUE_MINUTES)))
                    ->orWhere(fn ($q) => $q->where('status', 'scheduled')->whereNotNull('pre_publish_issues')
                        ->whereNotIn('pre_publish_issues', ['[]', 'null']));
            })
            ->latest('updated_at')
            ->limit(50)
            ->get()
            ->map(function (SocialContent $c) {
                [$problem, $detail, $next] = match (true) {
                    $c->publish_state === 'needs_review' => ['may_already_be_live', $c->publish_last_error, 'Ask the user to check the channel, then call resolve_publish_review.'],
                    $c->publish_state === 'retrying' => ['retrying', $c->publish_last_error, 'LeadSetu retries automatically. No action needed.'],
                    $c->publish_error !== null => ['publish_failed', $c->publish_error, 'Fix the cause, then call publish_content_now or set a new scheduled_at.'],
                    $c->status === 'published' => ['first_comment_failed', $c->first_comment_error, 'Call update_first_comment to try again.'],
                    $c->scheduled_at?->lt(now()->subMinutes(self::OVERDUE_MINUTES)) => ['overdue', 'The scheduled time passed but publishing never started.', 'Tell the user the server scheduler (php artisan schedule:run) may not be running.'],
                    default => ['will_fail_when_due', implode(' ', (array) $c->pre_publish_issues), 'Fix this before the scheduled time.'],
                };

                return [
                    'content_id' => $c->id,
                    'title' => $c->title,
                    'channel' => $c->account?->account_name,
                    'platform' => $c->platform,
                    'problem' => $problem,
                    'detail' => $detail,
                    'next_step' => $next,
                    'scheduled_at' => $c->scheduled_at?->toIso8601String(),
                    'next_attempt_at' => $c->next_publish_attempt_at?->toIso8601String(),
                ];
            });

        $accounts = SocialAccount::query()
            ->where(fn ($q) => $q->where('status', 'needs_reauth')->orWhereNotNull('connection_error'))
            ->withCount(['contents as scheduled_posts' => fn ($q) => $q->where('status', 'scheduled')])
            ->get()
            ->map(fn (SocialAccount $a) => [
                'social_account_id' => $a->id,
                'channel' => $a->account_name,
                'platform' => $a->platform,
                'problem' => $a->status === 'needs_reauth' ? 'disconnected' : 'connection_unstable',
                'detail' => $a->connection_error,
                'since' => ($a->connection_error_at ?? $a->last_synced_at)?->toIso8601String(),
                'scheduled_posts_affected' => $a->scheduled_posts,
                'next_step' => $a->status === 'needs_reauth'
                    ? 'The user must reconnect it in LeadSetu: Growth Studio > Accounts > Reconnect.'
                    : 'LeadSetu keeps trying. No action needed yet.',
            ]);

        return ['all_clear' => $posts->isEmpty() && $accounts->isEmpty(), 'channels' => $accounts->all(), 'posts' => $posts->all()];
    }

    protected function listIdeas(array $args, int $limit): array
    {
        $args = $this->validate($args, [
            'status' => ['sometimes', Rule::in(SocialIdea::STATUSES)],
            'platform' => ['sometimes', Rule::in(SocialIdea::PLATFORMS)],
            'social_account_id' => ['sometimes', 'integer'],
        ]);

        return SocialIdea::query()->with('account:id,platform,account_name,handle')->where($args)
            ->latest('id')->limit($limit)->get()->toArray();
    }

    protected function listKeywords(array $args, int $limit): array
    {
        $args = $this->validate($args, [
            'platform' => ['sometimes', Rule::in(SocialKeyword::PLATFORMS)],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);

        return SocialKeyword::query()
            ->when($args['platform'] ?? null, fn ($q, $p) => $q->where('platform', $p))
            ->when($args['search'] ?? null, fn ($q, $s) => $q->where('keyword', 'like', "%{$s}%"))
            ->latest('updated_at')->limit($limit)->get()->toArray();
    }

    protected function saveIdeas(array $args): array
    {
        $args = $this->validate($args, [
            'social_account_id' => ['required', 'integer'],
            'ideas' => ['required', 'array', 'min:1', 'max:20'],
            'ideas.*.title' => ['required', 'string', 'max:255'],
            'ideas.*.rationale' => ['required', 'string', 'max:2000'],
            'ideas.*.hook' => ['nullable', 'string', 'max:1000'],
            'ideas.*.angle' => ['nullable', 'string', 'max:255'],
            'ideas.*.target_keyword' => ['nullable', 'string', 'max:120'],
            'ideas.*.source' => ['nullable', 'string', 'max:100'],
            'ideas.*.predicted_score' => ['nullable', 'integer', 'between:0,100'],
        ]);
        $account = SocialAccount::findOrFail($args['social_account_id']);

        $saved = [];
        $skipped = [];
        foreach ($args['ideas'] as $idea) {
            $title = trim($idea['title']);
            if (SocialIdea::query()->where('social_account_id', $account->id)->where('title', $title)->exists()) {
                $skipped[] = $title;
                continue;
            }
            $saved[] = SocialIdea::create(array_merge($idea, [
                'title' => $title,
                'social_account_id' => $account->id,
                'platform' => $account->platform,
                'status' => 'new',
            ]))->toArray();
        }
        if ($saved) {
            $this->audit->log('social_ideas_saved', $account, 'MCP saved '.count($saved)." idea(s) for {$account->account_name}");
        }

        return ['saved' => $saved, 'skipped_duplicates' => $skipped];
    }

    protected function updateIdea(array $args): array
    {
        $args = $this->validate($args, [
            'idea_id' => ['required', 'integer'],
            'status' => ['sometimes', Rule::in(['new', 'saved', 'dismissed'])],
            'title' => ['sometimes', 'string', 'min:1', 'max:255'],
            'hook' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'angle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'target_keyword' => ['sometimes', 'nullable', 'string', 'max:120'],
            'rationale' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $idea = SocialIdea::findOrFail($args['idea_id']);
        $idea->update(array_diff_key($args, ['idea_id' => true]));

        return $idea->fresh()->toArray();
    }

    protected function convertIdea(array $args): array
    {
        $args = $this->validate($args, [
            'idea_id' => ['required', 'integer'],
            'social_account_id' => ['sometimes', 'integer'],
        ]);
        $idea = SocialIdea::findOrFail($args['idea_id']);
        if ($idea->status === 'converted') {
            throw new InvalidArgumentException('This idea was already converted to a draft.');
        }
        $accountId = $args['social_account_id'] ?? $idea->social_account_id;
        if (! $accountId) {
            throw new InvalidArgumentException('This idea has no channel. Pass social_account_id.');
        }

        $content = $this->growth->convertIdeaToDraft($idea, SocialAccount::findOrFail($accountId)->id);
        $this->audit->log('social_content_created', $content, "MCP converted idea #{$idea->id} to a draft: {$content->title}");

        return $content->load('account:id,platform,account_name,handle')->toArray();
    }

    protected function saveKeywords(array $args): array
    {
        $metrics = ['search_volume', 'competition_score', 'overall_score', 'trend'];
        $args = $this->validate($args, [
            'keywords' => ['required', 'array', 'min:1', 'max:50'],
            'keywords.*.keyword' => ['required', 'string', 'max:120'],
            'keywords.*.platform' => ['required', Rule::in(SocialKeyword::PLATFORMS)],
            'keywords.*.social_account_id' => ['nullable', 'integer'],
            'keywords.*.search_volume' => ['nullable', 'integer', 'between:0,4294967295'],
            'keywords.*.competition_score' => ['nullable', 'integer', 'between:0,100'],
            'keywords.*.overall_score' => ['nullable', 'integer', 'between:0,100'],
            'keywords.*.trend' => ['nullable', Rule::in(SocialKeyword::TRENDS)],
            'keywords.*.related_tags' => ['nullable', 'array', 'max:30'],
            'keywords.*.related_tags.*' => ['string', 'max:100'],
            'keywords.*.source' => ['nullable', 'string', 'max:100'],
            'keywords.*.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // Check everything first, so a bad row never leaves half the list saved.
        foreach ($args['keywords'] as $row) {
            $measured = array_filter(array_intersect_key($row, array_flip($metrics)), fn ($v) => $v !== null);
            if ($measured && blank($row['source'] ?? null)) {
                throw new InvalidArgumentException("'{$row['keyword']}' has metrics but no source. Name the tool they came from, or leave the metrics out.");
            }
            if (! empty($row['social_account_id'])) {
                SocialAccount::findOrFail($row['social_account_id']);
            }
        }

        $saved = [];
        foreach ($args['keywords'] as $row) {
            $key = ['keyword' => trim($row['keyword']), 'platform' => $row['platform']];
            if (array_intersect_key($row, array_flip($metrics))) {
                $row['researched_at'] = now();
            }
            $saved[] = SocialKeyword::updateOrCreate($key, array_diff_key($row, $key))->toArray();
        }
        $this->audit->log('social_keywords_saved', null, 'MCP saved '.count($saved).' keyword(s)');

        return ['saved' => $saved];
    }

    protected function deleteKeyword(array $args): array
    {
        $keyword = SocialKeyword::findOrFail((int) ($args['keyword_id'] ?? 0));
        $keyword->delete();
        $this->audit->log('social_keyword_deleted', $keyword, "MCP deleted keyword: {$keyword->keyword}");

        return ['deleted' => true, 'keyword_id' => $keyword->id];
    }

    protected function resolveReview(array $args): array
    {
        $args = $this->validate($args, [
            'content_id' => ['required', 'integer'],
            'is_live' => ['required', 'boolean'],
            'published_url' => ['nullable', 'url', 'max:500'],
        ]);
        $content = $this->publisher->resolveReview(
            SocialContent::findOrFail($args['content_id']),
            (bool) $args['is_live'],
            $args['published_url'] ?? null,
        );
        $this->audit->log(
            'social_content_publish_resolved',
            $content,
            $args['is_live'] ? "MCP confirmed '{$content->title}' is live" : "MCP confirmed '{$content->title}' is not live and requested publishing again",
        );

        return $content->toArray();
    }

    protected function validate(array $args, array $rules): array
    {
        $validator = Validator::make($args, $rules);
        if ($validator->fails()) {
            throw new InvalidArgumentException(implode(' ', $validator->errors()->all()));
        }

        return $validator->validated();
    }

    protected function tool(string $name, string $description, array $properties = [], array $required = []): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => $properties ?: (object) []] + ($required ? ['required' => $required] : []),
        ];
    }
}
