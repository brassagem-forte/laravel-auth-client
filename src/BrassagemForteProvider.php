<?php

namespace BrassagemForte\AuthClient;

use GuzzleHttp\RequestOptions;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\ProviderInterface;
use Laravel\Socialite\Two\User;

class BrassagemForteProvider extends AbstractProvider implements ProviderInterface
{
    protected $scopeSeparator = ' ';

    protected $scopes = [];

    private function baseUrl(): string
    {
        return rtrim(config('services.brassagem_forte.base_url', 'https://auth.brassagemforte.com.br'), '/');
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase($this->baseUrl() . '/oauth/authorize', $state);
    }

    protected function getTokenUrl(): string
    {
        return $this->baseUrl() . '/oauth/token';
    }

    protected function getUserByToken($token): array
    {
        $response = $this->getHttpClient()->get($this->baseUrl() . '/api/userinfo', [
            RequestOptions::HEADERS => [
                'Authorization' => 'Bearer ' . $token,
                'Accept'        => 'application/json',
            ],
        ]);

        return json_decode($response->getBody()->getContents(), true);
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User())->setRaw($user)->map([
            'id'           => $user['id'],
            'name'         => $user['name'],
            'nickname'     => $user['display_name'],
            'email'        => $user['email'],
            'avatar'       => $user['avatar_url'] ?? null,

            // Extended profile (available via $socialiteUser->user[...])
            'display_name' => $user['display_name'],
            'locale'       => $user['locale'] ?? 'pt_BR',
            'phone'        => $user['phone'] ?? null,
            'country'      => $user['country'] ?? null,
            'state'        => $user['state'] ?? null,
            'city'         => $user['city'] ?? null,
            'bjcp_id'      => $user['bjcp_id'] ?? null,
            'bjcp_rank'    => $user['bjcp_rank'] ?? null,
            'homebrew_club' => $user['homebrew_club'] ?? null,
        ]);
    }
}
