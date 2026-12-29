<?php

namespace Tests\Feature;

use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_a_verified_primary_manager_with_all_permissions(): void
    {
        $password = 'Secure-Admin-Password-42!';

        $this->artisan('app:create-admin', [
            'email' => 'admin@example.test',
            'name' => 'Site Administrator',
        ])
            ->expectsQuestion('Mot de passe', $password)
            ->expectsQuestion('Confirmer le mot de passe', $password)
            ->expectsOutputToContain('Le compte Gestionnaire Principal admin@example.test a été créé ou mis à jour avec succès.')
            ->assertExitCode(0);

        $admin = User::query()->where('email', 'admin@example.test')->firstOrFail();
        $this->assertSame('Site Administrator', $admin->name);
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertNotNull($admin->email_verified_at);
        $this->assertSame('gestionnaire', $admin->roles()->sole()->name);
        $this->assertTrue($admin->isPrimaryManager());
        $expectedPermissionIds = Permission::query()->pluck('id')->sort()->values()->all();
        $actualPermissionIds = $admin->permissions()->pluck('permissions.id')->sort()->values()->all();
        $this->assertSame($expectedPermissionIds, $actualPermissionIds);
        $this->assertDatabaseHas('manager_principal_transfers', [
            'previous_user_id' => null,
            'new_user_id' => $admin->getKey(),
            'actor_id' => $admin->getKey(),
        ]);
    }

    public function test_command_updates_the_existing_primary_manager_without_recording_a_transfer(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.test',
            'name' => 'Old Name',
        ]);
        $settings = ManagerSettings::query()->findOrFail(ManagerSettings::SINGLETON_ID);
        $settings->principal_user_id = $admin->getKey();
        $settings->save();
        $password = 'Updated-Admin-Password-42!';

        $this->artisan('app:create-admin', [
            'email' => $admin->email,
            'name' => 'Updated Admin',
        ])
            ->expectsQuestion('Mot de passe', $password)
            ->expectsQuestion('Confirmer le mot de passe', $password)
            ->assertExitCode(0);

        $admin->refresh();
        $this->assertSame(1, User::query()->where('email', 'admin@example.test')->count());
        $this->assertSame('Updated Admin', $admin->name);
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertTrue($admin->isPrimaryManager());
        $this->assertSame(0, DB::table('manager_principal_transfers')->count());
    }

    public function test_command_rejects_mismatched_password_confirmation_without_creating_an_account(): void
    {
        $this->artisan('app:create-admin', [
            'email' => 'admin@example.test',
            'name' => 'Site Administrator',
        ])
            ->expectsQuestion('Mot de passe', 'Secure-Admin-Password-42!')
            ->expectsQuestion('Confirmer le mot de passe', 'Different-Password-42!')
            ->expectsOutputToContain('Le mot de passe est vide ou les saisies ne correspondent pas.')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['email' => 'admin@example.test']);
        $this->assertNull(
            ManagerSettings::query()->whereKey(ManagerSettings::SINGLETON_ID)->value('principal_user_id'),
        );
    }

    public function test_command_does_not_replace_an_already_designated_primary_manager(): void
    {
        $existingPrimary = User::factory()->create();
        $settings = ManagerSettings::query()->findOrFail(ManagerSettings::SINGLETON_ID);
        $settings->principal_user_id = $existingPrimary->getKey();
        $settings->save();
        $password = 'Secure-Admin-Password-42!';

        $this->artisan('app:create-admin', [
            'email' => 'new-admin@example.test',
            'name' => 'New Administrator',
        ])
            ->expectsQuestion('Mot de passe', $password)
            ->expectsQuestion('Confirmer le mot de passe', $password)
            ->expectsOutputToContain('Un Gestionnaire Principal est déjà désigné.')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['email' => 'new-admin@example.test']);
        $this->assertSame(
            $existingPrimary->getKey(),
            ManagerSettings::query()->whereKey(ManagerSettings::SINGLETON_ID)->value('principal_user_id'),
        );
    }
}
