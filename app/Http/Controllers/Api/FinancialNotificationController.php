<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FinancialNotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FinancialNotificationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return FinancialNotificationResource::collection(
            $request->user()->financialNotifications()
                ->latest('created_at')
                ->latest('id')
                ->paginate(20),
        );
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->effectivePreferences($request->user()->notification_preferences)]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $events = 'salary_confirmed,split_completed,payout_succeeded,payout_failed,payout_reversed';
        $validated = $request->validate([
            'email' => ['sometimes', 'array:'.$events],
            'email.salary_confirmed' => ['sometimes', 'boolean'],
            'email.split_completed' => ['sometimes', 'boolean'],
            'email.payout_succeeded' => ['sometimes', 'boolean'],
            'email.payout_failed' => ['sometimes', 'boolean'],
            'email.payout_reversed' => ['sometimes', 'boolean'],
            'in_app' => ['sometimes', 'array:'.$events],
            'in_app.salary_confirmed' => ['sometimes', 'boolean'],
            'in_app.split_completed' => ['sometimes', 'boolean'],
            'in_app.payout_succeeded' => ['sometimes', 'boolean'],
            'in_app.payout_failed' => ['sometimes', 'boolean'],
            'in_app.payout_reversed' => ['sometimes', 'boolean'],
        ]);
        $preferences = array_replace_recursive(
            $this->effectivePreferences($request->user()->notification_preferences),
            $validated,
        );
        $request->user()->update(['notification_preferences' => $preferences]);

        return response()->json(['data' => $preferences]);
    }

    private function effectivePreferences(?array $saved): array
    {
        $defaults = ['salary_confirmed' => true, 'split_completed' => true, 'payout_succeeded' => true, 'payout_failed' => true, 'payout_reversed' => true];

        return array_replace_recursive(['email' => $defaults, 'in_app' => $defaults], $saved ?? []);
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        $record = $request->user()->financialNotifications()->where('uuid', $notification)->firstOrFail();

        if ($record->read_at === null) {
            $record->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['data' => ['uuid' => $record->uuid, 'read_at' => $record->fresh()->read_at?->toISOString()]]);
    }
}
