<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateHangoutSettingsRequest;
use App\Services\HangoutRegistrationService;
use Illuminate\Http\JsonResponse;

/**
 * Admin: the hangout's registration switches. Closing registration stops new
 * people registering; those already registered can still update. The other
 * switch stops members adding children when they update. Once the hangout
 * starts, nothing changes whatever the switches say (`updates_open`).
 */
class HangoutSettingsController extends Controller
{
    public function __construct(private readonly HangoutRegistrationService $service) {}

    /** GET /api/admin/hangout/settings */
    public function show(): JsonResponse
    {
        return $this->successResponse($this->service->settings(), 'Registration settings retrieved.');
    }

    /** PATCH /api/admin/hangout/settings: new_registrations_open and/or children_can_be_added. */
    public function update(UpdateHangoutSettingsRequest $request): JsonResponse
    {
        $message = $this->service->updateSettings($request->changes());

        return $this->successResponse($this->service->settings(), $message);
    }
}
