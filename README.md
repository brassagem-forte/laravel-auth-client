# Brassagem Forte Laravel Auth Client

Socialite provider + middleware de sincronização de perfil para integrar apps Laravel ao [Brassagem Forte Auth](https://auth.brassagemforte.com.br) (SSO centralizado via OAuth 2.0).

## Instalação

```bash
composer require brassagem-forte/laravel-auth-client
```

O service provider é registrado automaticamente via Laravel package discovery.

---

## Endpoints do auth server

| Endpoint | Descrição |
|----------|-----------|
| `GET /oauth/authorize` | Inicia o fluxo OAuth — redireciona o usuário para login/consentimento |
| `POST /oauth/token` | Troca o code por access token (usado internamente pelo Socialite) |
| `GET /api/userinfo` | Retorna o perfil do usuário autenticado (requer `Authorization: Bearer <token>`) |
| `POST /oauth/token/refresh` | Renova o access token com um refresh token |

Em produção, a base URL é `https://auth.brassagemforte.com.br`. Todos os endpoints acima são relativos a ela.

---

## Configuração

### 1. Registrar o app no auth server

No servidor de autenticação, rode:

```bash
php artisan auth:register-client "Nome do App" "https://seuapp.com/auth/callback"
```

O comando imprime o `Client ID` e o `Client Secret`. Guarde-os — o secret **não é recuperável** depois.

### 2. Variáveis de ambiente (`.env`)

```env
BF_AUTH_URL=https://auth.brassagemforte.com.br
BF_AUTH_CLIENT_ID=sua-client-id
BF_AUTH_CLIENT_SECRET=seu-client-secret
BF_AUTH_REDIRECT_URI=https://seuapp.com/auth/callback
```

Para desenvolvimento local:

```env
BF_AUTH_URL=http://localhost
BF_AUTH_REDIRECT_URI=http://localhost:8080/auth/callback
```

### 3. `config/services.php`

```php
'brassagem_forte' => [
    'base_url'      => env('BF_AUTH_URL', 'https://auth.brassagemforte.com.br'),
    'client_id'     => env('BF_AUTH_CLIENT_ID'),
    'client_secret' => env('BF_AUTH_CLIENT_SECRET'),
    'redirect'      => env('BF_AUTH_REDIRECT_URI'),
],
```

---

## Fluxo de login

### 4. Migration

Adicione as colunas de provider na tabela `users`:

```bash
php artisan make:migration add_provider_to_users_table
```

```php
public function up(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->string('provider')->nullable()->after('password');
        $table->string('provider_id')->nullable()->after('provider');
        $table->unique(['provider', 'provider_id']);
    });
}
```

```bash
php artisan migrate
```

### 5. Controller de callback

```bash
php artisan make:controller Auth/BrassagemForteController
```

```php
<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use BrassagemForte\AuthClient\BfAuthToken;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;

class BrassagemForteController extends Controller
{
    public function redirect()
    {
        return Socialite::driver('brassagem_forte')->redirect();
    }

    public function callback()
    {
        $socialUser = Socialite::driver('brassagem_forte')->user();

        // Busca por provider_id, depois por email (migração lazy de usuários existentes)
        $user = User::where('provider', 'brassagem_forte')
                    ->where('provider_id', $socialUser->getId())
                    ->first()
                 ?? User::where('email', $socialUser->getEmail())->first();

        if ($user) {
            $user->update([
                'provider'    => 'brassagem_forte',
                'provider_id' => $socialUser->getId(),
                'name'        => $socialUser->getName(),
            ]);
        } else {
            $user = User::create([
                'provider'    => 'brassagem_forte',
                'provider_id' => $socialUser->getId(),
                'name'        => $socialUser->getName(),
                'email'       => $socialUser->getEmail(),
                'password'    => null,
            ]);
        }

        Auth::login($user, remember: true);

        // Guarda o token na sessão para o middleware de sincronização usar
        BfAuthToken::store($socialUser->token);

        return redirect()->intended('/dashboard');
    }
}
```

> **`BfAuthToken::store()`** salva o access token na sessão com a chave `bf_auth_token`. Isso é necessário para o middleware de sincronização de perfil funcionar.

### 6. Rotas (`routes/web.php`)

```php
use App\Http\Controllers\Auth\BrassagemForteController;

Route::get('/auth/redirect', [BrassagemForteController::class, 'redirect'])->name('auth.brassagem_forte');
Route::get('/auth/callback', [BrassagemForteController::class, 'callback']);
```

### 7. Botão de login (Blade)

```blade
<a href="{{ route('auth.brassagem_forte') }}">
    Entrar com Brassagem Forte
</a>
```

---

## Dados do usuário no callback

Após o callback, `$socialUser` expõe:

| Método | Campo no auth server | Descrição |
|--------|----------------------|-----------|
| `getId()` | `id` | UUID do usuário |
| `getName()` | `name` | Nome completo |
| `getNickname()` | `display_name` | Handle público único |
| `getEmail()` | `email` | E-mail verificado |
| `getAvatar()` | `avatar_url` | URL do avatar |
| `$socialUser->token` | — | Access token OAuth (use com `BfAuthToken::store()`) |
| `$socialUser->user['phone']` | `phone` | Telefone |
| `$socialUser->user['country']` | `country` | País |
| `$socialUser->user['state']` | `state` | Estado (sigla, ex: `PR`) |
| `$socialUser->user['city']` | `city` | Cidade |
| `$socialUser->user['postal_code']` | `postal_code` | CEP |
| `$socialUser->user['locale']` | `locale` | Idioma (`pt_BR`) |
| `$socialUser->user['bjcp_id']` | `bjcp_id` | ID BJCP (opcional) |
| `$socialUser->user['bjcp_rank']` | `bjcp_rank` | Rank BJCP (opcional) |
| `$socialUser->user['homebrew_club']` | `homebrew_club` | Clube de homebrewing (opcional) |

---

## Middleware de sincronização de perfil

O middleware `bf-auth.sync` mantém o perfil local do usuário sincronizado com o auth server. A cada intervalo configurável (TTL), ele chama `GET /api/userinfo` em background e atualiza os campos locais com `forceFill()`.

### Comportamento

- Só executa se o usuário estiver autenticado e o token estiver na sessão
- Respeita um TTL (padrão: 60 minutos) — não chama o auth server a cada request
- Falha silenciosamente: timeout, erro de rede ou resposta não-200 não quebram o request
- Timeout HTTP de 5 segundos

### Registrar no grupo de rotas

```php
// routes/web.php

Route::middleware(['auth', 'bf-auth.sync'])->group(function () {
    Route::get('/dashboard', DashboardController::class);
    // demais rotas autenticadas...
});
```

Com TTL personalizado (em minutos):

```php
Route::middleware(['auth', 'bf-auth.sync:120'])->group(function () {
    // sincroniza a cada 2 horas
});
```

### Campos sincronizados automaticamente

O middleware atualiza os seguintes campos do model `User` local a cada sincronização:

| Campo | Tipo | Descrição |
|-------|------|-----------|
| `name` | `string` | Nome completo |
| `display_name` | `string` | Handle público |
| `phone` | `string\|null` | Telefone |
| `country` | `string\|null` | País |
| `state` | `string\|null` | Estado |
| `city` | `string\|null` | Cidade |
| `postal_code` | `string\|null` | CEP |
| `bjcp_id` | `string\|null` | ID BJCP |
| `bjcp_rank` | `string\|null` | Rank BJCP |
| `homebrew_club` | `string\|null` | Clube de homebrewing |
| `avatar_url` | `string\|null` | URL do avatar |

Adicione esses campos no `$fillable` (ou remova do `$guarded`) do seu model `User` para que `forceFill()` funcione.

### Chaves de sessão usadas

| Chave | Descrição |
|-------|-----------|
| `bf_auth_token` | Access token OAuth armazenado no callback |
| `bf_auth_synced_at` | Timestamp Unix da última sincronização bem-sucedida |

### `BfAuthToken` — helper de sessão

```php
use BrassagemForte\AuthClient\BfAuthToken;

BfAuthToken::store($token);          // salva o token na sessão
BfAuthToken::get();                  // recupera o token (ou null)
BfAuthToken::needsSync(60);          // true se TTL de 60min expirou
BfAuthToken::markSynced();           // registra timestamp da sincronização
BfAuthToken::forget();               // limpa token e timestamp (use no logout)
```

No logout, limpe os dados da sessão:

```php
public function logout(Request $request)
{
    BfAuthToken::forget();
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();
    return redirect('/');
}
```

---

## Estratégia de migração de usuários existentes

Apps que já possuem usuários cadastrados **não precisam forçar re-cadastro**. O callback implementa migração lazy:

1. Busca por `provider_id` → já migrado, segue normalmente
2. Não encontrou → busca por `email` → primeira vez via SSO, linka a conta existente
3. Não encontrou por email → cria usuário novo

O usuário não percebe nada. Dados de negócio do app (scores, histórico, etc.) são preservados.

---

## Testes

```bash
composer test
```
