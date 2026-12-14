<?php

use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Notifications\Auth\VerifyEmailNotification;
use App\Shared\Services\SealedRoleGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => SealedRoleGuard::GUEST], ['description' => 'Guest role']);
    $this->payload = [
        'full_name' => 'New User',
        'email' => 'new@supplysense.com',
        'password' => 'Passw0rd!x9-long-test',
        'password_confirmation' => 'Passw0rd!x9-long-test',
    ];
});

test('signup creates an unverified guest and sends the verification email', function () {
    Notification::fake();

    $this->postJson('/api/register', $this->payload)
        ->assertCreated()
        ->assertJsonPath('email', 'new@supplysense.com')
        ->assertJsonPath('role.name', SealedRoleGuard::GUEST)
        ->assertJsonPath('verification_email_sent', true);

    $user = User::where('email', 'new@supplysense.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmailNotification::class);
});

test('signup still succeeds when the mail server is down', function () {
    // Nothing listens on port 1, so the SMTP connection is refused.
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => '127.0.0.1',
        'mail.mailers.smtp.port' => 1,
    ]);

    $this->postJson('/api/register', $this->payload)
        ->assertCreated()
        ->assertJsonPath('email', 'new@supplysense.com')
        ->assertJsonPath('verification_email_sent', false);

    $this->assertDatabaseHas('users', ['email' => 'new@supplysense.com', 'email_verified_at' => null]);
});
