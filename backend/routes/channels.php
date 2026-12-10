<?php

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;

Broadcast::channel('App.Models.Auth.User.{id}', function ($user, $id) {
    Log::info('Channel Auth Check', ['user_id' => $user->id, 'requested_id' => $id]);

    return true;
});
