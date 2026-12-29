<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class DeleteUserAccountService
{
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user): void {
            Role::query()->where('name', 'admin')->where('guard_name', 'web')->lockForUpdate()->first();
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->hasRole('admin') && User::role('admin')->count() <= 1) {
                throw ValidationException::withMessages(['password' => __('admin_invitation.last_admin')]);
            }

            $user->delete();
        }, 3);
    }
}
