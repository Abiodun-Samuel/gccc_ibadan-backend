<?php

namespace App\Services;

use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Models\HangoutSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HangoutRegistrationService
{
    /** Optional fields: left empty on an update, they keep their saved value. */
    private const KEEP_WHEN_EMPTY = ['whatsapp_number', 'support_amount'];

    public const SORTABLE = ['created_at', 'updated_at', 'full_name', 'gender', 'email', 'game', 'menu', 'support_amount', 'attended_at'];

    public const PHONE_MISMATCH = 'This email is already registered with a different phone number. Enter the phone number you registered with, or use “Update my registration”.';

    public const NEW_CLOSED = 'Registration has closed, so we can’t take new registrations. If you’ve registered already, use “Update my registration” to find yours.';

    public const CHILDREN_CLOSED = 'Adding children has closed. You can still change or remove the children on your registration.';

    /** The most registrations one phone-number search returns. */
    public const LOOKUP_LIMIT = 10;

    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse(config('hangout.starts_at'));
    }

    public function closesAt(): CarbonImmutable
    {
        $closes = config('hangout.registration_closes_at');

        return $closes ? CarbonImmutable::parse($closes) : $this->startsAt();
    }

    /**
     * Registrations can still change: made or updated. Until the hangout
     * starts (or the configured close); after that, nothing changes and the
     * mats and groups are final.
     */
    public function isOpen(): bool
    {
        return CarbonImmutable::now()->lt($this->closesAt());
    }

    /** New people can register: the admins' switch is on and registration hasn't closed. */
    public function acceptsNewRegistrations(): bool
    {
        return $this->isOpen() && HangoutSetting::current()->new_registrations_open;
    }

    /** Members can add children when they update (admins' switch). A new registration can always bring them. */
    public function childrenCanBeAdded(): bool
    {
        return HangoutSetting::current()->children_can_be_added;
    }

    /**
     * The admins' switches, with whether registrations can still change at
     * all (`updates_open`: false once the hangout starts, whatever the switches say).
     */
    public function settings(): array
    {
        $settings = HangoutSetting::current();

        return [
            'new_registrations_open' => $settings->new_registrations_open,
            'children_can_be_added'  => $settings->children_can_be_added,
            'updates_open'           => $this->isOpen(),
            'closes_at'              => $this->closesAt()->toIso8601String(),
            'updated_at'             => $settings->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Admin: turn either switch on or off.
     *
     * @param array{new_registrations_open?: bool, children_can_be_added?: bool} $changes
     * @return string what changed, to tell the admin
     */
    public function updateSettings(array $changes): string
    {
        HangoutSetting::current()->update($changes);

        return implode(' ', array_filter([
            match ($changes['new_registrations_open'] ?? null) {
                true    => 'Registration is open again.',
                false   => 'Registration is closed to new people. Those already registered can still update theirs.',
                default => null,
            },
            match ($changes['children_can_be_added'] ?? null) {
                true    => 'Members can add children when they update.',
                false   => 'Members can no longer add children when they update.',
                default => null,
            },
        ]));
    }

    /** @return array<int, string> every game, in display order */
    public function gameNames(): array
    {
        return array_values(config('hangout.games', []));
    }

    /** @return array<int, string> the games only children can pick */
    public function childrenOnlyGames(): array
    {
        return array_values(array_intersect(config('hangout.children_only_games', []), $this->gameNames()));
    }

    /** @return array<int, string> the games an adult can pick for themselves */
    public function adultGameNames(): array
    {
        return array_values(array_diff($this->gameNames(), $this->childrenOnlyGames()));
    }

    public function maxChildren(): int
    {
        return (int) config('hangout.max_children', 10);
    }

    /** @return array<int, string> the meals people can pick, in display order */
    public function menuNames(): array
    {
        return array_values(config('hangout.menus', []));
    }

    /** @return array<int, string> the genders people can give, in display order */
    public function genderNames(): array
    {
        return array_values(config('hangout.genders', []));
    }

    /**
     * The last ten digits, so 0801 234 5678, 08012345678 and +234 801 234 5678
     * all compare equal.
     */
    public static function phoneKey(?string $phone): string
    {
        return substr(preg_replace('/\D+/', '', (string) $phone), -10);
    }

    public function phoneMatches(HangoutRegistration $registration, ?string $phone): bool
    {
        $given = self::phoneKey($phone);

        return strlen($given) >= 7 && hash_equals(self::phoneKey($registration->phone_number), $given);
    }

    /**
     * Register, or update the registration that already uses this email.
     *
     * Updating needs the phone number the registration was saved with, so
     * knowing someone's email isn't enough to change their registration. That
     * number is `current_phone` when the member is changing their phone, else
     * the `phone_number` they entered.
     *
     * `children`, when sent, replaces the children on the registration (an
     * empty list removes them all); left out, the saved children stay.
     *
     * Admins can close registration to new people (an unknown email is
     * turned down; updates still go through) and stop members adding
     * children when they update: an update may then have no more children
     * than it had, though they can still be changed or removed.
     *
     * @return array{0: HangoutRegistration, 1: bool} the registration (with its children), and whether it was just created
     *
     * @throws ValidationException when the email is taken and the phone doesn't match, the email is new
     *     and registration is closed to new people, or an update adds children once that has closed
     */
    public function register(array $data): array
    {
        $data['email'] = Str::lower(trim($data['email']));
        $proof = $data['current_phone'] ?? $data['phone_number'] ?? null;
        $children = array_key_exists('children', $data) ? array_values($data['children'] ?? []) : null;
        unset($data['current_phone'], $data['children']);

        return DB::transaction(function () use ($data, $proof, $children) {
            $existing = HangoutRegistration::where('email', $data['email'])->lockForUpdate()->first();
            $created = false;

            if (!$existing) {
                if (!$this->acceptsNewRegistrations()) {
                    throw ValidationException::withMessages(['email' => self::NEW_CLOSED]);
                }
                try {
                    $registration = HangoutRegistration::create($data);
                    $created = true;
                } catch (UniqueConstraintViolationException) {
                    // The same email was registered at the same moment by another request.
                    $existing = HangoutRegistration::where('email', $data['email'])->firstOrFail();
                }
            }

            if (!$created) {
                if (!$this->phoneMatches($existing, $proof)) {
                    throw ValidationException::withMessages(['phone_number' => self::PHONE_MISMATCH]);
                }
                if ($children !== null && count($children) > $existing->children()->count() && !$this->childrenCanBeAdded()) {
                    throw ValidationException::withMessages(['children' => self::CHILDREN_CLOSED]);
                }
                $registration = $this->update($existing, $data);
            }

            if ($children !== null) {
                $this->replaceChildren($registration, $children);
            }

            return [$registration->load('children'), $created];
        });
    }

    /**
     * Replaces the registration's children with the list the form sent. The
     * form sends the whole list again, so children are matched by name: each
     * keeps their mat and whether they were marked present, a child still on
     * paintball keeps their group, and one still on the same game (or meal)
     * keeps having played it (or been served).
     */
    private function replaceChildren(HangoutRegistration $registration, array $children): void
    {
        $paintball = config('hangout.paintball.game', 'Paintball');
        $byName = fn(string $column, ?callable $only = null) => $registration->children()
            ->when($only !== null, fn($query) => $only($query))
            ->whereNotNull($column)
            ->orderBy('id')
            ->get(['full_name', $column])
            ->groupBy(fn(HangoutRegistrationChild $child) => self::nameKey($child->full_name))
            ->map(fn(Collection $same) => $same->pluck($column)->all())
            ->all();
        $groups = $byName('paintball_group_id', fn($query) => $query->where('game', $paintball));
        $mats = $byName('mat_id');
        $attended = $byName('attended_at');
        // Played only counts for the same game, and served for the same meal.
        $ticked = fn(string $column, string $by) => $registration->children()
            ->whereNotNull($column)
            ->orderBy('id')
            ->get(['full_name', $by, $column])
            ->groupBy(fn(HangoutRegistrationChild $child) => self::nameKey($child->full_name) . "\n" . $child->{$by})
            ->map(fn(Collection $same) => $same->pluck($column)->all())
            ->all();
        $played = $ticked('played_at', 'game');
        $served = $ticked('served_at', 'menu');

        $registration->children()->delete();
        foreach ($children as $attributes) {
            $child = $registration->children()->make($attributes);
            $key = self::nameKey($child->full_name);
            if ($child->game === $paintball && !empty($groups[$key])) {
                $child->paintball_group_id = array_shift($groups[$key]);
            }
            if (!empty($mats[$key])) {
                $child->mat_id = array_shift($mats[$key]);
            }
            if (!empty($attended[$key])) {
                $child->attended_at = array_shift($attended[$key]);
            }
            if (!empty($played["{$key}\n{$child->game}"])) {
                $child->played_at = array_shift($played["{$key}\n{$child->game}"]);
            }
            if (!empty($served["{$key}\n{$child->menu}"])) {
                $child->served_at = array_shift($served["{$key}\n{$child->menu}"]);
            }
            $child->save();
        }
    }

    /** A name as compared: lower case, single spaces. */
    private static function nameKey(?string $name): string
    {
        return Str::lower(preg_replace('/\s+/u', ' ', trim((string) $name)));
    }

    /**
     * A member's own registrations, by the email or the phone number they
     * registered with. Given both, both must match. An email belongs to one
     * registration; a phone number can be shared (a family, say), so a phone
     * search can find several.
     *
     * @return Collection<int, HangoutRegistration> newest first, at most LOOKUP_LIMIT, with their children
     */
    public function lookup(?string $email, ?string $phone): Collection
    {
        if (filled($email)) {
            $registration = HangoutRegistration::with('children')->where('email', Str::lower(trim($email)))->first();
            $matches = $registration && (blank($phone) || $this->phoneMatches($registration, $phone));

            return collect($matches ? [$registration] : []);
        }

        // A whole number only: a few digits mustn't match other people's.
        $key = self::phoneKey($phone);
        if (strlen($key) < 10) {
            return collect();
        }

        // Numbers are stored as typed, so their digits are compared here. One
        // event's registrations are few enough to read through.
        return collect(
            HangoutRegistration::query()
                ->with('children')
                ->lazyByIdDesc(200)
                ->filter(fn(HangoutRegistration $registration) => hash_equals(self::phoneKey($registration->phone_number), $key))
                ->take(self::LOOKUP_LIMIT)
                ->all()
        )->values();
    }

    private function update(HangoutRegistration $registration, array $data): HangoutRegistration
    {
        foreach (self::KEEP_WHEN_EMPTY as $field) {
            if (!isset($data[$field])) {
                unset($data[$field]);
            }
        }

        $registration->fill($data);
        // A member keeps their paintball group, and having played, unless they switch game.
        if ($registration->isDirty('game')) {
            $registration->paintball_group_id = null;
            $registration->played_at = null;
        }
        // Touch the row even when nothing changed, so admins see it was resubmitted.
        $registration->isDirty() ? $registration->save() : $registration->touch();

        return $registration->refresh();
    }

    /**
     * Registrations matching the admin's filters, in the requested order,
     * each with its children. Filters apply to the registering adult; the
     * search also finds a registration by a child's name.
     */
    public function query(array $filters): Builder
    {
        $sort = in_array($filters['sort'] ?? null, self::SORTABLE, true) ? $filters['sort'] : 'created_at';
        $direction = ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $query = HangoutRegistration::query()
            ->with(['children', 'mat'])
            ->search($filters['search'] ?? null)
            ->support($filters['support'] ?? null)
            ->menu($filters['menu'] ?? null)
            ->gender($filters['gender'] ?? null)
            ->attendance($filters['attendance'] ?? null)
            ->when($filters['game'] ?? null, fn(Builder $q, string $game) => $q->where('game', $game));

        // Registrations without a pledge (or a meal, a gender, or a mark as
        // present) go last whichever way they're sorted.
        if (in_array($sort, ['support_amount', 'menu', 'gender', 'attended_at'], true)) {
            $query->orderByRaw("{$sort} IS NULL");
        }

        return $query->orderBy($sort, $direction)->orderBy('id', $direction);
    }

    /**
     * How many adults and children have each value of a column: every
     * configured value, in order, even with no one yet, then any other value
     * still stored (a game since removed, say).
     *
     * @return array<int, array{name: string, count: int, adults: int, children: int}>
     */
    private function countsBy(string $column, array $configured): array
    {
        $tally = fn(Builder $query) => $query
            ->whereNotNull($column)
            ->selectRaw("{$column} as name, COUNT(*) as aggregate")
            ->groupBy($column)
            ->pluck('aggregate', 'name');
        $adults = $tally(HangoutRegistration::query());
        $children = $tally(HangoutRegistrationChild::query());

        return collect($configured)
            ->merge($adults->keys())
            ->merge($children->keys())
            ->unique()
            ->map(function (string $name) use ($adults, $children) {
                $a = (int) ($adults[$name] ?? 0);
                $c = (int) ($children[$name] ?? 0);

                return ['name' => $name, 'count' => $a + $c, 'adults' => $a, 'children' => $c];
            })
            ->values()
            ->all();
    }

    /** @return array<int, array{game: string, count: int, adults: int, children: int}> */
    public function countsByGame(): array
    {
        return array_map(
            fn(array $row) => ['game' => $row['name']] + array_diff_key($row, ['name' => true]),
            $this->countsBy('game', $this->gameNames()),
        );
    }

    /**
     * A price entry's amount for 'adult' or 'child': that age's own price, or
     * the one shared 'amount'. Null when there isn't one.
     */
    private static function priceFor(array $price, string $age): ?float
    {
        $amount = array_key_exists($age, $price) ? $price[$age] : ($price['amount'] ?? null);

        return $amount === null ? null : (float) $amount;
    }

    /** One game's price for an 'adult' or a 'child', or null when there isn't one. */
    public function gamePrice(?string $game, string $age): ?float
    {
        return self::priceFor(config("hangout.game_prices.{$game}", []) ?? [], $age);
    }

    /**
     * What the picked games and the gate fees would cost at Agodi's prices
     * (config/hangout.php), adults and children each at their own price.
     * Admin only.
     */
    public function costEstimate(int $adults, int $children = 0): array
    {
        $prices = config('hangout.game_prices', []);

        $games = array_map(function (array $row) use ($prices) {
            $price = $prices[$row['game']] ?? [];
            $adultPrice = self::priceFor($price, 'adult');
            $childPrice = self::priceFor($price, 'child');
            $priced = $adultPrice !== null || $childPrice !== null;

            return [
                'game'        => $row['game'],
                'count'       => $row['count'],
                'adults'      => $row['adults'],
                'children'    => $row['children'],
                'adult_price' => $adultPrice,
                'child_price' => $childPrice,
                'confirmed'   => (bool) ($price['confirmed'] ?? false),
                'source'      => $price['source'] ?? null,
                'subtotal'    => $priced ? round(($adultPrice ?? 0) * $row['adults'] + ($childPrice ?? 0) * $row['children'], 2) : null,
                // People on this game whose age has no price, so aren't in the totals.
                'unpriced'    => ($adultPrice === null ? $row['adults'] : 0) + ($childPrice === null ? $row['children'] : 0),
            ];
        }, $this->countsByGame());

        $entry = config('hangout.entry_fee', []);
        $entryAdult = self::priceFor($entry, 'adult');
        $entryChild = self::priceFor($entry, 'child');
        $entryTotal = round(($entryAdult ?? 0) * $adults + ($entryChild ?? 0) * $children, 2);
        $gamesTotal = round(array_sum(array_map(fn(array $g) => $g['subtotal'] ?? 0, $games)), 2);

        return [
            'games'            => $games,
            'games_total'      => $gamesTotal,
            'entry_fee'        => [
                'adult_price' => $entryAdult,
                'child_price' => $entryChild,
                'adults'      => $adults,
                'children'    => $children,
                'confirmed'   => (bool) ($entry['confirmed'] ?? false),
                'source'      => $entry['source'] ?? null,
                'total'       => $entryTotal,
            ],
            'total'            => round($gamesTotal + $entryTotal, 2),
            'unpriced_players' => array_sum(array_column($games, 'unpriced')),
        ];
    }

    /**
     * What the day has cost so far at Agodi's prices: the games people have
     * played (adults and children each at their own price) and the gate fee
     * for everyone marked present. Admin only.
     *
     * @return array{games: array<int, array{game: string, adults: int, children: int, subtotal: float}>, games_total: float, gate: array{adults: int, children: int, total: float}, total: float}
     */
    public function costSoFar(): array
    {
        $tally = fn(Builder $query) => $query
            ->whereNotNull('played_at')
            ->selectRaw('game as name, COUNT(*) as aggregate')
            ->groupBy('game')
            ->pluck('aggregate', 'name');
        $adults = $tally(HangoutRegistration::query());
        $children = $tally(HangoutRegistrationChild::query());

        $games = $adults->keys()->merge($children->keys())->unique()->values()
            ->map(function (string $game) use ($adults, $children) {
                $a = (int) ($adults[$game] ?? 0);
                $c = (int) ($children[$game] ?? 0);

                return [
                    'game'     => $game,
                    'adults'   => $a,
                    'children' => $c,
                    'subtotal' => round(($this->gamePrice($game, 'adult') ?? 0) * $a + ($this->gamePrice($game, 'child') ?? 0) * $c, 2),
                ];
            })
            ->all();

        $entry = config('hangout.entry_fee', []);
        $present = $this->attendance();
        $gate = round((self::priceFor($entry, 'adult') ?? 0) * $present['adults'] + (self::priceFor($entry, 'child') ?? 0) * $present['children'], 2);
        $gamesTotal = round(array_sum(array_column($games, 'subtotal')), 2);

        return [
            'games'       => $games,
            'games_total' => $gamesTotal,
            'gate'        => ['adults' => $present['adults'], 'children' => $present['children'], 'total' => $gate],
            'total'       => round($gamesTotal + $gate, 2),
        ];
    }

    /**
     * Who has been marked present so far, adults and children, and how many
     * adults have feedback. Admin only.
     *
     * @return array{adults: int, children: int, people: int, feedback: int}
     */
    public function attendance(): array
    {
        $adults = HangoutRegistration::whereNotNull('attended_at')->count();
        $children = HangoutRegistrationChild::whereNotNull('attended_at')->count();

        return [
            'adults'   => $adults,
            'children' => $children,
            'people'   => $adults + $children,
            'feedback' => HangoutRegistration::whereNotNull('feedback')->count(),
        ];
    }

    /**
     * Totals across every registration, for the admin overview. `total` is
     * the number of registrations (one per adult); `people` adds the children.
     * `attendance` is who has been marked present.
     */
    public function summary(): array
    {
        $adults = HangoutRegistration::count();
        $children = HangoutRegistrationChild::count();

        $served = fn(Builder $query) => $query->whereNotNull('served_at')->selectRaw('menu as name, COUNT(*) as aggregate')->groupBy('menu')->pluck('aggregate', 'name');
        $servedAdults = $served(HangoutRegistration::query());
        $servedChildren = $served(HangoutRegistrationChild::query());

        return [
            'attendance'        => $this->attendance(),
            // How many of each meal have been collected (adults and children).
            'meals_served'      => collect($this->menuNames())->merge($servedAdults->keys())->merge($servedChildren->keys())->unique()
                ->mapWithKeys(fn(string $menu) => [$menu => (int) ($servedAdults[$menu] ?? 0) + (int) ($servedChildren[$menu] ?? 0)])
                ->all(),
            // The pledges that have come in.
            'support_received'  => [
                'count'  => HangoutRegistration::whereNotNull('support_received_at')->count(),
                'amount' => round((float) HangoutRegistration::whereNotNull('support_received_at')->sum('support_amount'), 2),
            ],
            'cost_so_far'       => $this->costSoFar(),
            'children_only_games' => $this->childrenOnlyGames(),
            'total'             => $adults,
            'adults'            => $adults,
            'children'          => $children,
            'people'            => $adults + $children,
            'pledges'           => HangoutRegistration::whereNotNull('support_amount')->count(),
            'total_pledged'     => round((float) HangoutRegistration::sum('support_amount'), 2),
            'by_game'           => $this->countsByGame(),
            'by_menu'           => $this->countsBy('menu', $this->menuNames()),
            'without_menu'      => HangoutRegistration::whereNull('menu')->count(),
            'by_gender'         => $this->countsBy('gender', $this->genderNames()),
            'without_gender'    => HangoutRegistration::whereNull('gender')->count(),
            'estimate'          => $this->costEstimate($adults, $children),
            'registration_open' => $this->acceptsNewRegistrations(),
            'updates_open'      => $this->isOpen(),
        ];
    }
}
