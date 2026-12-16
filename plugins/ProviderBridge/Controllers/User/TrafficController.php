<?php

namespace Plugin\ProviderBridge\Controllers\User;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Services\TrafficReadService;

class TrafficController
{
    public function __construct(private readonly TrafficReadService $traffic) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'days' => 'sometimes|integer|between:1,90',
            'source' => 'prohibited',
        ]);
        $user = User::query()->findOrFail($request->user()->id);

        return response()->json(['data' => $this->traffic->forCustomer(
            $user, (int) ($input['days'] ?? 30)
        )])->header('Cache-Control', 'no-store, private');
    }

    public function summary(Request $request): JsonResponse
    {
        $user = User::query()->findOrFail($request->user()->id);

        return response()->json(['data' => $this->traffic->summaryForCustomer($user)])
            ->header('Cache-Control', 'no-store, private');
    }
}
