<?php

use App\Enums\RoleEnum;
use App\Models\HangoutRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

// Registration is open until the hangout starts (2026-11-28 10:00); pin "now" before it.
beforeEach(fn() => $this->travelTo('2026-11-01 12:00:00'));

/** A signed-in user's API token, with a role if given. */
function settingsToken(?string $role = null): string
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
function settingsGuest(Tests\TestCase $test): void
{
    $test->withoutToken();
    auth()->shouldUse('web');
    auth()->forgetGuards();
}

/** What the registration form sends, for Ada unless overridden. */
function settingsPayload(array $overrides = []): array
{
    return array_merge([
        'full_name' => 'Ada Obi', 'gender' => 'Female', 'email' => 'ada@example.com', 'phone_number' => '08012345678',
        'game' => 'Archery', 'menu' => 'Rice and Chicken',
    ], $overrides);
}

function settingsChild(string $name, string $game = 'Football'): array
{
    return ['full_name' => $name, 'gender' => 'Male', 'game' => $game, 'menu' => 'Rice and Chicken'];
}

/** An admin changes the switches, then the test carries on as a member of the public. */
function settingsSwitch(Tests\TestCase $test, array $changes): Illuminate\Testing\TestResponse
{
    $response = $test->withToken(settingsToken(RoleEnum::ADMIN->value))->patchJson('/api/admin/hangout/settings', $changes);
    settingsGuest($test);

    return $response;
}

describe('registration switches', function () {
    it('is only for admins', function () {
        $this->getJson('/api/admin/hangout/settings')->assertUnauthorized();
        $this->patchJson('/api/admin/hangout/settings', ['new_registrations_open' => false])->assertUnauthorized();
        $member = settingsToken(RoleEnum::MEMBER->value);
        $this->withToken($member)->getJson('/api/admin/hangout/settings')->assertForbidden();
        $this->withToken($member)->patchJson('/api/admin/hangout/settings', ['new_registrations_open' => false])->assertForbidden();
        settingsGuest($this);

        $this->getJson('/api/hangout')->assertJsonPath('data.registration_open', true);
    });

    it('starts with registration open and children allowed', function () {
        $this->withToken(settingsToken(RoleEnum::ADMIN->value))
            ->getJson('/api/admin/hangout/settings')
            ->assertOk()
            ->assertJsonPath('data.new_registrations_open', true)
            ->assertJsonPath('data.children_can_be_added', true)
            ->assertJsonPath('data.updates_open', true);
        settingsGuest($this);

        $this->getJson('/api/hangout')
            ->assertJsonPath('data.registration_open', true)
            ->assertJsonPath('data.updates_open', true)
            ->assertJsonPath('data.children_can_be_added', true);
    });

    it('closes registration to new people, while those registered can still update', function () {
        HangoutRegistration::create(settingsPayload());

        settingsSwitch($this, ['new_registrations_open' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Registration is closed to new people. Those already registered can still update theirs.')
            ->assertJsonPath('data.new_registrations_open', false)
            ->assertJsonPath('data.children_can_be_added', true);

        $this->getJson('/api/hangout')
            ->assertJsonPath('data.registration_open', false)
            ->assertJsonPath('data.updates_open', true);
        $this->postJson('/api/hangout/registrations', settingsPayload(['email' => 'bola@example.com', 'full_name' => 'Bola Ade']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Registration has closed, so we can’t take new registrations. If you’ve registered already, use “Update my registration” to find yours.');
        expect(HangoutRegistration::count())->toBe(1);

        $this->postJson('/api/hangout/registrations', settingsPayload(['menu' => 'Abula and Beef']))
            ->assertOk()
            ->assertJsonPath('data.updated', true);
        expect(HangoutRegistration::sole()->menu)->toBe('Abula and Beef');
    });

    it('opens registration again', function () {
        settingsSwitch($this, ['new_registrations_open' => false])->assertOk();

        settingsSwitch($this, ['new_registrations_open' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Registration is open again.');
        $this->postJson('/api/hangout/registrations', settingsPayload())->assertCreated();
    });

    it('stops members adding children when they update, but lets them change or remove the ones they have', function () {
        $ada = HangoutRegistration::create(settingsPayload());
        $ada->children()->create(settingsChild('Tobi Obi'));

        settingsSwitch($this, ['children_can_be_added' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Members can no longer add children when they update.');
        $this->getJson('/api/hangout')->assertJsonPath('data.children_can_be_added', false);

        $this->postJson('/api/hangout/registrations', settingsPayload(['children' => [settingsChild('Tobi Obi'), settingsChild('Kemi Obi')]]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.children.0', 'Adding children has closed. You can still change or remove the children on your registration.');
        expect($ada->children()->pluck('full_name')->all())->toBe(['Tobi Obi']);

        $this->postJson('/api/hangout/registrations', settingsPayload(['children' => [settingsChild('Tobi Obi', 'Face Painting')]]))->assertOk();
        expect($ada->children()->sole()->game)->toBe('Face Painting');
        $this->postJson('/api/hangout/registrations', settingsPayload(['children' => []]))->assertOk();
        expect($ada->children()->count())->toBe(0);

        settingsSwitch($this, ['children_can_be_added' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Members can add children when they update.');
        $this->postJson('/api/hangout/registrations', settingsPayload(['children' => [settingsChild('Kemi Obi')]]))->assertOk();
        expect($ada->children()->count())->toBe(1);
    });

    it('still lets a new registration bring children while registration is open', function () {
        settingsSwitch($this, ['children_can_be_added' => false])->assertOk();

        $this->postJson('/api/hangout/registrations', settingsPayload(['children' => [settingsChild('Tobi Obi')]]))->assertCreated();
    });

    it('changes both switches at once', function () {
        settingsSwitch($this, ['new_registrations_open' => false, 'children_can_be_added' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Registration is closed to new people. Those already registered can still update theirs. Members can no longer add children when they update.')
            ->assertJsonPath('data.new_registrations_open', false)
            ->assertJsonPath('data.children_can_be_added', false);
    });

    it('needs at least one switch, each on or off', function (array $changes, string $field) {
        settingsSwitch($this, $changes)->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'nothing'    => [[], 'new_registrations_open'],
        'not on/off' => [['new_registrations_open' => 'maybe'], 'new_registrations_open'],
        'children'   => [['children_can_be_added' => 'yes please'], 'children_can_be_added'],
    ]);

    it('shows admins whether registration is open in the summary', function () {
        $admin = settingsToken(RoleEnum::ADMIN->value);
        $this->withToken($admin)->patchJson('/api/admin/hangout/settings', ['new_registrations_open' => false])->assertOk();

        $this->getJson('/api/admin/hangout/registrations')
            ->assertJsonPath('data.summary.registration_open', false)
            ->assertJsonPath('data.summary.updates_open', true);
    });

    it('takes no registrations or updates once the hangout has started, whatever the switches say', function () {
        HangoutRegistration::create(settingsPayload());
        $this->travelTo('2026-11-28 10:00:01');

        $this->withToken(settingsToken(RoleEnum::ADMIN->value))
            ->getJson('/api/admin/hangout/settings')
            ->assertJsonPath('data.new_registrations_open', true)
            ->assertJsonPath('data.updates_open', false);
        settingsGuest($this);
        $this->getJson('/api/hangout')
            ->assertJsonPath('data.registration_open', false)
            ->assertJsonPath('data.updates_open', false);
        $this->postJson('/api/hangout/registrations', settingsPayload(['menu' => 'Abula and Beef']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Registration for the hangout has closed.');
    });
});
