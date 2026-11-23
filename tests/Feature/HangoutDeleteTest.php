<?php

use App\Enums\RoleEnum;
use App\Models\HangoutMat;
use App\Models\HangoutPaintballGroup;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Models\User;
use App\Services\MatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(fn() => $this->travelTo('2026-11-01 12:00:00'));

/**
 * Registrations made one after another, a minute apart. Each spec may give:
 * name, children (how many), game. Returns the registrations.
 */
function deletePeople(array $specs): array
{
    $made = [];
    foreach (array_values($specs) as $i => $spec) {
        $registration = HangoutRegistration::create([
            'full_name'    => $spec['name'] ?? "Person {$i}",
            'gender'       => 'Female',
            'email'        => "person{$i}@example.com",
            'phone_number' => sprintf('0809%07d', $i),
            'game'         => $spec['game'] ?? 'Archery',
            'menu'         => 'Rice and Chicken',
        ]);
        $registration->forceFill(['created_at' => now()->addMinutes($i), 'updated_at' => now()->addMinutes($i)])->saveQuietly();
        for ($c = 1; $c <= ($spec['children'] ?? 0); $c++) {
            $registration->children()->create([
                'full_name' => "Child {$i}-{$c}", 'gender' => 'Male', 'game' => $spec['game'] ?? 'Face Painting', 'menu' => 'Rice and Chicken',
            ]);
        }
        $made[] = $registration;
    }

    return $made;
}

/** A signed-in user's API token, with a role if given. */
function deleteToken(?string $role = null): string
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

/** The number of the mat someone is on, once anyone waiting is seated. */
function deleteMatOf(HangoutRegistration|HangoutRegistrationChild $person): ?int
{
    app(MatService::class)->seatNewcomers();

    return HangoutMat::find($person->fresh()?->mat_id)?->number;
}

describe('deleting a registration', function () {
    it('is only for admins', function () {
        [$ada] = deletePeople([['children' => 1]]);
        $child = $ada->children()->sole();
        $urls = [
            "/api/admin/hangout/registrations/{$ada->id}",
            "/api/admin/hangout/registrations/{$ada->id}/children/{$child->id}",
        ];
        foreach ($urls as $url) {
            $this->deleteJson($url)->assertUnauthorized();
        }
        $member = deleteToken(RoleEnum::MEMBER->value);
        foreach ($urls as $url) {
            $this->withToken($member)->deleteJson($url)->assertForbidden();
        }
        expect(HangoutRegistration::count())->toBe(1)->and(HangoutRegistrationChild::count())->toBe(1);
    });

    it('deletes the registration with the children on it, and no one else', function (int $children, string $message) {
        [$ada, $other] = deletePeople([['name' => 'Ada Obi', 'children' => $children], ['children' => 1]]);

        $this->withToken(deleteToken(RoleEnum::ADMIN->value))
            ->deleteJson("/api/admin/hangout/registrations/{$ada->id}")
            ->assertOk()
            ->assertJsonPath('message', $message);
        expect(HangoutRegistration::pluck('id')->all())->toBe([$other->id])
            ->and(HangoutRegistrationChild::pluck('hangout_registration_id')->all())->toBe([$other->id]);
    })->with([
        'no children'  => [0, 'Deleted Ada Obi’s registration.'],
        'one child'    => [1, 'Deleted Ada Obi’s registration and their child.'],
        'two children' => [2, 'Deleted Ada Obi’s registration and their 2 children.'],
    ]);

    it('frees their places, removing a mat left empty, and moves no one else', function () {
        // Bola's family of 5 fills Mat 1; Ada sits alone on Mat 2.
        [$bola, $ada] = deletePeople([['name' => 'Bola', 'children' => 4], ['name' => 'Ada Obi']]);
        expect(deleteMatOf($bola))->toBe(1)->and(deleteMatOf($ada))->toBe(2);

        $this->withToken(deleteToken(RoleEnum::ADMIN->value))->deleteJson("/api/admin/hangout/registrations/{$ada->id}")->assertOk();
        $mats = app(MatService::class)->mats();
        expect(array_column($mats, 'number'))->toBe([1])
            ->and(array_column($mats, 'size'))->toBe([5])
            ->and(deleteMatOf($bola))->toBe(1);
    });

    it('leaves the other paintball players in their group', function () {
        [$ada, $bola] = deletePeople([['name' => 'Ada Obi', 'game' => 'Paintball'], ['name' => 'Bola', 'game' => 'Paintball']]);
        $admin = deleteToken(RoleEnum::ADMIN->value);
        $this->withToken($admin)->getJson('/api/admin/hangout/registrations')->assertOk();
        $group = $bola->fresh()->paintball_group_id;
        expect($group)->not->toBeNull()->and($ada->fresh()->paintball_group_id)->toBe($group);

        $this->deleteJson("/api/admin/hangout/registrations/{$ada->id}")->assertOk();
        $this->getJson('/api/admin/hangout/registrations')
            ->assertOk()
            ->assertJsonPath('data.summary.paintball.groups.0.members.*.full_name', ['Bola']);
        expect($bola->fresh()->paintball_group_id)->toBe($group)->and(HangoutPaintballGroup::count())->toBe(1);
    });

    it('says when the registration has already gone', function () {
        [$ada] = deletePeople([[]]);
        $this->withToken(deleteToken(RoleEnum::ADMIN->value));
        $this->deleteJson("/api/admin/hangout/registrations/{$ada->id}")->assertOk();

        $this->deleteJson("/api/admin/hangout/registrations/{$ada->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'That registration has already been deleted. Refresh to see the latest registrations.');
    });
});

describe('deleting a child', function () {
    it('deletes one child, leaving the parent, their other children and their last update alone', function () {
        [$ada] = deletePeople([['name' => 'Ada Obi', 'children' => 2]]);
        [$first, $second] = $ada->children()->get()->all();
        $updatedAt = $ada->fresh()->updated_at;
        $this->travel(1)->hours();

        $this->withToken(deleteToken(RoleEnum::ADMIN->value))
            ->deleteJson("/api/admin/hangout/registrations/{$ada->id}/children/{$first->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Deleted Child 0-1 from Ada Obi’s registration.');
        expect($ada->fresh())->not->toBeNull()
            ->and($ada->children()->pluck('id')->all())->toBe([$second->id])
            ->and($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('frees the child’s place on the mat', function () {
        [$bola, $ada] = deletePeople([['name' => 'Bola', 'children' => 4], ['name' => 'Ada Obi']]);
        expect(array_column(app(MatService::class)->mats(), 'size'))->toBe([5, 1]);
        $child = $bola->children()->first();

        $this->withToken(deleteToken(RoleEnum::ADMIN->value))
            ->deleteJson("/api/admin/hangout/registrations/{$bola->id}/children/{$child->id}")
            ->assertOk();
        expect(array_column(app(MatService::class)->mats(), 'size'))->toBe([4, 1])
            ->and(deleteMatOf($bola))->toBe(1)
            ->and(deleteMatOf($ada))->toBe(2);
    });

    it('refuses a child who isn’t on that registration, or has gone', function () {
        [$ada, $bola] = deletePeople([['name' => 'Ada Obi', 'children' => 1], ['name' => 'Bola', 'children' => 1]]);
        $bolasChild = $bola->children()->sole();
        $this->withToken(deleteToken(RoleEnum::ADMIN->value));
        $gone = 'That child isn’t on this registration any more. Refresh to see the latest registrations.';

        $this->deleteJson("/api/admin/hangout/registrations/{$ada->id}/children/{$bolasChild->id}")
            ->assertNotFound()->assertJsonPath('message', $gone);
        $this->deleteJson("/api/admin/hangout/registrations/{$ada->id}/children/999999")
            ->assertNotFound()->assertJsonPath('message', $gone);
        $this->deleteJson("/api/admin/hangout/registrations/999999/children/{$bolasChild->id}")
            ->assertNotFound()->assertJsonPath('message', $gone);
        expect(HangoutRegistrationChild::count())->toBe(2);
    });

    it('lists each child’s id for admins, so one can be deleted', function () {
        [$ada] = deletePeople([['children' => 1]]);

        $this->withToken(deleteToken(RoleEnum::ADMIN->value))
            ->getJson('/api/admin/hangout/registrations')
            ->assertOk()
            ->assertJsonPath('data.registrations.0.children.0.id', $ada->children()->sole()->id);
    });
});
