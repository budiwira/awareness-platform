<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

test('reset password link screen can be rendered', function () {
    $response = $this->get('/forgot-password');

    $response->assertStatus(200);
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);

    $context = (array) DB::selectOne("SELECT current_setting('app.auth_email', true) AS auth_email");
    expect($context)->toBe(['auth_email' => '']);
});

test('unknown reset email preserves the existing response without leaking another account', function () {
    Notification::fake();

    $other = User::factory()->create();
    $passwordHash = $other->password;

    $this->post('/forgot-password', ['email' => 'unknown@example.test'])
        ->assertSessionHasErrors('email');

    Notification::assertNothingSent();
    expect((array) DB::selectOne("SELECT current_setting('app.auth_email', true) AS auth_email"))
        ->toBe(['auth_email' => ''])
        ->and($other->fresh()->password)->toBe($passwordHash);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get('/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });

    expect((array) DB::selectOne("SELECT current_setting('app.auth_email', true) AS auth_email"))
        ->toBe(['auth_email' => '']);
});
