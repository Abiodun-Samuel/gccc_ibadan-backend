<?php

namespace App\Services;

use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use Illuminate\Support\Str;

/**
 * The lists admins tick people off on during the hangout: everyone who
 * picked a game, ticked as they play it (`played_at`), and everyone who
 * picked a meal, ticked as they collect it (`served_at`). Each list has the
 * adults and the children together, by name, with their mat and a phone to
 * call (the parent's, for a child).
 *
 * Ticking someone records the time; ticking them again keeps the first time,
 * and unticking clears it. Their registration's "last updated" stays the
 * member's own.
 */
class HangoutTickListService
{
    /** What each list is picked by, and the column that ticks it. */
    public const MARKS = ['game' => 'played_at', 'menu' => 'served_at'];

    public function __construct(
        private readonly HangoutRegistrationService $registrations,
        private readonly MatService $mats,
    ) {}

    /**
     * Everyone who picked `$value` for `$field` ('game' or 'menu'), by name:
     * kind and id, name, whether they're a child, their parent (for a child),
     * a phone to call, their mat, and when they were ticked (under the mark's
     * own name: `played_at` or `served_at`). With how many there are and how
     * many are ticked (`done`). `$mats` is MatService::labels(), to read once.
     *
     * @return array{total: int, done: int, people: array<int, array>}
     */
    public function people(string $field, string $value, ?array $mats = null): array
    {
        return $this->listOf($field, $mats ?? $this->mats->labels(), $value)[$value] ?? ['total' => 0, 'done' => 0, 'people' => []];
    }

    /**
     * Every game's (or meal's) list, as people() describes, keyed by the game
     * or meal: those configured first, in order (even with no one), then any
     * other still stored. For the printable sheets.
     *
     * @return array<string, array{total: int, done: int, people: array<int, array>}>
     */
    public function everyone(string $field): array
    {
        $configured = $field === 'game' ? $this->registrations->gameNames() : $this->registrations->menuNames();
        $lists = $this->listOf($field, $this->mats->labels());
        $empty = ['total' => 0, 'done' => 0, 'people' => []];

        return array_merge(array_fill_keys($configured, $empty), $lists);
    }

    /**
     * Ticks someone (an 'adult' or a 'child') on the game or meal list, or
     * unticks them. Null when they've gone.
     */
    public function mark(string $field, string $kind, int $id, bool $done): HangoutRegistration|HangoutRegistrationChild|null
    {
        $person = ($kind === 'adult' ? HangoutRegistration::query() : HangoutRegistrationChild::query())->find($id);
        if ($person) {
            self::stamp($person, self::MARKS[$field], $done);
        }

        return $person;
    }

    /**
     * Sets a time column to now (kept if it's already set) or clears it,
     * leaving the row's "last updated" as it was.
     */
    public static function stamp(HangoutRegistration|HangoutRegistrationChild $person, string $column, bool $on): void
    {
        if ($on === ($person->{$column} !== null)) {
            return;
        }

        $person->{$column} = $on ? now() : null;
        $person::withoutTimestamps(fn() => $person->save());
    }

    /** The lists for one value, or for every value when `$only` is null, keyed by value. */
    private function listOf(string $field, array $mats, ?string $only = null): array
    {
        $mark = self::MARKS[$field];

        $adults = HangoutRegistration::query()
            ->when($only !== null, fn($query) => $query->where($field, $only), fn($query) => $query->whereNotNull($field))
            ->get(['id', 'full_name', 'phone_number', $field, $mark])
            ->map(fn(HangoutRegistration $adult) => [
                'value'        => $adult->{$field},
                'kind'         => 'adult',
                'id'           => $adult->id,
                'full_name'    => $adult->full_name,
                'child'        => false,
                'parent'       => null,
                'phone_number' => $adult->phone_number,
                'mat'          => $mats['adult'][$adult->id] ?? null,
                $mark          => $adult->{$mark}?->toISOString(),
            ]);
        $children = HangoutRegistrationChild::query()
            ->with('registration:id,full_name,phone_number')
            ->when($only !== null, fn($query) => $query->where($field, $only), fn($query) => $query->whereNotNull($field))
            ->get()
            ->map(fn(HangoutRegistrationChild $child) => [
                'value'        => $child->{$field},
                'kind'         => 'child',
                'id'           => $child->id,
                'full_name'    => $child->full_name,
                'child'        => true,
                'parent'       => $child->registration?->full_name,
                'phone_number' => $child->registration?->phone_number,
                'mat'          => $mats['child'][$child->id] ?? null,
                $mark          => $child->{$mark}?->toISOString(),
            ]);

        return $adults->concat($children)
            ->groupBy('value')
            ->map(function ($people) use ($mark) {
                $people = $people
                    ->sortBy(fn(array $person) => Str::lower($person['full_name']))
                    ->map(fn(array $person) => array_diff_key($person, ['value' => true]))
                    ->values();

                return [
                    'total'  => $people->count(),
                    'done'   => $people->whereNotNull($mark)->count(),
                    'people' => $people->all(),
                ];
            })
            ->all();
    }
}
