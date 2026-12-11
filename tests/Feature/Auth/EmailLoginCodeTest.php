<?php

declare(strict_types=1);

use App\Enums\CodeVerification;
use App\Mail\LoginCodeMail;
use App\Models\User;
use App\Services\OneTimeCodeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

function issueLoginCode(string $email): string
{
    return app(OneTimeCodeService::class)->issue("login-code:{$email}");
}

it('queues a login code to an existing user and redirects to verify', function () {
    Mail::fake();
    User::factory()->create(['email' => 'user@example.com']);

    $this->post('/login/code', ['email' => 'user@example.com'])
        ->assertRedirect(route('login.code.verify'));

    Mail::assertQueued(LoginCodeMail::class, fn ($mail) => $mail->hasTo('user@example.com'));
    Mail::assertNothingSent();
    expect(session('login-code-email'))->toBe('user@example.com');
});

it('does not send an email for an unknown address but still redirects the same way', function () {
    Mail::fake();

    $this->post('/login/code', ['email' => 'nobody@example.com'])
        ->assertRedirect(route('login.code.verify'));

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
    expect(session('login-code-email'))->toBe('nobody@example.com');
});

it('hashes a throwaway code for an unknown address without storing it', function () {
    Mail::fake();
    Hash::spy();

    $this->post('/login/code', ['email' => 'nobody@example.com']);

    Hash::shouldHaveReceived('make')->once();
    expect(Cache::get('login-code:nobody@example.com'))->toBeNull();
});

it('limits code requests per email across different IPs', function () {
    Mail::fake();
    User::factory()->create(['email' => 'user@example.com']);

    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
            ->post('/login/code', ['email' => 'user@example.com'])
            ->assertRedirect(route('login.code.verify'));
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
        ->post('/login/code', ['email' => 'user@example.com'])
        ->assertTooManyRequests();

    Mail::assertQueued(LoginCodeMail::class, 5);
});

it('limits code verifications per email across different IPs', function () {
    User::factory()->create(['email' => 'user@example.com']);
    issueLoginCode('user@example.com');
    $this->withSession(['login-code-email' => 'user@example.com']);

    foreach (range(1, 10) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
            ->post('/login/code/verify', ['code' => '000000'])
            ->assertSessionHasErrors('code');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
        ->post('/login/code/verify', ['code' => '000000'])
        ->assertTooManyRequests();
});

it('redirects away from the verify page with no pending email', function () {
    $this->get('/login/code/verify')->assertRedirect(route('login.code.create'));
});

it('logs the user in with the correct code', function () {
    $user = User::factory()->create(['email' => 'user@example.com']);
    $code = issueLoginCode('user@example.com');
    $this->withSession(['login-code-email' => 'user@example.com']);

    $this->post('/login/code/verify', ['code' => $code])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('rejects an incorrect code and increments attempts', function () {
    User::factory()->create(['email' => 'user@example.com']);
    issueLoginCode('user@example.com');
    $this->withSession(['login-code-email' => 'user@example.com']);

    $this->post('/login/code/verify', ['code' => '000000'])
        ->assertSessionHasErrors('code');

    $this->assertGuest();
    expect(Cache::get('login-code:user@example.com:attempts'))->toBe(1);
});

it('expires the code after 5 failed attempts', function () {
    User::factory()->create(['email' => 'user@example.com']);
    $code = issueLoginCode('user@example.com');
    $this->withSession(['login-code-email' => 'user@example.com']);

    foreach (range(1, 5) as $ignored) {
        $this->post('/login/code/verify', ['code' => '000000'])
            ->assertSessionHasErrors(['code' => 'That code is incorrect.']);
    }

    $this->post('/login/code/verify', ['code' => $code])
        ->assertSessionHasErrors(['code' => 'This code has expired. Request a new one.']);

    $this->assertGuest();
    expect(Cache::get('login-code:user@example.com'))->toBeNull();
});

it('does not extend the expiry of a code on a wrong guess', function () {
    $codes = app(OneTimeCodeService::class);
    $code = $codes->issue('login-code:user@example.com');

    $this->travel(9)->minutes();
    expect($codes->verify('login-code:user@example.com', '000000'))->toBe(CodeVerification::Incorrect);

    $this->travel(2)->minutes();
    expect($codes->verify('login-code:user@example.com', $code))->toBe(CodeVerification::Expired);
});

it('rejects verification with no pending email in session', function () {
    $this->post('/login/code/verify', ['code' => '123456'])
        ->assertRedirect(route('login.code.create'));

    $this->assertGuest();
});
