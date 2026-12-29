<?php

use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('app:create-admin {email} {name}', function (): int {
    $email = trim((string) $this->argument('email'));
    $name = trim((string) $this->argument('name'));

    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || $name === '') {
        $this->error('Une adresse e-mail valide et un nom sont requis.');

        return self::FAILURE;
    }

    $password = $this->secret('Mot de passe');
    $passwordConfirmation = $this->secret('Confirmer le mot de passe');

    if (! is_string($password) || $password === '' || ! hash_equals($password, (string) $passwordConfirmation)) {
        $this->error('Le mot de passe est vide ou les saisies ne correspondent pas.');

        return self::FAILURE;
    }

    $created = DB::transaction(function () use ($email, $name, $password): bool {
        $settings = ManagerSettings::query()
            ->whereKey(ManagerSettings::SINGLETON_ID)
            ->lockForUpdate()
            ->firstOrFail();

        $existingUser = User::query()->where('email', $email)->first();

        if (
            $settings->principal_user_id !== null
            && (int) $settings->principal_user_id !== (int) $existingUser?->getKey()
        ) {
            return false;
        }

        app(RoleSeeder::class)->run();
        app(PermissionSeeder::class)->run();

        $managerRole = Role::query()->where('name', 'gestionnaire')->firstOrFail();
        $permissions = Permission::query()->pluck('id');
        $user = $existingUser ?? new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $user->save();
        $user->roles()->sync([$managerRole->getKey()]);
        $user->permissions()->sync($permissions);

        if ($settings->principal_user_id === null) {
            $settings->principal_user_id = $user->getKey();
            $settings->save();

            DB::table('manager_principal_transfers')->insert([
                'previous_user_id' => null,
                'new_user_id' => $user->getKey(),
                'actor_id' => $user->getKey(),
                'created_at' => now(),
            ]);
        }

        return true;
    });

    if (! $created) {
        $this->error('Un Gestionnaire Principal est déjà désigné. Utilisez la procédure de transfert dans l’application.');

        return self::FAILURE;
    }

    $this->info("Le compte Gestionnaire Principal {$email} a été créé ou mis à jour avec succès.");

    return self::SUCCESS;
})->purpose('Crée ou met à jour le compte du Gestionnaire Principal');

Schedule::command('app:send-document-expiration-alerts')
    ->dailyAt('08:00')
    ->timezone('Africa/Casablanca')
    ->withoutOverlapping();

Schedule::command('app:reject-expired-documents')
    ->dailyAt('08:00')
    ->timezone('Africa/Casablanca')
    ->withoutOverlapping();
