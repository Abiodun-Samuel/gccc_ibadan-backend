<?php

use App\Enums\RoleEnum;
use App\Http\Controllers\HangoutGameController;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// The hangout starts at 10:00 on 2026-11-28; people are marked as they play.
beforeEach(fn() => $this->travelTo('2026-11-28 09:40:00'));

/**
 * Registrations made a week before, a minute apart. Each spec may give:
 * name, email, phone, game, children ([name => game]). Returns them.
 */
function gamePeople(array $specs): array
{
    $made = [];
    foreach (array_values($specs) as $i => $spec) {
        $registration = HangoutRegistration::create([
            'full_name'    => $spec['name'] ?? "Person {$i}",
            'gender'       => 'Female',
            'email'        => $spec['email'] ?? "person{$i}@example.com",
            'phone_number' => $spec['phone'] ?? sprintf('0809%07d', $i),
            'game'         => $spec['game'] ?? 'Archery',
            'menu'         => 'Rice and Chicken',
        ]);
        $at = Carbon::parse('2026-11-21 08:00:00')->addMinutes($i);
        $registration->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        foreach ($spec['children'] ?? [] as $name => $game) {
            $registration->children()->create(['full_name' => $name, 'gender' => 'Male', 'game' => $game, 'menu' => 'Rice and Chicken']);
        }
        $made[] = $registration;
    }

    return $made;
}

/** A signed-in user's API token, with a role if given. */
function gameToken(?string $role = null): string
{
    $user = User::forceCreate([
        'first_name' => 'Test', 'last_name' => 'User', 'email' => uniqid() . '@example.com',
        'phone_number' => '08000000000', 'password' => Hash::make('password'),
    ]);
    if ($role) {
        $user->assignRole(Role::findOrCreate($role, 'web'));
    }

    return $user->createToken('test')->plainTextToken;
}

function playedUrl(HangoutRegistration|HangoutRegistrationChild $person): string
{
    $kind = $person instanceof HangoutRegistration ? 'adult' : 'child';

    return "/api/admin/hangout/games/players/{$kind}/{$person->id}";
}

describe('game players', function () {
    it('is only for admins', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi']]);

        $this->getJson('/api/admin/hangout/games/players?game=Archery')->assertUnauthorized();
        $this->patchJson(playedUrl($ada), ['played' => true])->assertUnauthorized();
        $member = gameToken(RoleEnum::MEMBER->value);
        $this->withToken($member)->getJson('/api/admin/hangout/games/players?game=Archery')->assertForbidden();
        $this->withToken($member)->patchJson(playedUrl($ada), ['played' => true])->assertForbidden();
        expect($ada->fresh()->played_at)->toBeNull();
    });

    it('lists every adult and child who picked the game, by name, with their mat and a phone to call', function () {
        [$ada, $bola] = gamePeople([
            ['name' => 'Ada Obi', 'phone' => '08011111111', 'game' => 'Bowling', 'children' => ['Tobi Obi' => 'Horse Riding', 'Kemi Obi' => 'Bowling']],
            ['name' => 'bola Ade', 'phone' => '08022222222', 'game' => 'Horse Riding'],
            ['name' => 'Chidi Okafor', 'game' => 'Archery'],
        ]);
        $tobi = $ada->children()->where('full_name', 'Tobi Obi')->sole();

        $response = $this->withToken(gameToken(RoleEnum::ADMIN->value))
            ->getJson('/api/admin/hangout/games/players?game=' . urlencode('Horse Riding'))
            ->assertOk()
            ->assertJsonPath('data.game', 'Horse Riding')
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.played', 0);
        $players = $response->json('data.players');
        expect(array_map(fn(array $player) => array_diff_key($player, ['mat' => true]), $players))->toBe([
            [
                'kind' => 'adult', 'id' => $bola->id, 'full_name' => 'bola Ade', 'child' => false, 'parent' => null,
                'phone_number' => '08022222222', 'played_at' => null,
            ],
            [
                'kind' => 'child', 'id' => $tobi->id, 'full_name' => 'Tobi Obi', 'child' => true, 'parent' => 'Ada Obi',
                'phone_number' => '08011111111', 'played_at' => null,
            ],
        ]);
        // A child sits with their parent.
        $adasMat = $this->getJson('/api/admin/hangout/games/players?game=Bowling')->json('data.players.0');
        expect($adasMat['full_name'])->toBe('Ada Obi')
            ->and($players[0]['mat'])->toMatch('/^Mat \d+$/')
            ->and($players[1]['mat'])->toBe($adasMat['mat']);
    });

    it('marks someone as played at that moment, keeps the first time, and unmarks them, leaving their last update alone', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Archery']]]);
        $tobi = $ada->children()->sole();
        $updatedAt = $ada->fresh()->updated_at;
        $this->withToken(gameToken(RoleEnum::ADMIN->value));

        $this->patchJson(playedUrl($ada), ['played' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Ada Obi has played Archery.')
            ->assertJsonPath('data.game', 'Archery')
            ->assertJsonPath('data.played', 1)
            ->assertJsonPath('data.players.1.played_at', null); // Tobi
        expect($ada->fresh()->played_at->equalTo(now()))->toBeTrue();

        $first = now()->toImmutable();
        $this->travel(20)->minutes();
        $this->patchJson(playedUrl($ada), ['played' => true])->assertOk();
        $this->patchJson(playedUrl($tobi), ['played' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Tobi Obi has played Archery.')
            ->assertJsonPath('data.played', 2);
        expect($ada->fresh()->played_at->equalTo($first))->toBeTrue()
            ->and($tobi->fresh()->played_at->equalTo(now()))->toBeTrue();

        $this->patchJson(playedUrl($ada), ['played' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Ada Obi is no longer marked as played.')
            ->assertJsonPath('data.played', 1);
        expect($ada->fresh()->played_at)->toBeNull()
            ->and($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('says when the person has gone, and checks what it is sent', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Archery']]]);
        $tobi = $ada->children()->sole();
        $tobi->delete();
        $this->withToken(gameToken(RoleEnum::ADMIN->value));

        $this->patchJson(playedUrl($tobi), ['played' => true])
            ->assertNotFound()->assertJsonPath('message', HangoutGameController::PERSON_GONE);
        $this->patchJson(playedUrl($ada), [])->assertUnprocessable()->assertJsonValidationErrors('played');
        $this->patchJson(playedUrl($ada), ['played' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('played');
        $this->getJson('/api/admin/hangout/games/players')->assertUnprocessable()->assertJsonValidationErrors('game');
        $this->getJson('/api/admin/hangout/games/players?game=Skydiving')->assertUnprocessable()->assertJsonValidationErrors('game');
        expect($ada->fresh()->played_at)->toBeNull();
    });

    it('keeps having played through a member’s update, unless their game changes', function () {
        [$ada] = gamePeople([[
            'name' => 'Ada Obi', 'email' => 'ada@example.com', 'phone' => '08012345678', 'game' => 'Archery',
            'children' => ['Tobi Obi' => 'Football', 'Kemi Obi' => 'Football'],
        ]]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));
        foreach ([$ada, ...$ada->children()->get()] as $person) {
            $this->patchJson(playedUrl($person), ['played' => true])->assertOk();
        }
        $this->withoutToken();
        auth()->shouldUse('web');
        auth()->forgetGuards();

        // Before the start, so updates are still open. Kemi switches game; Tobi and Ada don't.
        $child = fn(string $name, string $game) => ['full_name' => $name, 'gender' => 'Male', 'game' => $game, 'menu' => 'Rice and Chicken'];
        $update = [
            'full_name' => 'Ada Obi', 'gender' => 'Female', 'email' => 'ada@example.com', 'phone_number' => '08012345678',
            'game' => 'Archery', 'menu' => 'Abula and Beef',
            'children' => [$child('Tobi Obi', 'Football'), $child('Kemi Obi', 'Bowling')],
        ];
        $this->postJson('/api/hangout/registrations', $update)->assertOk();
        $played = fn() => $ada->children()->pluck('played_at', 'full_name');
        expect($ada->fresh()->played_at)->not->toBeNull()
            ->and($played()['Tobi Obi'])->not->toBeNull()
            ->and($played()['Kemi Obi'])->toBeNull();

        // Ada switches game.
        $this->postJson('/api/hangout/registrations', ['game' => 'Bowling'] + $update)->assertOk();
        expect($ada->fresh()->played_at)->toBeNull()
            ->and($played()['Tobi Obi'])->not->toBeNull();
    });
});

describe('meals served', function () {
    it('is only for admins', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi']]);

        $this->getJson('/api/admin/hangout/meals/people?menu=' . urlencode('Rice and Chicken'))->assertUnauthorized();
        $this->patchJson("/api/admin/hangout/meals/people/adult/{$ada->id}", ['served' => true])->assertUnauthorized();
        $member = gameToken(RoleEnum::MEMBER->value);
        $this->withToken($member)->patchJson("/api/admin/hangout/meals/people/adult/{$ada->id}", ['served' => true])->assertForbidden();
        expect($ada->fresh()->served_at)->toBeNull();
    });

    it('lists everyone on a meal, adults and children, and ticks them off as they collect it', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Football']], ['name' => 'Bola Ade']]);
        $tobi = $ada->children()->sole();
        $updatedAt = $ada->fresh()->updated_at;
        $this->withToken(gameToken(RoleEnum::ADMIN->value));

        $this->getJson('/api/admin/hangout/meals/people?menu=' . urlencode('Rice and Chicken'))
            ->assertOk()
            ->assertJsonPath('data.menu', 'Rice and Chicken')
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.served', 0)
            ->assertJsonPath('data.people.*.full_name', ['Ada Obi', 'Bola Ade', 'Tobi Obi'])
            ->assertJsonPath('data.people.2.parent', 'Ada Obi');

        $this->patchJson("/api/admin/hangout/meals/people/child/{$tobi->id}", ['served' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Tobi Obi has been served.')
            ->assertJsonPath('data.served', 1);
        $first = now()->toImmutable();
        $this->travel(10)->minutes();
        $this->patchJson("/api/admin/hangout/meals/people/child/{$tobi->id}", ['served' => true])->assertOk();
        expect($tobi->fresh()->served_at->equalTo($first))->toBeTrue();

        $this->patchJson("/api/admin/hangout/meals/people/child/{$tobi->id}", ['served' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Tobi Obi is no longer marked as served.')
            ->assertJsonPath('data.served', 0);
        $this->getJson('/api/admin/hangout/meals/people?menu=Pizza')->assertUnprocessable()->assertJsonValidationErrors('menu');
        $this->patchJson("/api/admin/hangout/meals/people/adult/{$ada->id}", [])->assertUnprocessable()->assertJsonValidationErrors('served');
        expect($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('counts the meals served in the summary', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Football']]]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));
        $this->patchJson("/api/admin/hangout/meals/people/adult/{$ada->id}", ['served' => true])->assertOk();

        $this->getJson('/api/admin/hangout/registrations')
            ->assertOk()
            ->assertJsonPath('data.summary.meals_served', ['Rice and Chicken' => 1, 'Abula and Beef' => 0])
            ->assertJsonPath('data.registrations.0.served_at', fn($at) => $at !== null)
            ->assertJsonPath('data.registrations.0.children.0.served_at', null);
    });
});

describe('changing someone’s game or meal', function () {
    it('is only for admins', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi']]);

        $this->patchJson("/api/admin/hangout/people/adult/{$ada->id}", ['game' => 'Bowling'])->assertUnauthorized();
        $this->withToken(gameToken(RoleEnum::MEMBER->value))->patchJson("/api/admin/hangout/people/adult/{$ada->id}", ['game' => 'Bowling'])->assertForbidden();
        expect($ada->fresh()->game)->toBe('Archery');
    });

    it('changes an adult’s game, clearing played and their paintball group, and their meal, keeping served', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'game' => 'Paintball', 'children' => ['Tobi Obi' => 'Football']]]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));
        $this->getJson('/api/admin/hangout/registrations')->assertOk(); // Ada gets a paintball group.
        $this->patchJson(playedUrl($ada), ['played' => true])->assertOk();
        $this->patchJson("/api/admin/hangout/meals/people/adult/{$ada->id}", ['served' => true])->assertOk();
        $updatedAt = $ada->fresh()->updated_at;
        expect($ada->fresh()->paintball_group_id)->not->toBeNull();

        $this->patchJson("/api/admin/hangout/people/adult/{$ada->id}", ['game' => 'Bowling'])
            ->assertOk()
            ->assertJsonPath('message', 'Changed Ada Obi’s game to Bowling.')
            ->assertJsonPath('data.registration.game', 'Bowling')
            ->assertJsonPath('data.registration.played_at', null)
            ->assertJsonPath('data.registration.children.0.full_name', 'Tobi Obi');
        $ada->refresh();
        expect($ada->paintball_group_id)->toBeNull()->and($ada->served_at)->not->toBeNull();

        $this->patchJson("/api/admin/hangout/people/adult/{$ada->id}", ['menu' => 'Abula and Beef'])
            ->assertOk()
            ->assertJsonPath('message', 'Changed Ada Obi’s meal to Abula and Beef.');
        $ada->refresh();
        expect($ada->menu)->toBe('Abula and Beef')
            ->and($ada->served_at)->not->toBeNull()
            ->and($ada->updated_at->equalTo($updatedAt))->toBeTrue();

        $this->patchJson("/api/admin/hangout/people/adult/{$ada->id}", ['menu' => 'Abula and Beef'])
            ->assertOk()->assertJsonPath('message', 'No change to Ada Obi.');
    });

    it('changes a child’s game or meal, replying with their parent’s registration', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Football']]]);
        $tobi = $ada->children()->sole();

        $this->withToken(gameToken(RoleEnum::ADMIN->value))
            ->patchJson("/api/admin/hangout/people/child/{$tobi->id}", ['game' => 'Kids Power Bike', 'menu' => 'Abula and Beef'])
            ->assertOk()
            ->assertJsonPath('message', 'Changed Tobi Obi’s game to Kids Power Bike and meal to Abula and Beef.')
            ->assertJsonPath('data.registration.id', $ada->id)
            ->assertJsonPath('data.registration.children.0.game', 'Kids Power Bike')
            ->assertJsonPath('data.registration.children.0.menu', 'Abula and Beef');
    });

    it('turns down a children-only game for an adult, an unknown meal, nothing, or someone gone', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi']]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));

        $this->patchJson("/api/admin/hangout/people/adult/{$ada->id}", ['game' => 'Kids Power Bike'])
            ->assertUnprocessable()->assertJsonValidationErrors('game');
        $this->patchJson("/api/admin/hangout/people/adult/{$ada->id}", ['menu' => 'Pizza'])
            ->assertUnprocessable()->assertJsonValidationErrors('menu');
        $this->patchJson("/api/admin/hangout/people/adult/{$ada->id}", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['game', 'menu']);
        $this->patchJson('/api/admin/hangout/people/child/999999', ['game' => 'Football'])
            ->assertNotFound()->assertJsonPath('message', HangoutGameController::PERSON_GONE);
        expect($ada->fresh()->game)->toBe('Archery');
    });
});

describe('pledges received', function () {
    it('marks a pledge as come in, counts it, and turns down a registration without one', function () {
        [$ada, $bola] = gamePeople([['name' => 'Ada Obi'], ['name' => 'Bola Ade']]);
        $ada->forceFill(['support_amount' => 5000])->saveQuietly();
        $updatedAt = $ada->fresh()->updated_at;
        $this->withToken(gameToken(RoleEnum::ADMIN->value));

        $this->patchJson("/api/admin/hangout/registrations/{$ada->id}/support", ['received' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Ada Obi’s pledge has come in.')
            ->assertJsonPath('data.registration.support_received_at', fn($at) => $at !== null);
        $this->getJson('/api/admin/hangout/registrations')
            ->assertJsonPath('data.summary.support_received', ['count' => 1, 'amount' => 5000]);

        $this->patchJson("/api/admin/hangout/registrations/{$bola->id}/support", ['received' => true])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Bola Ade hasn’t pledged anything.');
        $this->patchJson("/api/admin/hangout/registrations/{$ada->id}/support", ['received' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Ada Obi’s pledge is no longer marked as received.');
        expect($ada->fresh()->support_received_at)->toBeNull()
            ->and($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });
});

describe('cost so far and the mats on the day', function () {
    it('costs the games people played and the gate for everyone present', function () {
        config([
            'hangout.entry_fee'   => ['adult' => 1500, 'child' => 1000, 'confirmed' => true, 'source' => 'Test.'],
            'hangout.game_prices' => [
                'Archery'      => ['adult' => 4000, 'child' => 2000, 'confirmed' => true, 'source' => 'Test.'],
                'Horse Riding' => ['adult' => 1000, 'child' => 500, 'confirmed' => true, 'source' => 'Test.'],
            ],
        ]);
        [$ada, $bola] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Horse Riding']], ['name' => 'Bola Ade']]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));
        $this->patchJson("/api/admin/hangout/registrations/{$ada->id}/attendance", ['present' => true, 'with_children' => true])->assertOk();
        $this->patchJson("/api/admin/hangout/registrations/{$bola->id}/attendance", ['present' => true])->assertOk();
        $this->patchJson(playedUrl($ada), ['played' => true])->assertOk();
        $this->patchJson(playedUrl($ada->children()->sole()), ['played' => true])->assertOk();

        // Games: Ada's archery ₦4,000 + Tobi's horse ride ₦500. Gate: 2 adults × ₦1,500 + 1 child × ₦1,000.
        $this->getJson('/api/admin/hangout/registrations')
            ->assertOk()
            ->assertJsonPath('data.summary.cost_so_far', [
                'games' => [
                    ['game' => 'Archery', 'adults' => 1, 'children' => 0, 'subtotal' => 4000],
                    ['game' => 'Horse Riding', 'adults' => 0, 'children' => 1, 'subtotal' => 500],
                ],
                'games_total' => 4500,
                'gate'        => ['adults' => 2, 'children' => 1, 'total' => 4000],
                'total'       => 8500,
            ]);
    });

    it('shows who is here on each mat, and each adult’s mat in the list', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Football']], ['name' => 'Bola Ade']]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));
        $this->patchJson("/api/admin/hangout/registrations/{$ada->id}/attendance", ['present' => true])->assertOk();

        $mats = $this->getJson('/api/admin/hangout/mats')->assertOk()->json('data');
        $members = collect($mats['mats'])->flatMap(fn(array $mat) => $mat['members'])->pluck('present', 'full_name')->all();
        expect($mats['present'])->toBe(1)
            ->and(array_sum(array_column($mats['mats'], 'present')))->toBe(1)
            ->and($members)->toBe(['Ada Obi' => true, 'Tobi Obi' => false, 'Bola Ade' => false]);
        $this->getJson('/api/admin/hangout/registrations?search=Ada')
            ->assertJsonPath('data.registrations.0.mat', fn($mat) => (bool) preg_match('/^Mat \d+$/', $mat));
    });
});

describe('paintball play times', function () {
    it('sets the time a group plays, shown to its players', function () {
        gamePeople([['name' => 'Ada Obi', 'email' => 'ada@example.com', 'game' => 'Paintball']]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));
        $group = $this->getJson('/api/admin/hangout/registrations')->json('data.summary.paintball.groups.0');
        $url = "/api/admin/hangout/paintball/groups/{$group['id']}";

        $this->patchJson($url, ['name' => $group['name'], 'plays_at' => '12:30'])
            ->assertOk()
            ->assertJsonPath('data.groups.0.plays_at', '12:30');
        $this->patchJson($url, ['name' => $group['name'], 'plays_at' => 'noon'])
            ->assertUnprocessable()->assertJsonValidationErrors('plays_at');

        $this->withoutToken();
        auth()->shouldUse('web');
        auth()->forgetGuards();
        $this->postJson('/api/hangout/registrations/lookup', ['email' => 'ada@example.com'])
            ->assertOk()
            ->assertJsonPath('data.registrations.0.paintball.groups.0.plays_at', '12:30');
    });
});

describe('members’ own feedback', function () {
    it('opens when the hangout starts, and saves it from the email and phone they registered with', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'email' => 'ada@example.com', 'phone' => '08012345678']]);
        $ada->forceFill(['feedback' => 'Typed in by an admin'])->saveQuietly();
        $updatedAt = $ada->fresh()->updated_at;
        $send = fn(array $body) => $this->postJson('/api/hangout/feedback', $body + [
            'email' => ' ADA@example.com', 'phone_number' => '0801 234 5678', 'feedback' => '  Loved every minute!  ',
        ]);

        $send([])->assertUnprocessable()->assertJsonPath('message', 'Feedback opens when the hangout starts. See you there!');

        $this->travelTo('2026-11-28 15:00:00');
        $send(['phone_number' => '08000000000'])->assertNotFound();
        $send(['feedback' => ''])->assertUnprocessable()->assertJsonValidationErrors('feedback');
        $send(['feedback' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors('feedback');
        $send([])->assertOk()->assertJsonPath('message', 'Thank you for telling us about your day!');

        expect($ada->fresh()->feedback)->toBe('Loved every minute!')
            ->and($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });
});

describe('printable lists', function () {
    it('adds each game’s players and each meal’s people to the Excel workbook, with a column to tick', function () {
        [$ada] = gamePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi' => 'Archery']], ['name' => 'Bola Ade', 'game' => 'Bowling']]);
        $this->withToken(gameToken(RoleEnum::ADMIN->value));
        $this->patchJson(playedUrl($ada), ['played' => true])->assertOk();

        $bytes = $this->get('/api/admin/hangout/registrations/export')->assertOk()->getContent();
        // The workbook is stored uncompressed, so its text can be read straight from the bytes.
        expect($bytes)->toContain('name="Games"')->toContain('name="Meals"')->toContain('>tick<')
            ->toContain('>2 players, 1 played<')
            ->toContain('>1 player, 0 played<')
            ->toContain('>3 people, 0 served<')
            ->toContain('>Tobi Obi<');
    });
});
