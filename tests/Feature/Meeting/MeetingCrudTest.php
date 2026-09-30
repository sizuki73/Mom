<?php

namespace Tests\Feature\Meeting;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MeetingCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_lists_only_own_meetings(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $mine = Meeting::factory()->count(2)->for($userA)->create();
        Meeting::factory()->for($userB)->create();

        $response = $this->actingAs($userA)->getJson('/mom/history');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonStructure([
                'success',
                'data' => ['items' => [['id', 'title', 'meeting_date', 'status', 'created_at']]],
            ]);

        $got = collect($response->json('data.items'))->pluck('id')->sort()->values()->all();
        $want = $mine->pluck('id')->sort()->values()->all();

        $this->assertSame($want, $got);
    }

    public function test_admin_history_can_list_all(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        Meeting::factory()->count(2)->for($userA)->create();
        Meeting::factory()->for($userB)->create();

        $response = $this->actingAs($admin)->getJson('/mom/history');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(3, 'data.items');
    }

    public function test_show_returns_404_for_other_users_meeting(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $foreign = Meeting::factory()->for($userB)->create();
        $own = Meeting::factory()->for($userA)->create([
            'transcript' => 'Transkrip uji.',
            'markdown' => '# MoM Uji',
        ]);

        $this->actingAs($userA)->getJson("/mom/{$foreign->id}")->assertNotFound();

        $this->getJson("/mom/{$own->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $own->id)
            ->assertJsonPath('data.transcript', 'Transkrip uji.')
            ->assertJsonPath('data.markdown', '# MoM Uji')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonStructure([
                'success',
                'data' => [
                    'id', 'user_id', 'title', 'meeting_date', 'location', 'leader', 'notetaker',
                    'participants', 'agenda', 'start_time', 'end_time', 'duration', 'audio_path',
                    'transcript', 'markdown', 'pdf_path', 'status', 'error_message', 'progress_note',
                    'created_at', 'updated_at',
                ],
            ]);
    }

    public function test_save_updates_form_fields(): void
    {
        $user = User::factory()->create();
        $meeting = Meeting::factory()->for($user)->create(['title' => 'Judul Lama']);

        $payload = [
            'title' => 'Rapat Koordinasi Q3',
            'meeting_date' => '2026-10-05',
            'location' => 'Ruang Rapat 2',
            'leader' => 'Andi',
            'notetaker' => 'Sari',
            'participants' => 'Andi, Sari, Budi',
            'agenda' => 'Evaluasi kinerja',
            'start_time' => '09.00',
            'end_time' => '10.15',
            'duration' => '1 jam 15 menit',
            'transcript' => 'Transkrip hasil rapat.',
        ];

        $this->actingAs($user)
            ->postJson("/mom/{$meeting->id}/save", $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('meetings', ['id' => $meeting->id] + $payload);
    }

    public function test_delete_removes_meeting(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $meeting = Meeting::factory()->for($user)->create();

        Storage::disk('local')->put('uploads/meetings/audio-uji.mp3', 'byte-audio');
        Storage::disk('local')->put('uploads/meetings/mom-uji.pdf', '%PDF-1.4 palsu');
        $meeting->update([
            'audio_path' => 'uploads/meetings/audio-uji.mp3',
            'pdf_path' => 'uploads/meetings/mom-uji.pdf',
        ]);

        $this->actingAs($user)
            ->deleteJson("/mom/{$meeting->id}")
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('meetings', ['id' => $meeting->id]);
        Storage::disk('local')->assertMissing('uploads/meetings/audio-uji.mp3');
        Storage::disk('local')->assertMissing('uploads/meetings/mom-uji.pdf');

        $this->getJson("/mom/{$meeting->id}")->assertNotFound();
    }
}
