<?php

namespace App\Services\User;

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AccountService
{
    /**
     * Déconnexion. Un invité n'a pas d'autre clé que ce jeton : une fois déconnecté, son compte est perdu pour de
     * bon, il est donc supprimé tout de suite au lieu d'attendre le nettoyage des invités abandonnés.
     */
    public function logout(User $user, bool $allDevices = false): void
    {
        if ($user->is_guest) {
            $this->delete($user);
        } elseif ($allDevices) {
            $user->tokens()->delete();
        } else {
            $user->currentAccessToken()?->delete();
        }
    }

    public function delete(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $suffix = $lockedUser->id.'_'.Str::lower(Str::random(12));

            $lockedUser->tokens()->delete();
            // Le soft delete ne déclenche pas la cascade SQL : sans ceci, l'appareil recevrait encore des push.
            $lockedUser->deviceTokens()->delete();
            $lockedUser->forceFill([
                'name' => 'Compte supprimé',
                'pseudo' => null,
                'username' => 'deleted_'.$suffix,
                'email' => 'deleted+'.$suffix.'@example.invalid',
                'phone' => null,
                'password' => Hash::make(Str::random(64)),
                'google_id' => null,
                'avatar' => null,
                'city' => null,
                'bio' => null,
                'status' => UserStatus::Disabled,
                'remember_token' => null,
            ])->save();
            $lockedUser->delete();
        });
    }
}
