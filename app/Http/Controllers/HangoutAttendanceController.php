<?php

namespace App\Http\Controllers;

use App\Http\Requests\MarkHangoutAttendanceRequest;
use App\Http\Requests\SaveHangoutFeedbackRequest;
use App\Http\Resources\HangoutRegistrationResource;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Services\HangoutTickListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Admin, on the day of the hangout: who came (each adult, and each child on
 * their registration), what each adult said about it (feedback), and
 * whether their pledge has come in.
 *
 * Marking someone present records the time; marking them present again keeps
 * the first time, and unmarking clears it. None of this changes a
 * registration's "last updated", which stays the member's own. Each reply has
 * the registration as the admin list shows it, with its children.
 */
class HangoutAttendanceController extends Controller
{
    public const REGISTRATION_GONE = 'That registration has been deleted. Refresh to see the latest registrations.';

    public const CHILD_GONE = 'That child isn’t on this registration any more. Refresh to see the latest registrations.';

    /**
     * PATCH /api/admin/hangout/registrations/{id}/attendance
     *
     * `present` marks the adult present or not; with `with_children`, every
     * child on their registration is marked the same way.
     */
    public function registration(MarkHangoutAttendanceRequest $request, int $id): JsonResponse
    {
        $registration = HangoutRegistration::with('children')->find($id);
        if (!$registration) {
            return $this->errorResponse(self::REGISTRATION_GONE, Response::HTTP_NOT_FOUND);
        }

        $present = $request->boolean('present');
        $children = $request->boolean('with_children') ? $registration->children : collect();
        DB::transaction(function () use ($registration, $children, $present) {
            self::mark($registration, $present);
            $children->each(fn(HangoutRegistrationChild $child) => self::mark($child, $present));
        });

        $count = $children->count();
        $who = $registration->full_name . match ($count) {
            0       => '',
            1       => ' and their child',
            default => " and their {$count} children",
        };
        $message = $present
            ? "Marked {$who} present."
            : "{$who} " . ($count ? 'are' : 'is') . ' no longer marked present.';

        return $this->reply($registration->id, $message);
    }

    /**
     * PATCH /api/admin/hangout/registrations/{registration}/children/{child}/attendance
     *
     * Marks one child present or not; the adult and their other children stay
     * as they are. A child's row is made again each time the parent updates,
     * so an id from before an update is gone: 404, to refresh.
     */
    public function child(MarkHangoutAttendanceRequest $request, int $registration, int $child): JsonResponse
    {
        $found = HangoutRegistrationChild::query()
            ->where('hangout_registration_id', $registration)
            ->find($child);
        if (!$found) {
            return $this->errorResponse(self::CHILD_GONE, Response::HTTP_NOT_FOUND);
        }

        $present = $request->boolean('present');
        self::mark($found, $present);

        return $this->reply(
            $registration,
            $present ? "Marked {$found->full_name} present." : "{$found->full_name} is no longer marked present.",
        );
    }

    /**
     * PATCH /api/admin/hangout/registrations/{id}/feedback
     *
     * Saves what the adult said about the hangout; empty clears it.
     */
    public function feedback(SaveHangoutFeedbackRequest $request, int $id): JsonResponse
    {
        $registration = HangoutRegistration::find($id);
        if (!$registration) {
            return $this->errorResponse(self::REGISTRATION_GONE, Response::HTTP_NOT_FOUND);
        }

        $registration->feedback = $request->feedback();
        if ($registration->isDirty('feedback')) {
            HangoutRegistration::withoutTimestamps(fn() => $registration->save());
        }

        return $this->reply(
            $registration->id,
            $registration->feedback === null ? "Cleared {$registration->full_name}’s feedback." : "Saved {$registration->full_name}’s feedback.",
        );
    }

    /**
     * PATCH /api/admin/hangout/registrations/{id}/support: received (true or false).
     *
     * Records that the adult's pledge has come in (the time), or not. Only
     * for a registration with a pledge.
     */
    public function support(Request $request, int $id): JsonResponse
    {
        $request->validate(
            ['received' => ['required', 'boolean']],
            ['received.required' => 'Say whether the pledge has come in.', 'received.boolean' => 'Received can only be yes or no.'],
        );
        $registration = HangoutRegistration::find($id);
        if (!$registration) {
            return $this->errorResponse(self::REGISTRATION_GONE, Response::HTTP_NOT_FOUND);
        }
        if ($registration->support_amount === null) {
            return $this->errorResponse("{$registration->full_name} hasn’t pledged anything.", Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $received = $request->boolean('received');
        HangoutTickListService::stamp($registration, 'support_received_at', $received);

        return $this->reply(
            $registration->id,
            $received ? "{$registration->full_name}’s pledge has come in." : "{$registration->full_name}’s pledge is no longer marked as received.",
        );
    }

    /**
     * Present: the time they were marked (kept if they already were). Not
     * present: none. Their "last updated" stays as it was.
     */
    private static function mark(HangoutRegistration|HangoutRegistrationChild $person, bool $present): void
    {
        HangoutTickListService::stamp($person, 'attended_at', $present);
    }

    /** The registration as the admin list shows it, with its children. */
    private function reply(int $id, string $message): JsonResponse
    {
        $registration = HangoutRegistration::with(['children', 'mat'])->find($id);
        if (!$registration) {
            return $this->errorResponse(self::REGISTRATION_GONE, Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(['registration' => new HangoutRegistrationResource($registration)], $message);
    }
}
