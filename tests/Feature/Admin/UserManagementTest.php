<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): User
    {
        $this->seed(AdminUserSeeder::class);

        $admin = User::where('email', 'admin@local.test')->firstOrFail();

        $this->actingAs($admin);

        return $admin;
    }

    public function test_admin_can_create_user(): void
    {
        $this->actingAsAdmin();

        $response = $this->post('/admin/users', [
            'name' => 'Budi Santoso',
            'email' => 'budi@local.test',
            'password' => 'rahasia123',
            'role' => 'user',
        ]);

        $response->assertRedirect('/admin/users');
        $this->assertDatabaseHas('users', [
            'name' => 'Budi Santoso',
            'email' => 'budi@local.test',
            'role' => 'user',
        ]);

        $created = User::where('email', 'budi@local.test')->firstOrFail();
        $this->assertTrue(Hash::check('rahasia123', $created->password));

        $this->get('/admin/users')->assertOk()->assertSee('budi@local.test');
    }

    public function test_admin_cannot_delete_own_account(): void
    {
        $admin = $this->actingAsAdmin();
        $other = User::factory()->create();

        $response = $this->deleteJson("/admin/users/{$admin->id}");

        $response->assertUnprocessable();
        $response->assertJsonPath('message', 'Tidak dapat menghapus akun sendiri');
        $this->assertDatabaseHas('users', ['id' => $admin->id]);

        $page = $this->get('/admin/users');
        $page->assertOk();
        $page->assertDontSee('/admin/users/'.$admin->id.'"', false);
        $page->assertSee('/admin/users/'.$other->id.'"', false);
    }

    public function test_duplicate_email_rejected(): void
    {
        $this->actingAsAdmin();
        User::factory()->create(['email' => 'dupe@local.test']);

        $response = $this->postJson('/admin/users', [
            'name' => 'Pengguna Baru',
            'email' => 'dupe@local.test',
            'password' => 'rahasia123',
            'role' => 'user',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('email');
        $this->assertSame(1, User::where('email', 'dupe@local.test')->count());
    }

    public function test_user_role_management_allowed_values(): void
    {
        $this->actingAsAdmin();

        $invalidStore = $this->postJson('/admin/users', [
            'name' => 'Tobias',
            'email' => 'tobias@local.test',
            'password' => 'rahasia123',
            'role' => 'superadmin',
        ]);

        $invalidStore->assertUnprocessable();
        $invalidStore->assertJsonValidationErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'tobias@local.test']);

        $target = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $invalidPatch = $this->patchJson("/admin/users/{$target->id}", ['role' => 'superadmin']);
        $invalidPatch->assertUnprocessable();
        $invalidPatch->assertJsonValidationErrors('role');

        $validPatch = $this->patchJson("/admin/users/{$target->id}", ['role' => User::ROLE_USER]);
        $validPatch->assertRedirect('/admin/users');
        $this->assertDatabaseHas('users', ['id' => $target->id, 'role' => 'user']);
    }
}
