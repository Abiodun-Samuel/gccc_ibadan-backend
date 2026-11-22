<?php

namespace App\Http\Controllers;

use App\Http\Requests\MoveMatPersonRequest;
use App\Services\MatService;
use Illuminate\Http\JsonResponse;

/**
 * Admin side of the hangout's mats: see who sits where, move someone (with
 * the children on their mat) to another mat or a new one, or regroup
 * everyone. Each reply has every mat.
 */
class HangoutMatController extends Controller
{
    public function __construct(private readonly MatService $mats) {}

    /** GET /api/admin/hangout/mats */
    public function index(): JsonResponse
    {
        return $this->successResponse($this->mats->forAdmin(), 'Mats retrieved.');
    }

    /** POST /api/admin/hangout/mats/regroup */
    public function regroup(): JsonResponse
    {
        $count = $this->mats->regroup();

        return $this->successResponse($this->mats->forAdmin(), "Regrouped everyone onto {$count} " . ($count === 1 ? 'mat' : 'mats') . '.');
    }

    /** PATCH /api/admin/hangout/mats/people/{kind}/{id}: kind is adult or child. */
    public function move(MoveMatPersonRequest $request, string $kind, int $id): JsonResponse
    {
        $matId = $request->validated('mat_id');
        $message = $this->mats->move($kind, $id, $matId === null ? null : (int) $matId);

        return $this->successResponse($this->mats->forAdmin(), $message);
    }
}
