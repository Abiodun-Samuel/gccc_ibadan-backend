<?php

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// No email ever leaves a test: every request to the mail service is faked, and
// it fails for any address listed in $this->failFor.
beforeEach(function () {
    config([
        'services.zeptomail.base_url'     => 'https://mail.test/v1.1/email/template',
        'services.zeptomail.api_key'      => 'test-key',
        'services.zeptomail.from_address' => 'hello@gccc.test',
    ]);
    $this->failFor = [];
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $to = array_column(array_column($request->data()['to'] ?? [], 'email_address'), 'address');

        return array_intersect($to, $this->failFor)
            ? Http::response(['error' => ['details' => [['message' => 'Mailbox unavailable']]]], 400)
            : Http::response(['data' => [['code' => 'EM_104', 'message' => 'OK']], 'message' => 'OK'], 200);
    });
});

function mailAdminToken(): string
{
    $admin = User::forceCreate([
        'first_name' => 'Test', 'last_name' => 'Admin', 'email' => 'admin@gccc.test',
        'phone_number' => '08000000000', 'password' => Hash::make('password'),
    ]);
    $admin->assignRole(Spatie\Permission\Models\Role::findOrCreate(RoleEnum::ADMIN->value, 'web'));

    return $admin->createToken('test')->plainTextToken;
}

/** Each email sent: who it's to (addresses), plus the whole request body. */
function mailSent(): array
{
    return Http::recorded()->map(fn(array $pair) => [
        'to'   => array_column(array_column($pair[0]->data()['to'] ?? [], 'email_address'), 'address'),
        'body' => $pair[0]->data(),
    ])->values()->all();
}

describe('bulk mail', function () {
    it('sends each person their own email, with only their address in To', function () {
        $emails = array_map(fn(int $i) => "person{$i}@example.com", range(1, 60));

        $this->withToken(mailAdminToken())
            ->postJson('/api/admin/mail/bulk', ['emails' => $emails, 'template_id' => 'tpl', 'use_merge_info' => false])
            ->assertOk()
            ->assertJsonPath('data.emails_sent', 60)
            ->assertJsonPath('data.emails_failed', 0);

        $sent = mailSent();
        expect($sent)->toHaveCount(60)
            ->and(array_merge(...array_column($sent, 'to')))->toEqualCanonicalizing($emails);
        foreach ($sent as $email) {
            expect($email['to'])->toHaveCount(1)
                ->and($email['body'])->not->toHaveKey('cc')
                ->and($email['body'])->not->toHaveKey('bcc')
                ->and($email['body'])->not->toHaveKey('merge_info')
                ->and($email['body']['mail_template_key'])->toBe('tpl');
        }
    });

    it('with merge info, gives each person their own name', function () {
        $ids = collect(['Ada Obi', 'Bola Ade'])->map(fn(string $name, int $i) => User::forceCreate([
            'first_name' => explode(' ', $name)[0], 'last_name' => explode(' ', $name)[1], 'email' => "member{$i}@example.com",
            'phone_number' => "0809000000{$i}", 'password' => Hash::make('password'),
        ])->id)->all();

        $this->withToken(mailAdminToken())
            ->postJson('/api/admin/mail/bulk', ['user_ids' => $ids, 'template_id' => 'tpl', 'use_merge_info' => true])
            ->assertOk();

        $names = collect(mailSent())->mapWithKeys(fn(array $email) => [$email['to'][0] => $email['body']['merge_info']['name']])->all();
        expect($names)->toEqual(['member0@example.com' => 'Ada Obi', 'member1@example.com' => 'Bola Ade']);
    });

    it('says exactly who it couldn’t send to, and still sends to everyone else', function () {
        $this->failFor = ['b@example.com'];

        $this->withToken(mailAdminToken())
            ->postJson('/api/admin/mail/bulk', ['emails' => ['a@example.com', 'b@example.com', 'c@example.com'], 'template_id' => 'tpl'])
            ->assertStatus(207)
            ->assertJsonPath('data.emails_sent', 2)
            ->assertJsonPath('data.emails_failed', 1)
            ->assertJsonPath('data.failures.0.emails', ['b@example.com'])
            ->assertJsonPath('data.failures.0.error', 'Mailbox unavailable')
            ->assertJsonPath('message', 'Sent 2 out of 3 emails (66.7% success rate). 1 email(s) failed to send.');
        expect(mailSent())->toHaveCount(3);
    });

    it('counts every email as failed when none can be sent', function () {
        $this->failFor = ['a@example.com', 'b@example.com'];

        $this->withToken(mailAdminToken())
            ->postJson('/api/admin/mail/bulk', ['emails' => ['a@example.com', 'b@example.com'], 'template_id' => 'tpl'])
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.emails_sent', 0)
            ->assertJsonPath('data.emails_failed', 2);
    });

    it('gives a long send time to finish, but only ever raises the time limit', function () {
        $before = (int) ini_get('max_execution_time');
        $token = mailAdminToken();
        $send = fn() => $this->withToken($token)
            ->postJson('/api/admin/mail/bulk', ['emails' => ['a@example.com'], 'template_id' => 'tpl'])
            ->assertOk();

        try {
            // A web request's usual 30 seconds becomes 5 minutes.
            set_time_limit(30);
            $send();
            expect(ini_get('max_execution_time'))->toBe('300');

            // No limit (as on the command line) stays no limit.
            set_time_limit(0);
            $send();
            expect(ini_get('max_execution_time'))->toBe('0');
        } finally {
            set_time_limit($before);
        }
    });

    it('still copies anyone cc’d or bcc’d on each email', function () {
        $this->withToken(mailAdminToken())
            ->postJson('/api/admin/mail/bulk', [
                'emails' => ['a@example.com', 'b@example.com'], 'template_id' => 'tpl',
                'bcc_recipients' => [['email' => 'records@gccc.test']],
            ])
            ->assertOk();

        foreach (mailSent() as $email) {
            expect($email['to'])->toHaveCount(1)
                ->and(array_column(array_column($email['body']['bcc'], 'email_address'), 'address'))->toBe(['records@gccc.test']);
        }
    });
});

describe('leader notifications', function () {
    $leaders = [['name' => 'Leader One', 'email' => 'one@example.com'], ['name' => 'Leader Two', 'email' => 'two@example.com']];

    it('emails each leader on their own', function (string $method) use ($leaders) {
        app(MailService::class)->{$method}($leaders);

        $sent = mailSent();
        expect($sent)->toHaveCount(2)
            ->and(array_column($sent, 'to'))->toEqualCanonicalizing([['one@example.com'], ['two@example.com']]);
    })->with(['sendNewMembersAssignedMail', 'sendAbsentMemberAssignmentEmail']);

    it('still fails when a leader can’t be emailed, so the assignment is rolled back as before', function (string $method) use ($leaders) {
        $this->failFor = ['two@example.com'];

        expect(fn() => app(MailService::class)->{$method}($leaders))
            ->toThrow(Exception::class, 'Couldn’t email 1 of 2 people: Mailbox unavailable');
    })->with(['sendNewMembersAssignedMail', 'sendAbsentMemberAssignmentEmail']);
});
