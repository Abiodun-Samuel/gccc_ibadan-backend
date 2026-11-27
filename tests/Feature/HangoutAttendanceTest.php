<?php

use App\Enums\RoleEnum;
use App\Http\Controllers\HangoutAttendanceController;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// The hangout starts at 10:00 on 2026-11-28; people are marked present as they arrive.
beforeEach(fn() => $this->travelTo('2026-11-28 09:30:00'));

/**
 * Registrations made a week before, one after another, a minute apart. Each
 * spec may give: name, email, phone, children (their names). Returns the
 * registrations.
 */
function attendancePeople(array $specs): array
{
    $made = [];
    foreach (array_values($specs) as $i => $spec) {
        $registration = HangoutRegistration::create([
            'full_name'    => $spec['name'] ?? "Person {$i}",
            'gender'       => 'Female',
            'email'        => $spec['email'] ?? "person{$i}@example.com",
            'phone_number' => $spec['phone'] ?? sprintf('0809%07d', $i),
            'game'         => 'Archery',
            'menu'         => 'Rice and Chicken',
        ]);
        $at = Carbon::parse('2026-11-21 08:00:00')->addMinutes($i);
        $registration->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        foreach ($spec['children'] ?? [] as $name) {
            $registration->children()->create(['full_name' => $name, 'gender' => 'Male', 'game' => 'Football', 'menu' => 'Rice and Chicken']);
        }
        $made[] = $registration;
    }

    return $made;
}

/** A signed-in user's API token, with a role if given. */
function attendanceToken(?string $role = null): string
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

/** Back to an anonymous visitor after a signed-in request in the same test. */
function attendanceGuest(Tests\TestCase $test): void
{
    $test->withoutToken();
    auth()->shouldUse('web');
    auth()->forgetGuards();
}

function attendanceUrl(HangoutRegistration $registration, ?HangoutRegistrationChild $child = null): string
{
    return "/api/admin/hangout/registrations/{$registration->id}" . ($child ? "/children/{$child->id}" : '') . '/attendance';
}

/** Ada (with Tobi) arrives at 09:30, Bola at 09:45; Chidi hasn't come. Ada leaves feedback. */
function attendanceDay(Tests\TestCase $test): array
{
    [$ada, $bola, $chidi] = attendancePeople([
        ['name' => 'Ada Obi', 'email' => 'ada@example.com', 'children' => ['Tobi Obi', 'Kemi Obi']],
        ['name' => 'Bola Ade', 'email' => 'bola@example.com'],
        ['name' => 'Chidi Okafor', 'email' => 'chidi@example.com'],
    ]);
    $test->withToken(attendanceToken(RoleEnum::ADMIN->value));
    $test->patchJson(attendanceUrl($ada), ['present' => true])->assertOk();
    $test->patchJson(attendanceUrl($ada, $ada->children()->first()), ['present' => true])->assertOk();
    $test->patchJson("/api/admin/hangout/registrations/{$ada->id}/feedback", ['feedback' => 'Loved it'])->assertOk();
    $test->travel(15)->minutes();
    $test->patchJson(attendanceUrl($bola), ['present' => true])->assertOk();

    return [$ada, $bola, $chidi];
}

describe('marking attendance', function () {
    it('is only for admins', function () {
        [$ada] = attendancePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi']]]);
        $child = $ada->children()->sole();
        $requests = [
            [attendanceUrl($ada), ['present' => true, 'with_children' => true]],
            [attendanceUrl($ada, $child), ['present' => true]],
            ["/api/admin/hangout/registrations/{$ada->id}/feedback", ['feedback' => 'Lovely day']],
        ];

        foreach ($requests as [$url, $body]) {
            $this->patchJson($url, $body)->assertUnauthorized();
        }
        $member = attendanceToken(RoleEnum::MEMBER->value);
        foreach ($requests as [$url, $body]) {
            $this->withToken($member)->patchJson($url, $body)->assertForbidden();
        }
        expect($ada->fresh()->attended_at)->toBeNull()
            ->and($ada->fresh()->feedback)->toBeNull()
            ->and($child->fresh()->attended_at)->toBeNull();
    });

    it('marks an adult present at that moment, keeps the first time, and unmarks them, leaving their last update alone', function () {
        [$ada] = attendancePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi']]]);
        $updatedAt = $ada->fresh()->updated_at;
        $this->withToken(attendanceToken(RoleEnum::ADMIN->value));

        $response = $this->patchJson(attendanceUrl($ada), ['present' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Marked Ada Obi present.')
            ->assertJsonPath('data.registration.id', $ada->id)
            ->assertJsonPath('data.registration.children.0.full_name', 'Tobi Obi')
            ->assertJsonPath('data.registration.children.0.attended_at', null);
        expect(Carbon::parse($response->json('data.registration.attended_at'))->equalTo(now()))->toBeTrue()
            ->and($ada->fresh()->attended_at->equalTo(now()))->toBeTrue()
            ->and($ada->children()->sole()->attended_at)->toBeNull();

        // Marked again later: the time they arrived stays.
        $arrived = now()->toImmutable();
        $this->travel(15)->minutes();
        $this->patchJson(attendanceUrl($ada), ['present' => true])->assertOk();
        expect($ada->fresh()->attended_at->equalTo($arrived))->toBeTrue();

        $this->patchJson(attendanceUrl($ada), ['present' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Ada Obi is no longer marked present.')
            ->assertJsonPath('data.registration.attended_at', null);
        expect($ada->fresh()->attended_at)->toBeNull()
            ->and($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('marks the whole family with with_children, and unmarks them the same way', function (array $children, string $marked, string $unmarked) {
        [$ada] = attendancePeople([['name' => 'Ada Obi', 'children' => $children]]);
        $this->withToken(attendanceToken(RoleEnum::ADMIN->value));

        $this->patchJson(attendanceUrl($ada), ['present' => true, 'with_children' => true])
            ->assertOk()
            ->assertJsonPath('message', $marked);
        expect($ada->fresh()->attended_at)->not->toBeNull()
            ->and($ada->children()->whereNull('attended_at')->count())->toBe(0);

        $this->patchJson(attendanceUrl($ada), ['present' => false, 'with_children' => true])
            ->assertOk()
            ->assertJsonPath('message', $unmarked);
        expect($ada->fresh()->attended_at)->toBeNull()
            ->and($ada->children()->whereNotNull('attended_at')->count())->toBe(0);
    })->with([
        'no children'  => [[], 'Marked Ada Obi present.', 'Ada Obi is no longer marked present.'],
        'one child'    => [['Tobi Obi'], 'Marked Ada Obi and their child present.', 'Ada Obi and their child are no longer marked present.'],
        'two children' => [['Tobi Obi', 'Kemi Obi'], 'Marked Ada Obi and their 2 children present.', 'Ada Obi and their 2 children are no longer marked present.'],
    ]);

    it('marks one child, leaving the parent and the other children alone', function () {
        [$ada] = attendancePeople([['name' => 'Ada Obi', 'children' => ['Tobi Obi', 'Kemi Obi']]]);
        [$tobi, $kemi] = $ada->children()->get()->all();
        $this->withToken(attendanceToken(RoleEnum::ADMIN->value));

        $this->patchJson(attendanceUrl($ada, $tobi), ['present' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Marked Tobi Obi present.')
            ->assertJsonPath('data.registration.id', $ada->id)
            ->assertJsonPath('data.registration.attended_at', null)
            ->assertJsonPath('data.registration.children.1.attended_at', null);
        expect($tobi->fresh()->attended_at->equalTo(now()))->toBeTrue()
            ->and($kemi->fresh()->attended_at)->toBeNull()
            ->and($ada->fresh()->attended_at)->toBeNull();

        $this->patchJson(attendanceUrl($ada, $tobi), ['present' => false])
            ->assertOk()
            ->assertJsonPath('message', 'Tobi Obi is no longer marked present.');
        expect($tobi->fresh()->attended_at)->toBeNull();
    });

    it('says when the registration or child has gone', function () {
        [$ada, $bola] = attendancePeople([['name' => 'Ada Obi'], ['name' => 'Bola Ade', 'children' => ['Tobi Ade']]]);
        $bolasChild = $bola->children()->sole();
        $ada->delete();
        $this->withToken(attendanceToken(RoleEnum::ADMIN->value));

        $this->patchJson(attendanceUrl($ada), ['present' => true])
            ->assertNotFound()->assertJsonPath('message', HangoutAttendanceController::REGISTRATION_GONE);
        $this->patchJson("/api/admin/hangout/registrations/{$ada->id}/feedback", ['feedback' => 'Hi'])
            ->assertNotFound()->assertJsonPath('message', HangoutAttendanceController::REGISTRATION_GONE);
        // A child is only found on their own registration.
        $this->patchJson("/api/admin/hangout/registrations/{$ada->id}/children/{$bolasChild->id}/attendance", ['present' => true])
            ->assertNotFound()->assertJsonPath('message', HangoutAttendanceController::CHILD_GONE);
        $this->patchJson("/api/admin/hangout/registrations/{$bola->id}/children/999999/attendance", ['present' => true])
            ->assertNotFound()->assertJsonPath('message', HangoutAttendanceController::CHILD_GONE);
        expect($bolasChild->fresh()->attended_at)->toBeNull();
    });

    it('needs to be told present or not', function (array $body) {
        [$ada] = attendancePeople([[]]);

        $this->withToken(attendanceToken(RoleEnum::ADMIN->value))
            ->patchJson(attendanceUrl($ada), $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(array_key_first($body) === 'with_children' ? 'with_children' : 'present');
        expect($ada->fresh()->attended_at)->toBeNull();
    })->with([
        'nothing'           => [[]],
        'not yes or no'     => [['present' => 'maybe']],
        'odd with_children' => [['with_children' => 'maybe', 'present' => true]],
    ]);
});

describe('feedback', function () {
    it('saves an adult’s feedback, trimmed, and clears it when empty, leaving their last update alone', function () {
        [$ada] = attendancePeople([['name' => 'Ada Obi']]);
        $updatedAt = $ada->fresh()->updated_at;
        $url = "/api/admin/hangout/registrations/{$ada->id}/feedback";
        $this->withToken(attendanceToken(RoleEnum::ADMIN->value));

        $this->patchJson($url, ['feedback' => "  Loved the paintball!\nMore abula next time.  "])
            ->assertOk()
            ->assertJsonPath('message', 'Saved Ada Obi’s feedback.')
            ->assertJsonPath('data.registration.feedback', "Loved the paintball!\nMore abula next time.");
        expect($ada->fresh()->feedback)->toBe("Loved the paintball!\nMore abula next time.");

        foreach (['   ', null] as $empty) {
            $this->patchJson($url, ['feedback' => $empty])
                ->assertOk()
                ->assertJsonPath('message', 'Cleared Ada Obi’s feedback.')
                ->assertJsonPath('data.registration.feedback', null);
            expect($ada->fresh()->feedback)->toBeNull();
        }
        expect($ada->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
    });

    it('takes at most 2,000 characters, and must be sent', function () {
        [$ada] = attendancePeople([[]]);
        $url = "/api/admin/hangout/registrations/{$ada->id}/feedback";
        $this->withToken(attendanceToken(RoleEnum::ADMIN->value));

        $this->patchJson($url, ['feedback' => str_repeat('é', 2000)])->assertOk();
        $this->patchJson($url, ['feedback' => str_repeat('a', 2001)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.feedback.0', 'Feedback can be at most 2,000 characters.');
        $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('feedback');
        expect($ada->fresh()->feedback)->toBe(str_repeat('é', 2000));
    });
});

describe('in the admin list and downloads', function () {
    it('lists who came and their feedback, counts them, filters by attendance and sorts by arrival', function () {
        attendanceDay($this);
        $names = fn(string $query) => array_column($this->getJson("/api/admin/hangout/registrations?{$query}")->assertOk()->json('data.registrations'), 'full_name');

        $this->getJson('/api/admin/hangout/registrations?search=Ada')
            ->assertOk()
            ->assertJsonPath('data.registrations.0.feedback', 'Loved it')
            ->assertJsonPath('data.registrations.0.children.1.attended_at', null)
            ->assertJsonPath('data.summary.attendance', ['adults' => 2, 'children' => 1, 'people' => 3, 'feedback' => 1]);
        expect($this->getJson('/api/admin/hangout/registrations?search=Ada')->json('data.registrations.0.children.0.attended_at'))->not->toBeNull();

        expect($names('attendance=present&sort=full_name&direction=asc'))->toBe(['Ada Obi', 'Bola Ade'])
            ->and($names('attendance=absent'))->toBe(['Chidi Okafor'])
            // Those not marked present go last whichever way.
            ->and($names('sort=attended_at&direction=asc'))->toBe(['Ada Obi', 'Bola Ade', 'Chidi Okafor'])
            ->and($names('sort=attended_at&direction=desc'))->toBe(['Bola Ade', 'Ada Obi', 'Chidi Okafor']);
        $this->getJson('/api/admin/hangout/registrations?attendance=maybe')->assertUnprocessable()->assertJsonValidationErrors('attendance');
    });

    it('exports attendance and feedback in the CSV and the Excel workbook', function () {
        attendanceDay($this);

        $csv = $this->get('/api/admin/hangout/registrations/export/csv?sort=full_name&direction=asc')->assertOk()->getContent();
        $lines = explode("\n", trim($csv));
        expect($lines[0])->toContain(',last_updated,attended,attended_at,children_attended,feedback,')
            ->and($lines[1])->toStartWith('"Ada Obi",')->toContain(',Yes,"2026-11-28 09:30",1,"Loved it",')
            ->and($lines[2])->toStartWith('"Bola Ade",')->toContain(',Yes,"2026-11-28 09:45",0,,')
            ->and($lines[3])->toStartWith('"Chidi Okafor",')->toContain(',No,,0,,');

        // The workbook is stored uncompressed, so its text can be read straight from the bytes.
        $bytes = $this->get('/api/admin/hangout/registrations/export')->assertOk()->getContent();
        expect($bytes)->toContain('>attended<')->toContain('>children_attended<')->toContain('>feedback<')->toContain('>Loved it<')
            ->toContain('>Marked present<')
            ->toContain('>3 of 5 people. Feedback from 1 adult.<');
    });

    it('never shows attendance or feedback on a member’s own registration', function () {
        attendanceDay($this);
        attendanceGuest($this);

        $response = $this->postJson('/api/hangout/registrations/lookup', ['email' => 'ada@example.com'])->assertOk();
        expect($response->json('data.registrations.0'))->not->toHaveKey('feedback')->not->toHaveKey('attended_at')
            ->and($response->json('data.registrations.0.children.0'))->not->toHaveKey('attended_at')
            ->and($response->getContent())->not->toContain('Loved it');
    });

    it('keeps everyone’s attendance and feedback when a member updates their registration', function () {
        [$ada] = attendancePeople([['name' => 'Ada Obi', 'email' => 'ada@example.com', 'phone' => '08012345678', 'children' => ['Tobi Obi', 'Kemi Obi']]]);
        $this->withToken(attendanceToken(RoleEnum::ADMIN->value));
        $this->patchJson(attendanceUrl($ada), ['present' => true, 'with_children' => true])->assertOk();
        $this->patchJson("/api/admin/hangout/registrations/{$ada->id}/feedback", ['feedback' => 'Loved it'])->assertOk();
        $arrived = now()->toImmutable();
        attendanceGuest($this);
        $this->travel(5)->minutes();

        // Before the start, so updates are still open. The children come back in another order, with one more.
        $child = fn(string $name) => ['full_name' => $name, 'gender' => 'Male', 'game' => 'Football', 'menu' => 'Rice and Chicken'];
        $this->postJson('/api/hangout/registrations', [
            'full_name' => 'Ada Obi', 'gender' => 'Female', 'email' => 'ada@example.com', 'phone_number' => '08012345678',
            'game' => 'Bowling', 'menu' => 'Abula and Beef',
            'children' => [$child('Kemi Obi'), $child('Dayo Obi'), $child('tobi  obi')],
        ])->assertOk();

        $ada->refresh();
        $attended = $ada->children()->pluck('attended_at', 'full_name');
        expect($ada->game)->toBe('Bowling')
            ->and($ada->attended_at->equalTo($arrived))->toBeTrue()
            ->and($ada->feedback)->toBe('Loved it')
            ->and($attended['Kemi Obi']?->equalTo($arrived))->toBeTrue()
            ->and($attended['tobi  obi']?->equalTo($arrived))->toBeTrue()
            ->and($attended['Dayo Obi'])->toBeNull();
    });
});
