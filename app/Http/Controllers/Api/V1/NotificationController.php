<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The person's notifications for the app's Notifications screen: the same
 * ones the website's page shows. They belong to the person, not to an
 * organization; each says which organization it is about.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $limit = min(100, max(1, (int) $request->integer('limit', 50)));
        $user = $this->user($request);

        $notifications = $user->notifications()->latest()->limit($limit + 1)->get();

        return response()->json([
            'data' => $notifications->take($limit)->map(fn (DatabaseNotification $n) => $this->present($n))->values(),
            'has_more' => $notifications->count() > $limit,
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    /** How many are unread, for the red dot. */
    public function unread(Request $request): JsonResponse
    {
        return response()->json(['unread' => $this->user($request)->unreadNotifications()->count()]);
    }

    /** Opening the screen counts as seeing them, as on the website. */
    public function markRead(Request $request): Response
    {
        $this->user($request)->unreadNotifications()->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->user($request)->notifications()->whereKey($id)->delete();

        return response()->noContent();
    }

    public function clear(Request $request): Response
    {
        $this->user($request)->notifications()->delete();

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(DatabaseNotification $notification): array
    {
        /** @var array<string, mixed> $data */
        $data = $notification->data;
        $url = is_string($data['url'] ?? null) ? $data['url'] : '';

        // Older notifications carry only the link; the ids are in it.
        $organizationId = $data['organization_id'] ?? null;
        $entryId = $data['entry_id'] ?? null;
        $perkId = $data['perk_id'] ?? null;
        $billId = $data['bill_id'] ?? null;
        if (preg_match('#/entries/(\d+)/([^/?\#]+)#', $url, $m) === 1) {
            $organizationId ??= (int) $m[1];
            $entryId ??= rawurldecode($m[2]);
        } elseif (preg_match('#/perks/(\d+)/(\d+)#', $url, $m) === 1) {
            $organizationId ??= (int) $m[1];
            $perkId ??= (int) $m[2];
        }

        return [
            'id' => $notification->id,
            'kind' => $data['kind'] ?? null,
            'author' => $data['author'] ?? null,
            'author_avatar' => isset($data['author_id']) ? User::query()->whereKey((int) $data['author_id'])->first()?->apiAvatarUrl() : null,
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
            'organization' => $data['organization'] ?? null,
            'organization_id' => $organizationId !== null ? (int) $organizationId : null,
            'entry_id' => $entryId,
            'perk_id' => $perkId !== null ? (int) $perkId : null,
            'bill_id' => $billId,
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
