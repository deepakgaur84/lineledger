<?php

use App\Models\User;

/**
 * Fork: on the capture hostname a login always lands on /capture, even when the
 * session remembers some other address (README-FORK-PATCHES §30).
 */
test('login on the capture host ignores a stale intended address', function () {
    config(['capture.host' => 'exp.example.test']);
    $user = User::factory()->create();

    $this->withSession(['url.intended' => 'http://exp.example.test/some-company/accounts'])
        ->post('http://exp.example.test/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('/capture');
});

test('login on another host still honours the intended address', function () {
    config(['capture.host' => 'exp.example.test']);
    $user = User::factory()->create();

    $this->withSession(['url.intended' => 'http://localhost/some-company/accounts'])
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('http://localhost/some-company/accounts');
});
