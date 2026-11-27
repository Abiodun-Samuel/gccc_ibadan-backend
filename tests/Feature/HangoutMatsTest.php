<?php

use App\Enums\RoleEnum;
use App\Models\HangoutMat;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Models\User;
use App\Services\MatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

// Registration is open until the hangout starts (2026-11-28 10:00); pin "now" before it.
beforeEach(fn() => $this->travelTo('2026-11-01 12:00:00'));

/**
 * Registrations made one after another, a minute apart, with no mat until
 * the mats are next read. Each spec may give: gender (default Female),
 * children (how many), email, phone, name. Returns the registrations.
 */
function matPeople(array $specs, int $from = 0): array
{
    $made = [];
    foreach (array_values($specs) as $k => $spec) {
        $i = $from + $k;
        $registration = HangoutRegistration::create([
            'full_name'    => $spec['name'] ?? "Person {$i}",
            'gender'       => array_key_exists('gender', $spec) ? $spec['gender'] : 'Female',
            'email'        => $spec['email'] ?? "person{$i}@example.com",
            'phone_number' => $spec['phone'] ?? sprintf('0809%07d', $i),
            'game'         => $spec['game'] ?? 'Archery',
            'menu'         => 'Rice and Chicken',
        ]);
        $registration->forceFill(['created_at' => now()->addMinutes($i), 'updated_at' => now()->addMinutes($i)])->saveQuietly();
        for ($c = 1; $c <= ($spec['children'] ?? 0); $c++) {
            $registration->children()->create([
                'full_name' => "Child {$i}-{$c}", 'gender' => $c % 2 ? 'Male' : 'Female', 'game' => 'Face Painting', 'menu' => 'Rice and Chicken',
            ]);
        }
        $made[] = $registration;
    }

    return $made;
}

/** A member of the church flagged Glory Team on their profile. */
function gloryTeamUser(string $email, string $phone): User
{
    return User::forceCreate([
        'first_name'           => 'Glory',
        'last_name'            => 'Worker',
        'email'                => $email,
        'phone_number'         => $phone,
        'password'             => Hash::make('password'),
        'is_glory_team_member' => true,
    ]);
}

/** Each mat's size, in number order. */
function matSizes(): array
{
    return array_column(app(MatService::class)->mats(), 'size');
}

/** The number of the mat someone (adult or child) is on now, or null, once anyone waiting is seated (as any read of the mats does). */
function matOf(HangoutRegistration|HangoutRegistrationChild $person): ?int
{
    app(MatService::class)->seatNewcomers();

    return HangoutMat::find($person->fresh()?->mat_id)?->number;
}

describe('arranging mats', function () {
    it('seats everyone on as few mats as fit, filled evenly', function (int $people, array $sizes) {
        matPeople(array_fill(0, $people, []));

        expect(matSizes())->toBe($sizes);
    })->with([
        'nobody'       => [0, []],
        'one'          => [1, [1]],
        'five'         => [5, [5]],
        'six'          => [6, [3, 3]],
        'eleven'       => [11, [4, 4, 3]],
        'twenty-three' => [23, [5, 5, 5, 4, 4]],
    ]);

    it('keeps children with their parent', function () {
        // 3 + 4 + 1 + 1 + 1 = 10 people.
        $registrations = matPeople([['children' => 2], ['children' => 3], [], [], []]);
        app(MatService::class)->mats();

        foreach ($registrations as $registration) {
            $registration->refresh();
            expect($registration->mat_id)->not->toBeNull();
            foreach ($registration->children as $child) {
                expect($child->mat_id)->toBe($registration->mat_id);
            }
        }
        expect(matSizes())->toBe([5, 5]);
    });

    it('puts at most one Glory Team member on a mat while there are enough mats', function () {
        gloryTeamUser('worker0@example.com', '07000000000');
        gloryTeamUser('worker1@example.com', '07000000001');
        matPeople([['email' => 'worker0@example.com'], ['email' => 'worker1@example.com'], ...array_fill(0, 8, [])]);

        expect(array_column(app(MatService::class)->mats(), 'glory_team'))->toBe([1, 1]);
    });

    it('puts a second Glory Team member on a mat only when there are more of them than mats', function () {
        foreach ([0, 1, 2] as $i) {
            gloryTeamUser("worker{$i}@example.com", "0700000000{$i}");
        }
        matPeople([['email' => 'worker0@example.com'], ['email' => 'worker1@example.com'], ['email' => 'worker2@example.com'], [], [], []]);

        $mats = app(MatService::class)->mats();
        expect(array_column($mats, 'glory_team'))->toBe([2, 1])
            ->and(array_column($mats, 'size'))->toBe([3, 3]);
    });

    it('mixes women and men across the mats', function () {
        matPeople([...array_fill(0, 6, ['gender' => 'Female']), ...array_fill(0, 6, ['gender' => 'Male'])]);

        $mats = app(MatService::class)->mats();
        expect(array_column($mats, 'women'))->toBe([2, 2, 2])
            ->and(array_column($mats, 'men'))->toBe([2, 2, 2]);
    });

    it('seats a family bigger than a mat on neighbouring mats', function () {
        // An adult with 6 children (7 people) and 8 others: 15 people on 3 mats.
        [$family] = matPeople([['children' => 6], ...array_fill(0, 8, [])]);
        expect(matSizes())->toBe([5, 5, 5]);

        $children = $family->children()->orderBy('id')->get();
        expect(matOf($family))->toBe(1)
            ->and($children->take(4)->map(fn($child) => matOf($child))->unique()->all())->toBe([1])
            ->and($children->skip(4)->map(fn($child) => matOf($child))->unique()->values()->all())->toBe([2]);
    });

    it('gives the same mats every time for the same registrations', function () {
        gloryTeamUser('worker0@example.com', '07000000000');
        matPeople([['email' => 'worker0@example.com', 'children' => 2], ['gender' => 'Male'], ['children' => 1], ...array_fill(0, 9, ['gender' => 'Male'])]);
        $service = app(MatService::class);
        $people = fn() => array_map(fn(array $mat) => array_map(fn(array $m) => "{$m['kind']}{$m['id']}", $mat['members']), $service->mats());

        $first = $people();
        $service->regroup();
        expect($people())->toBe($first);
    });

    it('counts someone as Glory Team by email, or by a phone number nobody else registered with', function () {
        gloryTeamUser('Worker@Example.com ', '+234 701 234 5678');
        gloryTeamUser('other@example.com', '08055555555');
        matPeople([
            ['name' => 'By Email', 'email' => 'worker@example.com', 'phone' => '08000000001', 'children' => 1],
            ['name' => 'By Phone', 'email' => 'b@example.com', 'phone' => '0701 234 5678'],
            ['name' => 'Shared One', 'email' => 'c@example.com', 'phone' => '08055555555'],
            ['name' => 'Shared Two', 'email' => 'd@example.com', 'phone' => '0805 555 5555'],
            ['name' => 'Nobody', 'email' => 'e@example.com', 'phone' => '08066666666'],
        ]);

        $tags = collect(app(MatService::class)->mats())->flatMap(fn(array $mat) => $mat['members'])->pluck('glory_team', 'full_name')->all();
        expect($tags)->toEqual([
            'By Email' => true, 'Child 0-1' => false, 'By Phone' => true,
            'Shared One' => false, 'Shared Two' => false, 'Nobody' => false,
        ]);
    });
});

/** Person `$i` (from matPeople) updating their registration on the page, optionally sending their children. */
function matUpdate(Tests\TestCase $test, int $i, ?array $children = null, array $overrides = []): Illuminate\Testing\TestResponse
{
    $payload = array_merge([
        'full_name' => "Person {$i}", 'gender' => 'Female', 'email' => "person{$i}@example.com", 'phone_number' => sprintf('0809%07d', $i),
        'game' => 'Archery', 'menu' => 'Rice and Chicken',
    ], $overrides);
    if ($children !== null) {
        $payload['children'] = array_map(fn(string $name) => [
            'full_name' => $name, 'gender' => 'Male', 'game' => 'Face Painting', 'menu' => 'Rice and Chicken',
        ], $children);
    }

    return $test->postJson('/api/hangout/registrations', $payload);
}

/** Who is on each mat, by mat number: "adult3", "child7". */
function matSeating(): array
{
    return collect(app(MatService::class)->mats())
        ->mapWithKeys(fn(array $mat) => [$mat['number'] => array_map(fn(array $m) => "{$m['kind']}{$m['id']}", $mat['members'])])
        ->all();
}

describe('latecomers and updates', function () {
    it('seats a latecomer on the emptiest mat, and never moves anyone already seated', function () {
        matPeople(array_fill(0, 9, []));
        $before = matSeating();
        expect(matSizes())->toBe([5, 4]);

        [$late] = matPeople([[]], 9);
        $after = matSeating();
        expect(matOf($late))->toBe(2)
            ->and($after[1])->toBe($before[1])
            ->and(array_slice($after[2], 0, 4))->toBe($before[2]);
    });

    it('seats a Glory Team latecomer on a mat without one', function () {
        gloryTeamUser('worker0@example.com', '07000000000');
        gloryTeamUser('worker1@example.com', '07000000001');
        [$worker] = matPeople([['email' => 'worker0@example.com'], ...array_fill(0, 5, [])]);
        expect(matSizes())->toBe([3, 3]);
        // Mat 1 (the worker's) now has 2 people, mat 2 has 4.
        $someone = collect(app(MatService::class)->mats()[0]['members'])->firstWhere('glory_team', false);
        HangoutRegistration::whereKey($someone['id'])->update(['mat_id' => HangoutMat::where('number', 2)->value('id')]);
        expect(matSizes())->toBe([2, 4]);

        [$late] = matPeople([['email' => 'worker1@example.com']], 6);
        expect(matOf($late))->toBe(2)->and(matOf($worker))->toBe(1);
    });

    it('starts a new mat with the lowest free number when none has room', function () {
        matPeople(array_fill(0, 10, []));
        expect(matSizes())->toBe([5, 5]);
        HangoutMat::where('number', 2)->update(['number' => 3]);

        [$late] = matPeople([[]], 10);
        expect(matOf($late))->toBe(2)
            ->and(HangoutMat::orderBy('number')->pluck('number')->all())->toBe([1, 2, 3]);
    });

    it('seats several newcomers in one go without overfilling a mat', function () {
        matPeople(array_fill(0, 9, []));
        expect(matSizes())->toBe([5, 4]);

        matPeople(array_fill(0, 3, []), 9);
        expect(matSizes())->toBe([5, 5, 2]);
    });

    it('keeps a member’s mat when they update their registration', function () {
        $people = matPeople(array_fill(0, 6, []));
        app(MatService::class)->mats();
        $mat = $people[0]->fresh()->mat_id;
        $this->travel(1)->hours();

        matUpdate($this, 0, null, ['game' => 'Bowling'])->assertOk();
        expect($people[0]->fresh()->mat_id)->toBe($mat)
            ->and($people[0]->fresh()->game)->toBe('Bowling');
    });

    it('keeps a family’s mats when the same children are sent again', function () {
        [$parent] = matPeople([['children' => 2], ...array_fill(0, 5, [])]);
        app(MatService::class)->mats();
        // The children were moved to the other mat (as an admin might).
        $other = HangoutMat::where('id', '!=', $parent->fresh()->mat_id)->sole();
        HangoutRegistrationChild::where('hangout_registration_id', $parent->id)->update(['mat_id' => $other->id]);
        $before = matSeating();

        matUpdate($this, 0, ['Child 0-1', 'Child 0-2'])->assertOk();
        expect($parent->children()->pluck('mat_id')->unique()->all())->toBe([$other->id])
            ->and(array_map('count', matSeating()))->toBe(array_map('count', $before));
    });

    it('seats a child added later on their parent’s mat when there is room', function () {
        [$parent] = matPeople(array_fill(0, 6, []));
        expect(matSizes())->toBe([3, 3]);

        matUpdate($this, 0, ['New Baby'])->assertOk();
        expect(matOf($parent->children()->sole()))->toBe(matOf($parent))
            ->and(matSizes())->toBe([4, 3]);
    });

    it('moves the family together when the parent’s mat has no room for a new child', function () {
        [$parent] = matPeople([['children' => 1], ...array_fill(0, 8, [])], 0);
        app(MatService::class)->mats();
        expect(matSizes())->toBe([5, 5])->and(matOf($parent))->toBe(1);
        // Three leave Mat 2, so it has room for the family of three.
        $leaving = collect(app(MatService::class)->mats()[1]['members'])->take(3)->pluck('id');
        HangoutRegistration::whereIn('id', $leaving)->delete();

        matUpdate($this, 0, ['Child 0-1', 'New Baby'])->assertOk();
        expect(matOf($parent))->toBe(2)
            ->and($parent->children()->get()->map(fn($child) => matOf($child))->unique()->all())->toBe([2])
            ->and(matSizes())->toBe([3, 5]);
    });

    it('removes a mat left empty when children are taken off a registration', function () {
        matPeople([['children' => 6]]);
        expect(matSizes())->toBe([5, 2]);

        matUpdate($this, 0, ['Child 0-1', 'Child 0-2', 'Child 0-3', 'Child 0-4'])->assertOk();
        expect(matSizes())->toBe([5])
            ->and(HangoutMat::pluck('number')->all())->toBe([1]);
    });
});

/** A signed-in user's API token, with a role if given. */
function matToken(?string $role = null): string
{
    $user = User::forceCreate([
        'first_name' => 'Test', 'last_name' => 'User', 'email' => uniqid() . '@example.com',
        'phone_number' => '08000000000', 'password' => Hash::make('password'),
    ]);
    if ($role) {
        $user->assignRole(Spatie\Permission\Models\Role::findOrCreate($role, 'web'));
    }

    return $user->createToken('test')->plainTextToken;
}

/** Back to an anonymous visitor after a signed-in request in the same test. */
function matGuest(Tests\TestCase $test): void
{
    $test->withoutToken();
    auth()->shouldUse('web');
    auth()->forgetGuards();
}

/** A second mat holding the people given, made by hand. */
function matTwo(array $registrations): HangoutMat
{
    $mat = HangoutMat::create(['number' => 2]);
    HangoutRegistration::whereIn('id', array_map(fn($r) => $r->id, $registrations))->update(['mat_id' => $mat->id]);

    return $mat;
}

describe('admin mats', function () {
    it('is only for admins', function () {
        [$person] = matPeople([[], []]);
        $before = matSeating();
        $calls = [
            ['getJson', '/api/admin/hangout/mats'],
            ['postJson', '/api/admin/hangout/mats/regroup'],
            ['patchJson', "/api/admin/hangout/mats/people/adult/{$person->id}"],
        ];
        foreach ($calls as [$method, $url]) {
            $this->{$method}($url, ['mat_id' => null])->assertUnauthorized();
        }
        $member = matToken(RoleEnum::MEMBER->value);
        foreach ($calls as [$method, $url]) {
            $this->withToken($member)->{$method}($url, ['mat_id' => null])->assertForbidden();
        }
        expect(matSeating())->toBe($before);
    });

    it('lists every mat with each person’s contact and Glory Team tag', function () {
        gloryTeamUser('worker0@example.com', '07000000000');
        matPeople([['email' => 'worker0@example.com', 'children' => 1], [], []]);

        $data = $this->withToken(matToken(RoleEnum::ADMIN->value))->getJson('/api/admin/hangout/mats')
            ->assertOk()
            ->assertJsonPath('message', 'Mats retrieved.')
            ->json('data');
        expect($data['capacity'])->toBe(5)
            ->and($data['people'])->toBe(4)
            ->and($data['glory_team'])->toBe(1)
            ->and($data['mats'][0]['members'][0])->toMatchArray([
                'kind' => 'adult', 'full_name' => 'Person 0', 'child' => false, 'parent' => null, 'phone_number' => '08090000000', 'glory_team' => true,
            ])
            ->and($data['mats'][0]['members'][1])->toMatchArray([
                'kind' => 'child', 'full_name' => 'Child 0-1', 'child' => true, 'parent' => 'Person 0', 'phone_number' => '08090000000', 'glory_team' => false,
            ])
            ->and(array_keys($data['mats'][0]['members'][0]))->toBe(['kind', 'id', 'full_name', 'gender', 'child', 'parent', 'phone_number', 'glory_team', 'present']);
    });

    it('moves a parent with the children on their mat, leaving updated_at alone', function () {
        [$ada, $b, $c] = matPeople([['name' => 'Ada Obi', 'children' => 2], [], []]);
        app(MatService::class)->mats();
        $two = matTwo([$b, $c]);
        $updatedAt = $ada->fresh()->updated_at;
        $this->travel(1)->hours();

        $data = $this->withToken(matToken(RoleEnum::ADMIN->value))
            ->patchJson("/api/admin/hangout/mats/people/adult/{$ada->id}", ['mat_id' => $two->id])
            ->assertOk()
            ->assertJsonPath('message', 'Moved Ada Obi and 2 children to Mat 2.')
            ->json('data');
        // Mat 1 was left empty, so it's gone.
        expect(array_column($data['mats'], 'number'))->toBe([2])
            ->and($data['mats'][0]['size'])->toBe(5)
            ->and(HangoutMat::pluck('number')->all())->toBe([2])
            ->and($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('moves a child alone', function () {
        [$ada, $b] = matPeople([['name' => 'Ada Obi', 'children' => 2], []]);
        app(MatService::class)->mats();
        $two = matTwo([$b]);
        $child = $ada->children()->orderBy('id')->first();

        $this->withToken(matToken(RoleEnum::ADMIN->value))
            ->patchJson("/api/admin/hangout/mats/people/child/{$child->id}", ['mat_id' => $two->id])
            ->assertOk()
            ->assertJsonPath('message', 'Moved Child 0-1 to Mat 2.');
        expect(matOf($child))->toBe(2)->and(matOf($ada))->toBe(1);
    });

    it('refuses a mat without room, or the mat they are on', function () {
        // Ada and her child on Mat 1 (5 people), Mat 2 has 4.
        [$ada] = matPeople([['name' => 'Ada Obi', 'children' => 1], ...array_fill(0, 7, [])]);
        $mats = app(MatService::class)->mats();
        expect(array_column($mats, 'size'))->toBe([5, 4])->and(matOf($ada))->toBe(1);
        $other = collect($mats[1]['members'])->first();
        [$one, $two] = [HangoutMat::where('number', 1)->value('id'), HangoutMat::where('number', 2)->value('id')];
        $this->withToken(matToken(RoleEnum::ADMIN->value));
        $move = fn(string $kind, int $id, ?int $mat) => $this->patchJson("/api/admin/hangout/mats/people/{$kind}/{$id}", ['mat_id' => $mat]);

        $move('adult', $ada->id, $two)->assertUnprocessable()->assertJsonPath('errors.mat.0', 'Mat 2 has room for 1 more.');
        $move('adult', $ada->id, $one)->assertUnprocessable()->assertJsonPath('errors.mat.0', 'Ada Obi is already on Mat 1.');
        $move('adult', $other['id'], $one)->assertUnprocessable()->assertJsonPath('errors.mat.0', 'Mat 1 is full.');
        // Someone whose registration changed since the admin loaded the mats (a child's
        // row is re-made each time the parent updates): a plain message, as paintball gives.
        $move('adult', 999999, $one)->assertUnprocessable()
            ->assertJsonPath('errors.person.0', 'That person’s registration has changed. Refresh to see the latest mats.');
        $move('adult', $ada->id, 999999)->assertUnprocessable()->assertJsonPath('errors.mat_id.0', 'That mat has gone. Refresh to see the latest mats.');
        expect(array_column(app(MatService::class)->mats(), 'size'))->toBe([5, 4]);
    });

    it('moves someone to a new mat, and removes the mat they left if it is empty', function () {
        [$a, $b] = matPeople([[], []]);
        expect(matSizes())->toBe([2]);
        $this->withToken(matToken(RoleEnum::ADMIN->value));

        $this->patchJson("/api/admin/hangout/mats/people/adult/{$a->id}", ['mat_id' => null])
            ->assertOk()->assertJsonPath('message', 'Moved Person 0 to Mat 2.');
        $two = HangoutMat::where('number', 2)->value('id');
        $this->patchJson("/api/admin/hangout/mats/people/adult/{$b->id}", ['mat_id' => $two])
            ->assertOk()->assertJsonPath('data.mats.0.number', 2);
        expect(HangoutMat::pluck('number')->all())->toBe([2])->and(matSizes())->toBe([2]);
    });

    it('keeps a child an admin moved when the parent updates', function () {
        [$parent] = matPeople([['children' => 1], [], [], []]);
        app(MatService::class)->mats();
        $child = $parent->children()->sole();
        $this->withToken(matToken(RoleEnum::ADMIN->value))
            ->patchJson("/api/admin/hangout/mats/people/child/{$child->id}", ['mat_id' => null])->assertOk();
        expect(matOf($child))->toBe(2);

        matGuest($this);
        matUpdate($this, 0, ['Child 0-1'])->assertOk();
        expect(matOf($parent->children()->sole()))->toBe(2)->and(matOf($parent))->toBe(1);
    });

    it('regroups everyone', function () {
        $people = matPeople(array_fill(0, 6, []));
        expect(matSizes())->toBe([3, 3]);
        $this->withToken(matToken(RoleEnum::ADMIN->value));
        $this->patchJson("/api/admin/hangout/mats/people/adult/{$people[0]->id}", ['mat_id' => null])->assertOk();
        $this->patchJson("/api/admin/hangout/mats/people/adult/{$people[1]->id}", ['mat_id' => null])->assertOk();
        // Person 0 sat on Mat 1 and Person 1 on Mat 2: each now has a new mat of their own.
        expect(matSizes())->toBe([2, 2, 1, 1]);

        $this->postJson('/api/admin/hangout/mats/regroup')
            ->assertOk()
            ->assertJsonPath('message', 'Regrouped everyone onto 2 mats.')
            ->assertJsonPath('data.mats.*.size', [3, 3]);
        expect(HangoutMat::orderBy('number')->pluck('number')->all())->toBe([1, 2]);
    });
});

/** Someone new registering on the page. */
function matRegister(Tests\TestCase $test, array $overrides = []): Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/hangout/registrations', array_merge([
        'full_name' => 'Ada Obi', 'gender' => 'Female', 'email' => 'ada@example.com', 'phone_number' => '08012345678',
        'game' => 'Archery', 'menu' => 'Rice and Chicken',
    ], $overrides));
}

describe('mats for members and exports', function () {
    it('tells a member their mat and who is on it when they register', function () {
        matPeople([[], [], []]);
        $this->travel(1)->hours(); // Ada registers after them.

        $mats = matRegister($this)->assertCreated()->json('data.registration.mats');
        expect($mats['capacity'])->toBe(5)
            ->and($mats['final'])->toBeFalse()
            ->and($mats['mats'])->toHaveCount(1)
            ->and($mats['mats'][0]['number'])->toBe(1)
            ->and($mats['mats'][0]['size'])->toBe(4)
            ->and(array_keys($mats['mats'][0]['members'][0]))->toBe(['full_name', 'child', 'yours', 'glory_team'])
            ->and(collect($mats['mats'][0]['members'])->pluck('yours', 'full_name')->all())
            ->toBe(['Person 0' => false, 'Person 1' => false, 'Person 2' => false, 'Ada Obi' => true]);
    });

    it('shows a parent their children on the mat, and the Glory Team member', function () {
        gloryTeamUser('worker0@example.com', '07000000000');
        matPeople([['email' => 'worker0@example.com'], []]);
        $this->travel(1)->hours(); // Ada registers after them.

        $members = matRegister($this, ['children' => [['full_name' => 'Tobi Obi', 'gender' => 'Male', 'game' => 'Face Painting', 'menu' => 'Rice and Chicken']]])
            ->assertCreated()
            ->json('data.registration.mats.mats.0.members');
        expect($members)->toBe([
            ['full_name' => 'Person 0', 'child' => false, 'yours' => false, 'glory_team' => true],
            ['full_name' => 'Person 1', 'child' => false, 'yours' => false, 'glory_team' => false],
            ['full_name' => 'Ada Obi', 'child' => false, 'yours' => true, 'glory_team' => false],
            ['full_name' => 'Tobi Obi', 'child' => true, 'yours' => true, 'glory_team' => false],
        ]);
    });

    it('says the mats are final once registration closes, and finds them by lookup', function () {
        matPeople([[], []]);
        $this->travelTo('2026-11-28 11:00:00');

        $this->postJson('/api/hangout/registrations/lookup', ['email' => 'person1@example.com', 'phone_number' => '08090000001'])
            ->assertOk()
            ->assertJsonPath('data.registrations.0.mats.final', true)
            ->assertJsonPath('data.registrations.0.mats.mats.0.number', 1)
            ->assertJsonPath('data.registrations.0.mats.mats.0.members.1', ['full_name' => 'Person 1', 'child' => false, 'yours' => true, 'glory_team' => false]);
    });

    it('exports every field of each matching adult, with their mat, under lower-case headers', function () {
        config(['hangout.game_prices' => ['Archery' => ['amount' => 2000, 'confirmed' => true, 'source' => 'Test.']]]);
        matPeople([
            ['name' => 'Ada Obi', 'email' => 'ada@example.com', 'children' => 2],
            ['name' => 'Bola Ade', 'email' => 'bola@example.com', 'game' => 'Bowling'],
            ['name' => 'Chidi Okafor', 'email' => 'chidi@example.com'],
        ]);

        $response = $this->withToken(matToken(RoleEnum::ADMIN->value))
            ->get('/api/admin/hangout/registrations/export/csv?game=Archery')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertHeader('content-disposition', 'attachment; filename="gccc-hangout-2026-registrations-2026-11-01.csv"');
        // No byte-order mark, so the first header is exactly "name". Newest first, as the list is.
        // Standard CSV: a value with a space is quoted. Amounts are plain numbers; times are Lagos time.
        expect($response->getContent())->toBe(implode("\n", [
            'name,email,mat,gender,phone_number,whatsapp_number,game,game_price,meal,children,support_pledged,registered,last_updated,attended,attended_at,children_attended,feedback,played,children_played,served,children_served,support_received',
            '"Chidi Okafor",chidi@example.com,"Mat 1",Female,08090000002,,Archery,2000,"Rice and Chicken",0,,"2026-11-01 12:02","2026-11-01 12:02",No,,0,,No,0,No,0,',
            '"Ada Obi",ada@example.com,"Mat 1",Female,08090000000,,Archery,2000,"Rice and Chicken",2,,"2026-11-01 12:00","2026-11-01 12:00",No,,0,,No,0,No,0,',
        ]) . "\n");
    });

    it('guards cells that would run as a formula, but leaves phone numbers alone', function () {
        matPeople([['name' => '=HYPERLINK("http://x")'], ['name' => 'Ada Obi', 'phone' => '+234 809 000 0001']]);

        $body = $this->withToken(matToken(RoleEnum::ADMIN->value))->get('/api/admin/hangout/registrations/export/csv')->assertOk()->getContent();
        expect($body)->toContain("\"'=HYPERLINK(\"\"http://x\"\")\",person0@example.com")
            ->toContain("\n\"Ada Obi\",person1@example.com,")
            ->toContain(',"+234 809 000 0001",');
    });

    it('keeps the CSV for admins', function () {
        matPeople([[]]);
        $this->get('/api/admin/hangout/registrations/export/csv', ['Accept' => 'application/json'])->assertUnauthorized();
        $this->withToken(matToken(RoleEnum::MEMBER->value))->get('/api/admin/hangout/registrations/export/csv', ['Accept' => 'application/json'])->assertForbidden();
    });

    it('exports the mats in the Excel workbook', function () {
        gloryTeamUser('worker0@example.com', '07000000000');
        matPeople([['email' => 'worker0@example.com'], ['children' => 1]]);

        $bytes = $this->withToken(matToken(RoleEnum::ADMIN->value))->get('/api/admin/hangout/registrations/export')->assertOk()->getContent();
        // The workbook is stored uncompressed, so its text can be read straight from the bytes.
        expect($bytes)->toContain('name="Mats"')
            ->toContain('>Mat 1<')
            ->toContain('>3 people: 1 Glory Team, 2 women, 0 men, 1 child<')
            ->toContain('>glory_team<')
            ->toContain('>adult_or_child<')
            ->toContain('>Yes<')
            // The registrations and children sheets carry each person's mat too.
            ->toContain('>mat<')
            ->toContain('>parent_name<')
            ->not->toContain('>Glory Team<');
    });
});
