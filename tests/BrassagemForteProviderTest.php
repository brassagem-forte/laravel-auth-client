<?php

namespace BrassagemForte\AuthClient\Tests;

use BrassagemForte\AuthClient\BrassagemForteProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;

class BrassagemForteProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [\Laravel\Socialite\SocialiteServiceProvider::class];
    }

    private function makeProvider(string $baseUrl = 'https://auth.brassagemforte.com.br'): BrassagemForteProvider
    {
        config(['services.brassagem_forte.base_url' => $baseUrl]);

        return new BrassagemForteProvider(
            Request::create('/'),
            'client-id',
            'client-secret',
            'http://myapp.test/auth/callback',
        );
    }

    public function test_auth_url_points_to_auth_server(): void
    {
        $provider = $this->makeProvider();
        $url = $provider->stateless()->redirect()->getTargetUrl();

        $this->assertStringStartsWith('https://auth.brassagemforte.com.br/oauth/authorize', $url);
        $this->assertStringContainsString('client_id=client-id', $url);
        $this->assertStringContainsString('response_type=code', $url);
        $this->assertStringContainsString('redirect_uri=', $url);
    }

    public function test_auth_url_uses_custom_base_url(): void
    {
        $provider = $this->makeProvider('https://custom-auth.example.com');
        $url = $provider->stateless()->redirect()->getTargetUrl();

        $this->assertStringStartsWith('https://custom-auth.example.com/oauth/authorize', $url);
    }

    public function test_maps_userinfo_response_to_user_object(): void
    {
        $userInfoPayload = [
            'id'            => 'uuid-123',
            'name'          => 'João Silva',
            'display_name'  => 'joaobrewer',
            'email'         => 'joao@example.com',
            'avatar_url'    => 'https://auth.example.com/storage/avatars/abc.jpg',
            'locale'        => 'pt_BR',
            'phone'         => '+55 11 99999-9999',
            'country'       => 'Brasil',
            'bjcp_id'       => 'C0123',
            'bjcp_rank'     => 'National',
            'homebrew_club' => 'Clube do Lúpulo',
        ];

        $mock    = new MockHandler([new Response(200, [], json_encode($userInfoPayload))]);
        $handler = HandlerStack::create($mock);

        $provider = $this->makeProvider();
        $provider->setHttpClient(new Client(['handler' => $handler]));

        $user = $provider->userFromToken('test-token');

        $this->assertEquals('uuid-123', $user->getId());
        $this->assertEquals('João Silva', $user->getName());
        $this->assertEquals('joaobrewer', $user->getNickname());
        $this->assertEquals('joao@example.com', $user->getEmail());
        $this->assertEquals('https://auth.example.com/storage/avatars/abc.jpg', $user->getAvatar());
        $this->assertEquals('joaobrewer', $user->user['display_name']);
        $this->assertEquals('Brasil', $user->user['country']);
        $this->assertEquals('C0123', $user->user['bjcp_id']);
    }

    public function test_maps_user_with_null_optional_fields(): void
    {
        $userInfoPayload = [
            'id'           => 'uuid-456',
            'name'         => 'Maria',
            'display_name' => 'maria',
            'email'        => 'maria@example.com',
            'avatar_url'   => null,
            'locale'       => 'pt_BR',
        ];

        $mock    = new MockHandler([new Response(200, [], json_encode($userInfoPayload))]);
        $handler = HandlerStack::create($mock);

        $provider = $this->makeProvider();
        $provider->setHttpClient(new Client(['handler' => $handler]));

        $user = $provider->userFromToken('test-token');

        $this->assertNull($user->getAvatar());
        $this->assertNull($user->user['bjcp_id'] ?? null);
    }
}
