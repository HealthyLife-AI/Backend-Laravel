<?php

namespace App\Http\Controllers\Api\Notifications;

use App\Http\Controllers\Controller;
use App\Models\PatientNotification;
use App\Support\ReaderLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;

/** The patient's notification inbox. Only ever their own rows. */
class MyNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['nullable', Rule::in(PatientNotification::CATEGORIES)],
            'unread' => ['nullable', 'boolean'],
        ]);

        $page = $this->mine()
            ->when($data['category'] ?? null, fn ($q, $category) => $q->where('category', $category))
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (PatientNotification $n) => $this->present($n, $request))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function unreadCount(): JsonResponse
    {
        return response()->json(['unread' => $this->mine()->whereNull('read_at')->count()]);
    }

    public function read(string $id, Request $request): JsonResponse
    {
        $notification = $this->mine()->findOrFail($id);

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json($this->present($notification, $request));
    }

    public function readAll(): JsonResponse
    {
        $updated = $this->mine()->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['marked' => $updated]);
    }

    private function mine()
    {
        return PatientNotification::query()->where('user_id', Auth::id());
    }

    /**
     * The texts are written when the notification is sent, in the language of the patient's app. A reader who says which
     * language it is showing (the website) gets them in that one: they are fixed sentences, one per type.
     *
     * @return array<string, mixed>
     */
    private function present(PatientNotification $n, Request $request): array
    {
        $lang = ReaderLanguage::asked($request);
        $text = $lang !== null && Lang::hasForLocale("notifications.{$n->type}", $lang)
            ? trans("notifications.{$n->type}", [], $lang)
            : ['title' => $n->title, 'body' => $n->body];

        return [
            'id' => $n->id,
            'category' => $n->category,
            'type' => $n->type,
            'title' => $text['title'],
            'body' => $text['body'],
            'data' => $n->data ?? (object) [],
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at->toIso8601String(),
            'updated_at' => $n->updated_at->toIso8601String(),
        ];
    }
}
