<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Support\AccountActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Which patients still use the app and which stopped, for whoever runs the platform: a file number, the
 * nutritionist and a time. Who the patient is stays with their nutritionist, as the privacy policy tells them
 * (section 6), so no name, contact or health data is sent, and a search for a name finds nobody.
 */
class AdminClientController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        // Optional; a value it does not know shows everyone.
        $activity = AccountActivity::tryFrom((string) $request->query('activity', ''));

        // Patients in follow-up; demo patients are left out, as in the overview's counts.
        $found = fn (): Builder => Subscriber::withoutGlobalScopes()->notDemo()->inFollowUp()->when($term !== '', fn ($q) => $q->where(
            fn ($w) => $w->where('code', 'like', "%{$term}%")->orWhereHas('nutritionist', fn ($n) => $n->where('name', 'like', "%{$term}%"))
        ));

        $page = ($activity === null ? $found() : $activity->narrow($found()))
            ->withLastSession()
            ->with('nutritionist:id,name')
            // id breaks created_at ties, so paging is stable.
            ->latest()
            ->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Subscriber $client) => [
                'id' => $client->id,
                'code' => $client->code,
                'nutritionist' => $client->nutritionist->only(['id', 'name']),
                'last_active_at' => $client->lastActiveAt()?->toIso8601String(),
                'activity' => AccountActivity::of($client->lastActiveAt())->value,
                'created_at' => $client->created_at?->toIso8601String(),
            ]),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                ...AccountActivity::summary($found),
            ],
        ]);
    }
}
