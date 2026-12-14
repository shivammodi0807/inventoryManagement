<?php

use Illuminate\Support\Facades\Broadcast;

// Each user's private notification channel: only that user may subscribe.
Broadcast::channel('App.Models.Auth.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
