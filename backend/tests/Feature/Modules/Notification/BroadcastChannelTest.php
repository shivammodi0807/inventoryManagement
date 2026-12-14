<?php

use App\Models\Auth\Role;
use App\Models\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;

uses(RefreshDatabase::class);

/** The authorization callback registered in routes/channels.php for user notification channels. */
function userChannelCallback(): Closure
{
    return Broadcast::driver()->getChannels()->get('App.Models.Auth.User.{id}');
}

test('a user may subscribe to their own notification channel', function () {
    $user = User::factory()->create(['role_id' => Role::factory()->create()->id]);

    expect(userChannelCallback()($user, (string) $user->id))->toBeTrue();
});

test("a user may not subscribe to another user's notification channel", function () {
    $role = Role::factory()->admin()->create();
    $user = User::factory()->create(['role_id' => $role->id]);
    $other = User::factory()->create(['role_id' => $role->id]);

    expect(userChannelCallback()($user, (string) $other->id))->toBeFalse();
});
