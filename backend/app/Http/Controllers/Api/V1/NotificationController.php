<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $workspaceId = (int) $user->workspace_id;
        $limit = max(1, min(100, (int) $request->query('limit', 30)));

        $baseQuery = $user->notifications()
            ->where('data->workspace_id', $workspaceId);

        $unreadCount = (clone $baseQuery)->whereNull('read_at')->count();

        if ($request->boolean('unread')) {
            $baseQuery->whereNull('read_at');
        }

        if ($category = trim((string) $request->query('category', ''))) {
            $baseQuery->where('data->category', $category);
        }

        $items = $baseQuery
            ->latest('created_at')
            ->limit($limit)
            ->get()
            ->map(fn ($n) => [
                'id' => $n->id,
                'category' => $n->data['category'] ?? 'system',
                'event' => $n->data['event'] ?? 'notification',
                'severity' => $n->data['severity'] ?? 'info',
                'title' => $n->data['title'] ?? 'Notification',
                'body' => $n->data['body'] ?? '',
                'action_url' => $n->data['action_url'] ?? null,
                'meta' => $n->data['meta'] ?? [],
                'read_at' => $n->read_at?->toIso8601String(),
                'created_at' => $n->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'data' => $items,
            'unread_count' => $unreadCount,
        ]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $notification = $user->notifications()
            ->where('data->workspace_id', (int) $user->workspace_id)
            ->findOrFail($id);

        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        return response()->json(['data' => ['id' => $notification->id, 'read_at' => $notification->read_at?->toIso8601String()]]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->unreadNotifications()
            ->where('data->workspace_id', (int) $user->workspace_id)
            ->update(['read_at' => now()]);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $notification = $user->notifications()
            ->where('data->workspace_id', (int) $user->workspace_id)
            ->findOrFail($id);

        $notification->delete();

        return response()->json(null, 204);
    }
}
