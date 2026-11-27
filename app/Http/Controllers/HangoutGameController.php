<?php

namespace App\Http\Controllers;

use App\Http\Resources\HangoutRegistrationResource;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Services\HangoutRegistrationService;
use App\Services\HangoutTickListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Admin, on the day: games and meals.
 *
 * - Each game's players (every adult and child who picked it), ticked off as
 *   they play, so whoever runs a game can see who has had their turn and who
 *   to call. Each meal's people likewise, ticked off as they collect it.
 * - Changing someone's game or meal. Members can't once the hangout starts,
 *   so only admins can. A new game clears "played" (they haven't played the
 *   new one) and their paintball group (a new paintball player gets one when
 *   the groups are next read); a new meal keeps "served".
 *
 * See HangoutTickListService for the lists.
 */
class HangoutGameController extends Controller
{
    public const PERSON_GONE = 'That person’s registration has changed. Refresh to see the latest players.';

    public function __construct(
        private readonly HangoutRegistrationService $service,
        private readonly HangoutTickListService $lists,
    ) {}

    /** GET /api/admin/hangout/games/players?game=Archery */
    public function players(Request $request): JsonResponse
    {
        $game = $request->validate(
            ['game' => ['required', 'string', Rule::in($this->service->gameNames())]],
            ['game.required' => 'Choose a game.', 'game.in' => 'Choose one of the hangout games.'],
        )['game'];

        return $this->successResponse($this->playersOf($game), "{$game} players retrieved.");
    }

    /** PATCH /api/admin/hangout/games/players/{kind}/{id}: played (true or false). Kind is adult or child. */
    public function played(Request $request, string $kind, int $id): JsonResponse
    {
        $request->validate(
            ['played' => ['required', 'boolean']],
            ['played.required' => 'Say whether they’ve played.', 'played.boolean' => 'Played can only be yes or no.'],
        );

        $played = $request->boolean('played');
        $person = $this->lists->mark('game', $kind, $id, $played);
        if (!$person) {
            return $this->errorResponse(self::PERSON_GONE, Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(
            $this->playersOf($person->game),
            $played ? "{$person->full_name} has played {$person->game}." : "{$person->full_name} is no longer marked as played.",
        );
    }

    /** GET /api/admin/hangout/meals/people?menu=Rice and Chicken */
    public function diners(Request $request): JsonResponse
    {
        $menu = $request->validate(
            ['menu' => ['required', 'string', Rule::in($this->service->menuNames())]],
            ['menu.required' => 'Choose a meal.', 'menu.in' => 'Choose one of the hangout meals.'],
        )['menu'];

        return $this->successResponse($this->dinersOf($menu), "{$menu} list retrieved.");
    }

    /** PATCH /api/admin/hangout/meals/people/{kind}/{id}: served (true or false). Kind is adult or child. */
    public function served(Request $request, string $kind, int $id): JsonResponse
    {
        $request->validate(
            ['served' => ['required', 'boolean']],
            ['served.required' => 'Say whether they’ve been served.', 'served.boolean' => 'Served can only be yes or no.'],
        );

        $served = $request->boolean('served');
        $person = $this->lists->mark('menu', $kind, $id, $served);
        if (!$person) {
            return $this->errorResponse(self::PERSON_GONE, Response::HTTP_NOT_FOUND);
        }
        if ($person->menu === null) {
            // An adult who never chose a meal has no meal list to show.
            return $this->successResponse(['menu' => null, 'total' => 0, 'served' => 0, 'people' => []], "{$person->full_name} has no meal yet.");
        }

        return $this->successResponse(
            $this->dinersOf($person->menu),
            $served ? "{$person->full_name} has been served." : "{$person->full_name} is no longer marked as served.",
        );
    }

    /**
     * PATCH /api/admin/hangout/people/{kind}/{id}: game and/or menu.
     *
     * Changes someone's game or meal. Replies with their registration (the
     * parent's, for a child) as the admin list shows it.
     */
    public function change(Request $request, string $kind, int $id): JsonResponse
    {
        $person = ($kind === 'adult' ? HangoutRegistration::query() : HangoutRegistrationChild::query())->find($id);
        if (!$person) {
            return $this->errorResponse(self::PERSON_GONE, Response::HTTP_NOT_FOUND);
        }

        $games = $kind === 'adult' ? $this->service->adultGameNames() : $this->service->gameNames();
        $changes = $request->validate([
            'game' => ['required_without:menu', 'string', Rule::in($games)],
            'menu' => ['required_without:game', 'string', Rule::in($this->service->menuNames())],
        ], [
            'game.required_without' => 'Choose a game or a meal.',
            'menu.required_without' => 'Choose a game or a meal.',
            'game.in'               => $kind === 'adult' ? 'Choose one of the hangout games. Some games are for children only.' : 'Choose one of the hangout games.',
            'menu.in'               => 'Choose one of the hangout meals.',
        ]);

        $person->fill($changes);
        if ($person->isDirty('game')) {
            $person->played_at = null;
            $person->paintball_group_id = null;
        }
        $said = implode(' and ', array_filter([
            $person->isDirty('game') ? "game to {$person->game}" : null,
            $person->isDirty('menu') ? "meal to {$person->menu}" : null,
        ]));
        if ($person->isDirty()) {
            $person::withoutTimestamps(fn() => $person->save());
        }

        $registration = HangoutRegistration::with(['children', 'mat'])
            ->find($kind === 'adult' ? $person->id : $person->hangout_registration_id);

        return $this->successResponse(
            ['registration' => $registration ? new HangoutRegistrationResource($registration) : null],
            $said ? "Changed {$person->full_name}’s {$said}." : "No change to {$person->full_name}.",
        );
    }

    /** A game's list in the shape the page shows: players, how many, how many have played. */
    private function playersOf(string $game): array
    {
        $list = $this->lists->people('game', $game);

        return ['game' => $game, 'total' => $list['total'], 'played' => $list['done'], 'players' => $list['people']];
    }

    /** A meal's list in the shape the page shows: people, how many, how many have been served. */
    private function dinersOf(string $menu): array
    {
        $list = $this->lists->people('menu', $menu);

        return ['menu' => $menu, 'total' => $list['total'], 'served' => $list['done'], 'people' => $list['people']];
    }
}
