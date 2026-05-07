<?php

namespace BrassagemForte\AuthClient;

class BfAuthToken
{
    const SESSION_TOKEN     = 'bf_auth_token';
    const SESSION_SYNCED_AT = 'bf_auth_synced_at';

    public static function store(string $token): void
    {
        session([self::SESSION_TOKEN => $token]);
    }

    public static function get(): ?string
    {
        return session(self::SESSION_TOKEN);
    }

    public static function markSynced(): void
    {
        session([self::SESSION_SYNCED_AT => now()->timestamp]);
    }

    public static function needsSync(int $ttlMinutes = 60): bool
    {
        $syncedAt = session(self::SESSION_SYNCED_AT);
        return $syncedAt === null || now()->timestamp - $syncedAt >= $ttlMinutes * 60;
    }

    public static function forget(): void
    {
        session()->forget([self::SESSION_TOKEN, self::SESSION_SYNCED_AT]);
    }
}
