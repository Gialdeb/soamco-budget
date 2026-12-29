<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class DeleteUserAccountService
{
    public function __construct(private readonly EraseUserDataService $data) {}

    public function delete(User $user): void
    {
        $userId = $user->id;
        $avatarPath = $user->avatar_path;

        DB::transaction(function () use ($user): void {
            Role::query()->where('name', 'admin')->where('guard_name', 'web')->lockForUpdate()->first();
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->hasRole('admin') && User::role('admin')->count() <= 1) {
                throw ValidationException::withMessages(['password' => __('admin_invitation.last_admin')]);
            }

            $this->data->erase($user);
            $user->delete();
        }, 3);

        // Only once the rows are gone: a failed deletion keeps the files too.
        if (filled($avatarPath)) {
            Storage::disk('public')->delete($avatarPath);
        }

        Storage::disk('local')->deleteDirectory('imports/'.$userId);
        Storage::disk('local')->deleteDirectory('pending-reference-logos/'.$userId);
    }
}
