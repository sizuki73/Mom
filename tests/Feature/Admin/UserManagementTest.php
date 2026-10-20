<?php

namespace Tests\Feature\Admin;

use App\Models\Meeting;
use App\Models\TranscriptionRun;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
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

    public function test_deleting_user_removes_owned_files(): void
    {
        Storage::fake('local');

        $admin = $this->actingAsAdmin();
        $owner = User::factory()->create();

        $meeting = Meeting::factory()->for($owner)->create([
            'audio_path' => 'uploads/meetings/punya-user.mp3',
            'pdf_path' => 'pdfs/mom-user.pdf',
        ]);

        Storage::disk('local')->put('uploads/meetings/punya-user.mp3', 'audio');
        Storage::disk('local')->put('pdfs/mom-user.pdf', '%PDF');
        Storage::disk('local')->put('chunks/run-user/seg_001.mp3', 'seg');

        TranscriptionRun::create([
            'run_id' => 'run-user',
            'meeting_id' => $meeting->id,
            'status' => TranscriptionRun::STATUS_FAILED,
            'follow_up' => 'none',
            'total_chunks' => 1,
        ]);

        $this->actingAs($admin)->delete("/admin/users/{$owner->id}")->assertRedirect('/admin/users');

        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        Storage::disk('local')->assertMissing('uploads/meetings/punya-user.mp3');
        Storage::disk('local')->assertMissing('pdfs/mom-user.pdf');
        Storage::disk('local')->assertMissing('chunks/run-user');
    }

    public function test_deleting_user_does_not_remove_other_users_files(): void
    {
        Storage::fake('local');

        $admin = $this->actingAsAdmin();
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $meeting = Meeting::factory()->for($other)->create([
            'audio_path' => 'uploads/meetings/user-lain.mp3',
        ]);

        Storage::disk('local')->put('uploads/meetings/user-lain.mp3', 'audio');

        $this->actingAs($admin)->delete("/admin/users/{$owner->id}")->assertRedirect('/admin/users');

        Storage::disk('local')->assertExists('uploads/meetings/user-lain.mp3');
        $this->assertDatabaseHas('meetings', ['id' => $meeting->id]);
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
        // Nama tetap: nama acak faker kadang mengandung apostrof yang di-escape
        // menjadi \u0027 pada confirm(), sehingga assertSee tidak stabil.
        $other = User::factory()->create(['name' => 'Budi Santoso']);

        $response = $this->deleteJson("/admin/users/{$admin->id}");

        $response->assertUnprocessable();
        $response->assertJsonPath('message', 'Tidak dapat menghapus akun sendiri');
        $this->assertDatabaseHas('users', ['id' => $admin->id]);

        $page = $this->get('/admin/users');
        $page->assertOk();
        // Tidak ada form hapus untuk akun sendiri (edit tetap boleh)
        $page->assertDontSee('Hapus pengguna '.$admin->name.'?', false);
        $page->assertSee('Hapus pengguna '.$other->name.'?', false);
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

    public function test_kelola_pengguna_page_links_to_main_page(): void
    {
        $this->actingAsAdmin();

        $page = $this->get('/admin/users');

        $page->assertOk()
            ->assertSee('href="'.route('mom.index').'"', false)
            ->assertSee('Halaman Utama', false);
    }

    public function test_action_column_contains_edit_form_for_each_user(): void
    {
        $admin = $this->actingAsAdmin();
        $target = User::factory()->create(['name' => 'Budi Santoso', 'email' => 'budi@local.test']);

        $page = $this->get('/admin/users');

        $page->assertOk()
            ->assertSee('>Edit<', false)
            ->assertSee('/admin/users/'.$target->id.'"', false)
            ->assertSee('value="Budi Santoso"', false)
            ->assertSee('value="budi@local.test"', false)
            ->assertSee('name="_method"', false)
            ->assertSee('value="PATCH"', false);

        // edit form juga tersedia untuk akun sendiri
        $page->assertSee('/admin/users/'.$admin->id.'"', false);
    }

    public function test_admin_can_edit_user_profile(): void
    {
        $this->actingAsAdmin();
        $target = User::factory()->create(['role' => User::ROLE_USER]);

        $response = $this->patch("/admin/users/{$target->id}", [
            'name' => 'Budi Diubah',
            'email' => 'budi.baru@local.test',
            'role' => 'admin',
            'password' => 'sandibaru99',
        ]);

        $response->assertRedirect('/admin/users');
        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'name' => 'Budi Diubah',
            'email' => 'budi.baru@local.test',
            'role' => 'admin',
        ]);

        $target->refresh();
        $this->assertTrue(Hash::check('sandibaru99', $target->password));
    }

    public function test_edit_with_empty_password_keeps_old_password(): void
    {
        $this->actingAsAdmin();
        $target = User::factory()->create(['password' => 'sandilama123']);

        $response = $this->patch("/admin/users/{$target->id}", [
            'name' => 'Nama Baru',
            'email' => $target->email,
            'role' => 'user',
            'password' => '',
        ]);

        $response->assertRedirect('/admin/users');
        $target->refresh();
        $this->assertSame('Nama Baru', $target->name);
        $this->assertTrue(Hash::check('sandilama123', $target->password));
    }

    public function test_edit_rejects_duplicate_email(): void
    {
        $this->actingAsAdmin();
        $target = User::factory()->create();
        User::factory()->create(['email' => 'taken@local.test']);

        $response = $this->from('/admin/users')->patch("/admin/users/{$target->id}", [
            'name' => $target->name,
            'email' => 'taken@local.test',
            'role' => 'user',
        ]);

        $response->assertRedirect('/admin/users');
        $response->assertSessionHasErrors('email');
        $this->assertDatabaseMissing('users', ['id' => $target->id, 'email' => 'taken@local.test']);
    }
}
