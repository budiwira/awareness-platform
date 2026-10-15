<?php

namespace App\Support\Auth;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class AuthUserLookup
{
    public function forEmail(string $email, Closure $callback): mixed
    {
        return DB::transaction(function () use ($email, $callback): mixed {
            DB::statement("SELECT set_config('app.auth_email', ?, true)", [$email]);

            try {
                return $callback();
            } finally {
                DB::statement("SELECT set_config('app.auth_email', '', true)");
            }
        });
    }

    public function assumeVerifiedUser(User $user): void
    {
        DB::statement("SELECT set_config('app.user_id', ?, true), set_config('app.role', ?, true), set_config('app.tenant_id', ?, true)", [
            (string) $user->id,
            $user->role->value,
            $user->tenant_id ?? '',
        ]);
    }
}
