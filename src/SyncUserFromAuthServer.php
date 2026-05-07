<?php

namespace BrassagemForte\AuthClient;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Illuminate\Http\Request;

class SyncUserFromAuthServer
{
    public function __construct(private readonly Client $http) {}

    public function handle(Request $request, Closure $next, int|string $ttlMinutes = 60): mixed
    {
        $ttlMinutes = (int) $ttlMinutes;

        if ($request->user() !== null
            && ($token = BfAuthToken::get()) !== null
            && BfAuthToken::needsSync($ttlMinutes)) {
            $this->sync($request->user(), $token);
        }

        return $next($request);
    }

    private function sync(mixed $user, string $token): void
    {
        try {
            $baseUrl  = rtrim(config('services.brassagem_forte.base_url', 'https://auth.brassagemforte.com.br'), '/');
            $response = $this->http->get($baseUrl . '/api/userinfo', [
                RequestOptions::HEADERS => [
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ],
                RequestOptions::TIMEOUT => 5,
            ]);

            if ($response->getStatusCode() === 200) {
                $data = json_decode($response->getBody()->getContents(), true);
                $user->forceFill($this->mapFields($data))->save();
                BfAuthToken::markSynced();
            }
        } catch (\Throwable) {
            // fail silently — auth server unreachable must not break the client app
        }
    }

    private function mapFields(array $data): array
    {
        $known = ['name', 'display_name', 'phone', 'country', 'state', 'city',
                  'postal_code', 'bjcp_id', 'bjcp_rank', 'homebrew_club', 'avatar_url'];

        $fields = [];
        foreach ($known as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = $data[$key];
            }
        }
        return $fields;
    }
}
