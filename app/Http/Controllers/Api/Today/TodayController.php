<?php

namespace App\Http\Controllers\Api\Today;

use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Services\Today\TodaySummary;
use App\Support\ReaderLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Phase 3, B2/B4: the morning message. The patient reads their own; the
 * nutritionist previews exactly what a given patient of hers sees today.
 */
class TodayController extends Controller
{
    public function __construct(private readonly TodaySummary $today) {}

    public function mine(Request $request): JsonResponse
    {
        $subscriber = Auth::user()->subscriberProfile;

        abort_if($subscriber === null, 403, 'This account is not set up as a client.');

        return response()->json($this->today->for($subscriber, lang: ReaderLanguage::of($request)));
    }

    public function forClient(Subscriber $subscriber, Request $request): JsonResponse
    {
        abort_unless($subscriber->belongsToCaller(), 404);

        return response()->json($this->today->for($subscriber, lang: ReaderLanguage::of($request)));
    }
}
