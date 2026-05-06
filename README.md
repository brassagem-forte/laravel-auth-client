# Brassagem Forte Laravel Auth Client

Socialite provider para integrar apps Laravel ao Brassagem Forte Auth (SSO centralizado).

## Instalação

```bash
composer require brassagem-forte/laravel-auth-client
composer require laravel/socialite
```

## Configuração

### 1. Registrar o app cliente no auth server

Acesse `https://auth.brassagemforte.com.br` e crie um cliente OAuth com:
- **Grant type:** Authorization Code
- **Redirect URI:** `https://seuapp.com/auth/callback`

Guarde o `client_id` e `client_secret` gerados.

### 2. Variáveis de ambiente (`.env`)

```env
BF_AUTH_URL=https://auth.brassagemforte.com.br
BF_AUTH_CLIENT_ID=sua-client-id
BF_AUTH_CLIENT_SECRET=seu-client-secret
BF_AUTH_REDIRECT_URI=https://seuapp.com/auth/callback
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

### 4. Migration — adicionar `provider_id` na tabela `users`

```bash
php artisan make:migration add_provider_id_to_users_table
```

```php
public function up(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->string('provider')->nullable()->after('password');
        $table->string('provider_id')->nullable()->after('provider');
        $table->unique(['provider', 'provider_id']);
        $table->nullableTimestamps();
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

        // Busca por provider_id primeiro, depois por email (migração lazy de usuários existentes)
        $user = User::where('provider', 'brassagem_forte')
                    ->where('provider_id', $socialUser->getId())
                    ->first();

        if (! $user) {
            $user = User::where('email', $socialUser->getEmail())->first();
        }

        if ($user) {
            // Atualiza dados em cache do perfil central
            $user->update([
                'provider'      => 'brassagem_forte',
                'provider_id'   => $socialUser->getId(),
                'name'          => $socialUser->getName(),
                'avatar'        => $socialUser->getAvatar(),
            ]);
        } else {
            $user = User::create([
                'provider'      => 'brassagem_forte',
                'provider_id'   => $socialUser->getId(),
                'name'          => $socialUser->getName(),
                'email'         => $socialUser->getEmail(),
                'avatar'        => $socialUser->getAvatar(),
                'password'      => null, // sem senha local — auth via SSO
            ]);
        }

        Auth::login($user, remember: true);

        return redirect()->intended('/dashboard');
    }
}
```

### 6. Rotas (`routes/web.php`)

```php
use App\Http\Controllers\Auth\BrassagemForteController;

Route::get('/auth/redirect', [BrassagemForteController::class, 'redirect'])->name('auth.brassagem_forte');
Route::get('/auth/callback', [BrassagemForteController::class, 'callback']);
```

### 7. Botão de login (Blade)

```html
<a href="{{ route('auth.brassagem_forte') }}">
    Entrar com Brassagem Forte
</a>
```

---

## Dados disponíveis do usuário

Após o callback, `$socialUser` expõe:

| Método | Campo | Descrição |
|--------|-------|-----------|
| `getId()` | `id` | UUID do usuário no auth server |
| `getName()` | `name` | Nome completo |
| `getNickname()` | `display_name` | Handle público único |
| `getEmail()` | `email` | E-mail verificado |
| `getAvatar()` | `avatar_url` | URL do avatar |
| `user['locale']` | `locale` | Idioma (`pt_BR`) |
| `user['country']` | `country` | País |
| `user['bjcp_id']` | `bjcp_id` | ID BJCP (opcional) |
| `user['bjcp_rank']` | `bjcp_rank` | Rank BJCP (opcional) |
| `user['homebrew_club']` | `homebrew_club` | Clube (opcional) |

---

## Estratégia de migração de usuários existentes

Apps que já possuem usuários cadastrados **não precisam forçar re-cadastro**.
O callback acima implementa a estratégia de migração lazy:

1. Primeiro login via SSO → busca por `provider_id` (já migrado)
2. Não encontrou → busca por `email` (usuário existente, primeira vez via SSO)
3. Encontrou por email → linka automaticamente (adiciona `provider_id`)
4. Não encontrou → cria usuário novo

O usuário não percebe nada. Os dados de negócio do app (scores, histórico) são preservados.
