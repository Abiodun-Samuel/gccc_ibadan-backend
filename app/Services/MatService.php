<?php

namespace App\Services;

use App\Models\HangoutMat;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The mats at the hangout: everyone coming sits on a numbered mat ("Mat 7")
 * holding at most `capacity` people, so new members get to know each other,
 * with the Glory Team (the church's workers) spread one to a mat to welcome
 * them. Children sit with their parent and count toward the capacity.
 *
 * Mats are kept. A person is seated once and keeps their mat: updating
 * their registration doesn't move them, and nor does anyone else
 * registering. Only an admin moves people, one family at a time or by
 * regrouping everyone.
 *
 * Everyone is seated the first time the mats are read (see arrange()), and
 * latecomers as they come (see seatNewcomers()).
 */
class MatService
{
    /** A person is an adult on their own registration, or a child on a parent's. */
    public const KINDS = ['adult', 'child'];

    public const MAT_GONE = 'That mat has gone. Refresh to see the latest mats.';

    public const PERSON_GONE = 'That person’s registration has changed. Refresh to see the latest mats.';

    public function __construct(private readonly HangoutRegistrationService $registrations) {}

    public function capacity(): int
    {
        return max(1, (int) config('hangout.mats.capacity', 5));
    }

    /**
     * Every mat with someone on it, in number order: id, number, size, how
     * many Glory Team, women and men (adults) and children, and its members.
     * Each member is `kind` and `id` (which adult or child), name, gender,
     * whether they're a child, whose registration they're on and whether
     * they're Glory Team; each adult comes with their children, in the order
     * they registered. Anyone still without a mat is seated first.
     */
    public function mats(): array
    {
        $this->seatNewcomers();

        return $this->load();
    }

    /**
     * Seats everyone waiting for a mat, in the order they registered, and
     * removes any mat left empty. With no mats yet, everyone is arranged from
     * scratch (see arrange()). Nobody already seated moves, except a family
     * moving together so a child added later can sit with them.
     *
     * A new adult (and the children they bring) goes to a mat with room for
     * the whole family: for the Glory Team, the one with the fewest Glory
     * Team, then the fewest people; for anyone else, the one with the fewest
     * people, then one with a Glory Team member, then the fewest adults of
     * their gender; then the lowest number. When no mat has room, a new mat
     * takes the lowest number not in use.
     *
     * A child added later joins their parent's mat when there's room. If
     * not, the family moves together to a mat with room for all of them
     * (or a new one); a family too big for any mat fills the parent's mat
     * and the other children sit on another.
     */
    public function seatNewcomers(): void
    {
        if (!$this->anyoneWaiting() && !$this->anyMatEmpty()) {
            return;
        }

        $this->locked(function () {
            $people = $this->people();
            if (!HangoutMat::query()->exists()) {
                $this->saveArrangement($this->arrange($this->units($people)));

                return;
            }

            $this->seatLatecomers($people);
            $this->removeEmptyMats();
        });
    }

    /**
     * What a member sees: the mats someone on this registration (the adult
     * or their children) sits on, each with everyone's name only, whether
     * they're a child, whether they're on this registration (`yours`) and
     * whether they're Glory Team. Null when nobody on it has a mat. `final`
     * says registration has closed. Pass `$mats` (from mats()) when showing
     * several registrations, to read them once.
     */
    public function forRegistration(HangoutRegistration $registration, ?array $mats = null): ?array
    {
        $yours = fn(array $member) => $member['registration_id'] === $registration->id;

        $theirs = collect($mats ?? $this->mats())
            ->filter(fn(array $mat) => collect($mat['members'])->contains($yours))
            ->map(fn(array $mat) => [
                'number'  => $mat['number'],
                'size'    => $mat['size'],
                'members' => array_map(fn(array $member) => [
                    'full_name'  => $member['full_name'],
                    'child'      => $member['child'],
                    'yours'      => $yours($member),
                    'glory_team' => $member['glory_team'],
                ], $mat['members']),
            ])
            ->values()
            ->all();

        return $theirs ? [
            'capacity' => $this->capacity(),
            'final'    => !$this->registrations->isOpen(),
            'mats'     => $theirs,
        ] : null;
    }

    /**
     * Each person's mat, for the exports: "Mat 7", by kind ('adult' keyed by
     * registration id, 'child' by child id). Anyone waiting is seated first.
     *
     * @return array{adult: array<int, string>, child: array<int, string>}
     */
    public function labels(): array
    {
        $labels = ['adult' => [], 'child' => []];
        foreach ($this->mats() as $mat) {
            foreach ($mat['members'] as $member) {
                $labels[$member['kind']][$member['id']] = "Mat {$mat['number']}";
            }
        }

        return $labels;
    }

    /**
     * Every mat for admins: the capacity, how many people and Glory Team in
     * all, and each mat with its people. Each person has their kind and id
     * (to move them), name, gender, whether they're a child, their parent's
     * name (for a child), the registration's phone number (the parent's, for
     * a child), whether they're Glory Team and whether they've been marked
     * present (with how many are present on each mat, and in all).
     */
    public function forAdmin(): array
    {
        $mats = $this->mats();
        $ids = collect($mats)->flatMap(fn(array $mat) => array_column($mat['members'], 'registration_id'))->unique()->values();
        $contacts = HangoutRegistration::query()->whereIn('id', $ids)->get(['id', 'full_name', 'phone_number'])->keyBy('id');

        return [
            'capacity'   => $this->capacity(),
            'people'     => array_sum(array_column($mats, 'size')),
            'glory_team' => array_sum(array_column($mats, 'glory_team')),
            // Who has been marked present, in all and on each mat.
            'present'    => array_sum(array_map(fn(array $mat) => count(array_filter($mat['members'], fn(array $m) => $m['present'])), $mats)),
            'mats'       => array_map(fn(array $mat) => array_merge($mat, [
                'present' => count(array_filter($mat['members'], fn(array $m) => $m['present'])),
                'members' => array_map(fn(array $member) => [
                    'kind'         => $member['kind'],
                    'id'           => $member['id'],
                    'full_name'    => $member['full_name'],
                    'gender'       => $member['gender'],
                    'child'        => $member['child'],
                    'parent'       => $member['child'] ? $contacts->get($member['registration_id'])?->full_name : null,
                    'phone_number' => $contacts->get($member['registration_id'])?->phone_number,
                    'glory_team'   => $member['glory_team'],
                    'present'      => $member['present'],
                ], $mat['members']),
            ]), $mats),
        ];
    }

    /**
     * Admin: move one person to another mat, or to a new mat (`$matId`
     * null). An adult brings their children who sit on the same mat; a child
     * moves alone. A mat left empty is removed. They stay there when they
     * update their registration.
     *
     * @return string what was done, for the admin
     *
     * @throws ValidationException when the person or the mat is gone, the mat is theirs already, or it hasn't room
     */
    public function move(string $kind, int $id, ?int $matId): string
    {
        $this->seatNewcomers();

        return $this->locked(function () use ($kind, $id, $matId) {
            $people = $this->people();
            $person = $people->first(fn(array $p) => $p['kind'] === $kind && $p['id'] === $id);
            if (!$person) {
                // Usually a child: their row is made again each time the parent updates.
                throw ValidationException::withMessages(['person' => self::PERSON_GONE]);
            }

            $moving = collect([$person]);
            if (!$person['child'] && $person['mat_id'] !== null) {
                $moving = $moving->concat($people->filter(fn(array $p) => $p['child']
                    && $p['registration_id'] === $person['registration_id']
                    && $p['mat_id'] === $person['mat_id']));
            }

            $tally = $this->tallies($people);
            if ($matId === null) {
                $target = $this->newMat($tally);
            } else {
                if (!isset($tally[$matId])) {
                    throw ValidationException::withMessages(['mat_id' => self::MAT_GONE]);
                }
                $number = $tally[$matId]['number'];
                if ($person['mat_id'] === $matId) {
                    throw ValidationException::withMessages(['mat' => "{$person['full_name']} is already on Mat {$number}."]);
                }
                $room = $this->capacity() - $tally[$matId]['size'];
                if ($room < $moving->count()) {
                    throw ValidationException::withMessages([
                        'mat' => $room > 0 ? "Mat {$number} has room for {$room} more." : "Mat {$number} is full.",
                    ]);
                }
                $target = $matId;
            }

            $this->assign($target, $moving->all());
            $this->removeEmptyMats();

            $children = $moving->count() - 1;
            $with = $children > 0 ? " and {$children} " . ($children === 1 ? 'child' : 'children') : '';

            return "Moved {$person['full_name']}{$with} to Mat {$tally[$target]['number']}.";
        });
    }

    /**
     * Admin: seat everyone again from scratch. Mats keep their numbers from
     * 1 up; any not needed are removed.
     *
     * @return int how many mats there are now
     */
    public function regroup(): int
    {
        return $this->locked(fn() => $this->saveArrangement($this->arrange($this->units($this->people()))));
    }

    /**
     * Runs `$callback` in a transaction holding every mat, so two requests
     * can't both take the last place on a mat. Two requests starting the
     * same new mat at once collide on its number; the loser tries again and
     * then sees it.
     */
    private function locked(callable $callback): mixed
    {
        return retry(3, fn() => DB::transaction(function () use ($callback) {
            HangoutMat::query()->lockForUpdate()->get(['id']);

            return $callback();
        }, 3), 50, fn(\Throwable $e) => $e instanceof UniqueConstraintViolationException);
    }

    private function anyoneWaiting(): bool
    {
        return HangoutRegistration::query()->whereNull('mat_id')->exists()
            || HangoutRegistrationChild::query()->whereNull('mat_id')->exists();
    }

    private function anyMatEmpty(): bool
    {
        return HangoutMat::query()->whereDoesntHave('registrations')->whereDoesntHave('children')->exists();
    }

    private function removeEmptyMats(): void
    {
        HangoutMat::query()->whereDoesntHave('registrations')->whereDoesntHave('children')->delete();
    }

    /**
     * Each mat's counts, by mat id, with its number: the people on it now.
     *
     * @return array<int, array>
     */
    private function tallies(Collection $people): array
    {
        $tally = [];
        foreach (HangoutMat::query()->orderBy('number')->get(['id', 'number']) as $mat) {
            $tally[$mat->id] = self::emptyTally() + ['number' => $mat->number];
        }
        foreach ($people as $person) {
            if ($person['mat_id'] !== null && isset($tally[$person['mat_id']])) {
                self::count($tally[$person['mat_id']], [$person]);
            }
        }

        return $tally;
    }

    /** Seats the people still without a mat when mats already exist (see seatNewcomers()). */
    private function seatLatecomers(Collection $people): void
    {
        $capacity = $this->capacity();
        $tally = $this->tallies($people);
        $seat = function (int $matId, array $members) use (&$tally) {
            self::count($tally[$matId], $members);
            $this->assign($matId, $members);
        };

        foreach ($people->groupBy('registration_id') as $family) {
            $new = $family->whereNull('mat_id')->values();
            if ($new->isEmpty()) {
                continue;
            }
            $adult = $family->firstWhere('child', false);

            // A new registration: the adult and their children, as one family.
            if (!$adult || $adult['mat_id'] === null) {
                foreach ($this->units($new) as $unit) {
                    $seat($this->bestMat($tally, $unit['size'], $unit['glory_team'], $unit['gender']) ?? $this->newMat($tally), $unit['members']);
                }
                continue;
            }

            // Children added later.
            $home = $adult['mat_id'];
            $room = $capacity - $tally[$home]['size'];
            if ($new->count() <= $room) {
                $seat($home, $new->all());
                continue;
            }

            $together = $family->where('mat_id', $home)->values()->concat($new);
            if ($together->count() <= $capacity) {
                // The family moves together.
                self::uncount($tally[$home], $family->where('mat_id', $home)->all());
                $seat($this->bestMat($tally, $together->count(), $adult['glory_team'], $adult['gender']) ?? $this->newMat($tally), $together->all());
                continue;
            }

            // Too many for one mat: fill the parent's, and the rest sit together on another.
            if ($room > 0) {
                $seat($home, $new->take($room)->all());
            }
            foreach (array_chunk($new->slice(max(0, $room))->values()->all(), $capacity) as $rest) {
                $seat($this->bestMat($tally, count($rest), false, null) ?? $this->newMat($tally), $rest);
            }
        }
    }

    /**
     * The mat with room for `$size` more that suits them best (see
     * seatNewcomers()), or null when none has room.
     */
    private function bestMat(array $tally, int $size, bool $gloryTeam, ?string $gender): ?int
    {
        $best = null;
        $bestScore = null;
        foreach ($tally as $id => $t) {
            if ($t['size'] + $size > $this->capacity()) {
                continue;
            }
            $score = $gloryTeam
                ? [$t['glory_team'], $t['size'], $t['number']]
                : [$t['size'], $t['glory_team'] > 0 ? 0 : 1, $t[self::genderKey($gender)], $t['number']];
            if ($bestScore === null || $score < $bestScore) {
                [$best, $bestScore] = [$id, $score];
            }
        }

        return $best;
    }

    /** A new mat with the lowest number not in use, added to the tally. */
    private function newMat(array &$tally): int
    {
        $taken = array_flip(array_column($tally, 'number'));
        for ($number = 1; isset($taken[$number]); $number++);

        $mat = HangoutMat::create(['number' => $number]);
        $tally[$mat->id] = self::emptyTally() + ['number' => $number];

        return $mat->id;
    }

    /**
     * Everyone coming, in the order they registered (each adult followed by
     * their children), with their mat and whether they're Glory Team.
     */
    private function people(): Collection
    {
        $adults = HangoutRegistration::query()
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'full_name', 'gender', 'email', 'phone_number', 'mat_id', 'attended_at', 'created_at']);
        $glory = $this->gloryTeamIds($adults);

        $position = [];
        $people = [];
        foreach ($adults->values() as $index => $adult) {
            $position[$adult->id] = $index;
            $people[] = [
                'kind' => 'adult', 'id' => $adult->id, 'full_name' => $adult->full_name, 'gender' => $adult->gender, 'child' => false,
                'registration_id' => $adult->id, 'glory_team' => isset($glory[$adult->id]), 'mat_id' => $adult->mat_id,
                'present' => $adult->attended_at !== null, 'order' => [$index, 0, $adult->id],
            ];
        }

        $children = HangoutRegistrationChild::query()
            ->orderBy('id')
            ->get(['id', 'hangout_registration_id', 'full_name', 'gender', 'mat_id', 'attended_at']);
        foreach ($children as $child) {
            $people[] = [
                'kind' => 'child', 'id' => $child->id, 'full_name' => $child->full_name, 'gender' => $child->gender, 'child' => true,
                'registration_id' => $child->hangout_registration_id, 'glory_team' => false, 'mat_id' => $child->mat_id,
                'present' => $child->attended_at !== null, 'order' => [$position[$child->hangout_registration_id] ?? PHP_INT_MAX, 1, $child->id],
            ];
        }

        return collect($people)->sortBy('order')->values();
    }

    /**
     * The registrations made by the Glory Team: their email is a Glory Team
     * member's, or their phone number is one and nobody else registered with
     * it (families share phones, so a shared number could be a spouse's).
     *
     * @return array<int, true> keyed by registration id
     */
    private function gloryTeamIds(Collection $adults): array
    {
        $team = User::query()->where('is_glory_team_member', true)->get(['email', 'phone_number']);
        if ($team->isEmpty()) {
            return [];
        }

        $emails = $team->map(fn(User $user) => self::emailKey($user->email))->filter()->flip();
        $phones = $team->map(fn(User $user) => HangoutRegistrationService::phoneKey($user->phone_number))
            ->filter(fn(string $key) => strlen($key) === 10)
            ->flip();
        $registeredPhones = $adults->countBy(fn(HangoutRegistration $r) => HangoutRegistrationService::phoneKey($r->phone_number));

        $ids = [];
        foreach ($adults as $registration) {
            $phone = HangoutRegistrationService::phoneKey($registration->phone_number);
            $byEmail = $emails->has(self::emailKey($registration->email));
            $byPhone = strlen($phone) === 10 && $phones->has($phone) && ($registeredPhones[$phone] ?? 0) === 1;
            if ($byEmail || $byPhone) {
                $ids[$registration->id] = true;
            }
        }

        return $ids;
    }

    private static function emailKey(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /**
     * Families to seat: an adult with their children, split when there are
     * more of them than a mat holds (the adult and the first children, then
     * the rest of the children). People without their family here (a child
     * whose parent is already seated) make a unit of their own.
     *
     * @return array<int, array{members: array, size: int, glory_team: bool, gender: ?string, order: array, family: int, chunk: int}>
     */
    private function units(Collection $people): array
    {
        $capacity = $this->capacity();
        $units = [];

        foreach ($people->groupBy('registration_id') as $registrationId => $family) {
            $adult = $family->firstWhere('child', false);
            $children = $family->where('child', true)->values()->all();

            $chunks = [];
            if ($adult) {
                $chunks[] = [$adult, ...array_splice($children, 0, $capacity - 1)];
            }
            foreach (array_chunk($children, $capacity) as $rest) {
                $chunks[] = $rest;
            }

            foreach ($chunks as $chunk => $members) {
                $units[] = [
                    'members'    => $members,
                    'size'       => count($members),
                    'glory_team' => $chunk === 0 && $adult && $adult['glory_team'],
                    'gender'     => $chunk === 0 && $adult ? $adult['gender'] : null,
                    'order'      => $members[0]['order'],
                    'family'     => (int) $registrationId,
                    'chunk'      => $chunk,
                ];
            }
        }

        return $units;
    }

    /**
     * Seats these families on as few mats as fit them, filled evenly.
     *
     * Starts with just enough mats for everyone and seats each family in
     * turn: the Glory Team first, then the largest families, then women
     * before men, in the order they registered. Each goes to the mat, among
     * those with room for the whole family, that has:
     *   - for the Glory Team: the fewest Glory Team, then the fewest people;
     *   - for the rest of a family too big for one mat: the mat nearest its
     *     family's, then the fewest people;
     *   - for everyone else: the fewest people, then the fewest adults of
     *     their gender;
     * and then the lowest number, so the same people always give the same
     * mats. When a family fits nowhere, it starts again with one more mat.
     *
     * @return array<int, array<int, array>> the people on each mat, in order
     */
    private function arrange(array $units): array
    {
        $people = array_sum(array_column($units, 'size'));
        if ($people === 0) {
            return [];
        }

        usort($units, fn(array $a, array $b) => self::rank($a) <=> self::rank($b));

        for ($count = max(1, (int) ceil($people / $this->capacity())); ; $count++) {
            $placed = $this->tryArrange($units, $count);
            if ($placed !== null) {
                return $placed;
            }
        }
    }

    private static function rank(array $unit): array
    {
        return [$unit['glory_team'] ? 0 : 1, -$unit['size'], self::genderRank($unit['gender']), ...$unit['order'], $unit['chunk']];
    }

    /** Seats the families on `$count` mats, or null when one doesn't fit. */
    private function tryArrange(array $units, int $count): ?array
    {
        $capacity = $this->capacity();
        $tally = array_fill(0, $count, self::emptyTally());
        $placed = array_fill(0, $count, []);
        $home = []; // family => the mat its first part sits on

        foreach ($units as $unit) {
            $best = null;
            $bestScore = null;
            foreach ($tally as $index => $t) {
                if ($t['size'] + $unit['size'] > $capacity) {
                    continue;
                }
                $score = match (true) {
                    $unit['glory_team'] => [$t['glory_team'], $t['size'], $index],
                    $unit['chunk'] > 0  => [abs($index - ($home[$unit['family']] ?? $index)), $t['size'], $index],
                    default             => [$t['size'], $t[self::genderKey($unit['gender'])], $index],
                };
                if ($bestScore === null || $score < $bestScore) {
                    [$best, $bestScore] = [$index, $score];
                }
            }
            if ($best === null) {
                return null;
            }

            $home[$unit['family']] ??= $best;
            $placed[$best] = [...$placed[$best], ...$unit['members']];
            self::count($tally[$best], $unit['members']);
        }

        return $placed;
    }

    private static function emptyTally(): array
    {
        return ['size' => 0, 'glory_team' => 0, 'Female' => 0, 'Male' => 0, 'unknown' => 0, 'children' => 0];
    }

    /** Adds people to a mat's counts: genders are the adults'. */
    private static function count(array &$tally, array $members): void
    {
        foreach ($members as $member) {
            $tally['size']++;
            $tally['glory_team'] += $member['glory_team'] ? 1 : 0;
            if ($member['child']) {
                $tally['children']++;
            } else {
                $tally[self::genderKey($member['gender'])]++;
            }
        }
    }

    /** Takes people off a mat's counts. */
    private static function uncount(array &$tally, array $members): void
    {
        $removed = self::emptyTally();
        self::count($removed, $members);
        foreach ($removed as $key => $value) {
            $tally[$key] -= $value;
        }
    }

    private static function genderKey(?string $gender): string
    {
        return in_array($gender, ['Female', 'Male'], true) ? $gender : 'unknown';
    }

    private static function genderRank(?string $gender): int
    {
        return match ($gender) { 'Female' => 0, 'Male' => 1, default => 2 };
    }

    /**
     * Saves an arrangement as Mat 1, Mat 2 and so on, reusing the mats that
     * have those numbers and removing the rest (nobody is on them by then).
     *
     * @return int how many mats there are
     */
    private function saveArrangement(array $arranged): int
    {
        $arranged = array_values(array_filter($arranged));
        $mats = HangoutMat::query()->get()->keyBy('number');

        foreach ($arranged as $index => $members) {
            $mat = $mats->get($index + 1) ?? HangoutMat::create(['number' => $index + 1]);
            $this->assign($mat->id, $members);
        }
        HangoutMat::query()->where('number', '>', count($arranged))->delete();

        return count($arranged);
    }

    /**
     * Puts people on a mat. Straight to the tables, so registrations' "last
     * updated" stays the members' own.
     */
    private function assign(int $matId, array $members): void
    {
        foreach (self::KINDS as $kind) {
            $ids = array_column(array_filter($members, fn(array $m) => $m['kind'] === $kind), 'id');
            if ($ids) {
                $this->query($kind)->whereIn('id', $ids)->toBase()->update(['mat_id' => $matId]);
            }
        }
    }

    private function query(string $kind): \Illuminate\Database\Eloquent\Builder
    {
        return $kind === 'child' ? HangoutRegistrationChild::query() : HangoutRegistration::query();
    }

    /** Every mat with someone on it, as mats() describes. */
    private function load(): array
    {
        $onMat = $this->people()->whereNotNull('mat_id')->groupBy('mat_id');

        return HangoutMat::query()->orderBy('number')->get()
            ->map(function (HangoutMat $mat) use ($onMat) {
                $members = collect($onMat->get($mat->id, []))->values();
                $adults = $members->where('child', false);

                return [
                    'id'         => $mat->id,
                    'number'     => $mat->number,
                    'size'       => $members->count(),
                    'glory_team' => $members->where('glory_team', true)->count(),
                    'women'      => $adults->where('gender', 'Female')->count(),
                    'men'        => $adults->where('gender', 'Male')->count(),
                    'children'   => $members->count() - $adults->count(),
                    'members'    => $members->map(fn(array $member) => Arr::except($member, ['mat_id', 'order']))->all(),
                ];
            })
            ->filter(fn(array $mat) => $mat['size'] > 0)
            ->values()
            ->all();
    }
}
