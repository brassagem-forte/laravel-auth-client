<?php

namespace BrassagemForte\AuthClient\Tests;

use BrassagemForte\AuthClient\BfAuthToken;
use BrassagemForte\AuthClient\BrassagemForteAuthServiceProvider;
use BrassagemForte\AuthClient\SyncUserFromAuthServer;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Orchestra\Testbench\TestCase;
use Orchestra\Testbench\Concerns\WithWorkbench;

class SyncUserFromAuthServerTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            \Laravel\Socialite\SocialiteServiceProvider::class,
            BrassagemForteAuthServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('auth.defaults.guard', 'web');
        $app['config']->set('auth.guards.web', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.providers.users', ['driver' => 'eloquent', 'model' => TestUser::class]);
        $app['config']->set('services.brassagem_forte.base_url', 'https://auth.example.com');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('display_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('bjcp_id')->nullable();
            $table->string('bjcp_rank')->nullable();
            $table->timestamps();
        });
    }

    protected function defineRoutes($router): void
    {
        $router->get('/login', fn() => response('login page'))->name('login');

        $router->middleware(['web', 'auth', 'bf-auth.sync'])
               ->get('/test-sync', fn() => response('ok'));

        $router->middleware(['web', 'auth', 'bf-auth.sync:120'])
               ->get('/test-sync-120', fn() => response('ok'));
    }

    private function userinfPayload(array $overrides = []): array
    {
        return array_merge([
            'name'         => 'Updated Name',
            'display_name' => 'updatedname',
            'bjcp_id'      => 'E999',
        ], $overrides);
    }

    private function bindMockHttp(array $responses): void
    {
        $mock    = new MockHandler($responses);
        $handler = HandlerStack::create($mock);
        $http    = new Client(['handler' => $handler]);
        $this->app->bind(SyncUserFromAuthServer::class, fn() => new SyncUserFromAuthServer($http));
    }

    // -------------------------------------------------------------------------

    public function test_syncs_user_when_no_previous_sync(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'a@example.com']);

        $this->bindMockHttp([new Response(200, [], json_encode($this->userinfPayload()))]);

        $this->actingAs($user)
             ->withSession([BfAuthToken::SESSION_TOKEN => 'tok'])
             ->get('/test-sync')
             ->assertOk();

        $this->assertEquals('Updated Name', $user->fresh()->name);
        $this->assertEquals('E999', $user->fresh()->bjcp_id);
    }

    public function test_syncs_user_when_ttl_exceeded(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'b@example.com']);

        $this->bindMockHttp([new Response(200, [], json_encode($this->userinfPayload()))]);

        $this->actingAs($user)
             ->withSession([
                 BfAuthToken::SESSION_TOKEN     => 'tok',
                 BfAuthToken::SESSION_SYNCED_AT => now()->subHours(2)->timestamp,
             ])
             ->get('/test-sync')
             ->assertOk();

        $this->assertEquals('Updated Name', $user->fresh()->name);
    }

    public function test_skips_sync_when_ttl_not_exceeded(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'c@example.com']);

        $http = Mockery::mock(Client::class);
        $http->shouldNotReceive('get');
        $this->app->bind(SyncUserFromAuthServer::class, fn() => new SyncUserFromAuthServer($http));

        $this->actingAs($user)
             ->withSession([
                 BfAuthToken::SESSION_TOKEN     => 'tok',
                 BfAuthToken::SESSION_SYNCED_AT => now()->timestamp,
             ])
             ->get('/test-sync')
             ->assertOk();

        $this->assertEquals('Old Name', $user->fresh()->name);
    }

    public function test_skips_sync_when_no_token_in_session(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'd@example.com']);

        $http = Mockery::mock(Client::class);
        $http->shouldNotReceive('get');
        $this->app->bind(SyncUserFromAuthServer::class, fn() => new SyncUserFromAuthServer($http));

        $this->actingAs($user)
             ->get('/test-sync')
             ->assertOk();

        $this->assertEquals('Old Name', $user->fresh()->name);
    }

    public function test_skips_sync_when_unauthenticated(): void
    {
        $http = Mockery::mock(Client::class);
        $http->shouldNotReceive('get');
        $this->app->bind(SyncUserFromAuthServer::class, fn() => new SyncUserFromAuthServer($http));

        // Unauthenticated — auth middleware redirects before sync middleware runs
        $this->withSession([BfAuthToken::SESSION_TOKEN => 'tok'])
             ->get('/test-sync')
             ->assertRedirect();
    }

    public function test_fails_silently_on_connection_error(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'e@example.com']);

        $this->bindMockHttp([
            new ConnectException('Connection refused', new GuzzleRequest('GET', '/')),
        ]);

        $this->actingAs($user)
             ->withSession([BfAuthToken::SESSION_TOKEN => 'tok'])
             ->get('/test-sync')
             ->assertOk();  // request completes, no exception thrown

        $this->assertEquals('Old Name', $user->fresh()->name);
    }

    public function test_fails_silently_on_non_200_response(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'f@example.com']);

        $this->bindMockHttp([new Response(401, [], '{"error":"unauthenticated"}')]);

        $this->actingAs($user)
             ->withSession([BfAuthToken::SESSION_TOKEN => 'tok'])
             ->get('/test-sync')
             ->assertOk();

        $this->assertEquals('Old Name', $user->fresh()->name);
    }

    public function test_custom_ttl_parameter_prevents_premature_sync(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'g@example.com']);

        $http = Mockery::mock(Client::class);
        $http->shouldNotReceive('get');
        $this->app->bind(SyncUserFromAuthServer::class, fn() => new SyncUserFromAuthServer($http));

        // synced 90 min ago; TTL=120 → should NOT sync
        $this->actingAs($user)
             ->withSession([
                 BfAuthToken::SESSION_TOKEN     => 'tok',
                 BfAuthToken::SESSION_SYNCED_AT => now()->subMinutes(90)->timestamp,
             ])
             ->get('/test-sync-120')
             ->assertOk();

        $this->assertEquals('Old Name', $user->fresh()->name);
    }

    public function test_marks_synced_at_after_successful_sync(): void
    {
        $user = TestUser::create(['name' => 'Old Name', 'email' => 'h@example.com']);

        $this->bindMockHttp([new Response(200, [], json_encode($this->userinfPayload()))]);

        $this->actingAs($user)
             ->withSession([BfAuthToken::SESSION_TOKEN => 'tok'])
             ->get('/test-sync')
             ->assertOk()
             ->assertSessionHas(BfAuthToken::SESSION_SYNCED_AT);
    }
}
