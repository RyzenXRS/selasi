<?php

namespace Tests\Feature;

use App\Models\FaseBudidaya;
use App\Models\Panen;
use App\Models\Pengelolaan;
use App\Models\Pengguna;
use Database\Seeders\FaseBudidayaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CultivationTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $cultivator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FaseBudidayaSeeder::class);
        $this->cultivator = Pengguna::factory()->create(['role' => Pengguna::PERAN_PEMBUDIDAYA]);
    }

    public function test_cultivator_can_create_cultivation_batch(): void
    {
        $response = $this->actingAs($this->cultivator, 'sanctum')
            ->postJson('/api/v1/pengelolaan', [
                'tanggal_tanam'       => '2026-09-01',
                'jumlah_tanaman'      => 200,
                'lokasi'              => 'Greenhouse A - Rak 1',
                'kondisi_tanaman'     => 'Sangat Baik',
                'kondisi_air_nutrisi' => 'EC 1.8, pH 6.2',
                'nilai_ph'            => 6.2,
                'catatan'             => 'Varietas Romaine Super',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.jumlah_tanaman', 200);

        $this->assertDatabaseHas('pengelolaan', [
            'id_pembudidaya' => $this->cultivator->id_pengguna,
            'jumlah_tanaman' => 200,
        ]);
    }

    public function test_cultivator_can_record_phase_transition(): void
    {
        $batch = Pengelolaan::create([
            'id_pembudidaya'   => $this->cultivator->id_pengguna,
            'kode_pengelolaan' => 'BATCH-TEST-001',
            'tanggal_tanam'    => '2026-09-01',
            'jumlah_tanaman'   => 200,
            'lokasi'           => 'Meja A',
        ]);

        $fase = FaseBudidaya::first();

        $response = $this->actingAs($this->cultivator, 'sanctum')
            ->postJson("/api/v1/pengelolaan/{$batch->id_pengelolaan}/fase", [
                'id_fase'       => $fase->id_fase,
                'tanggal_mulai' => '2026-09-10',
                'catatan'       => 'Pindah ke vegetatif',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id_fase', $fase->id_fase);

        $this->assertDatabaseHas('perpindahan_fase', [
            'id_pengelolaan' => $batch->id_pengelolaan,
            'id_fase'        => $fase->id_fase,
        ]);
    }

    public function test_cultivator_can_record_harvest(): void
    {
        $batch = Pengelolaan::create([
            'id_pembudidaya'   => $this->cultivator->id_pengguna,
            'kode_pengelolaan' => 'BATCH-TEST-002',
            'tanggal_tanam'    => '2026-08-10',
            'jumlah_tanaman'   => 150,
        ]);

        $response = $this->actingAs($this->cultivator, 'sanctum')
            ->postJson("/api/v1/pengelolaan/{$batch->id_pengelolaan}/panen", [
                'tanggal_panen'  => '2026-09-20',
                'jumlah_panen'   => 145,
                'berat_total_kg' => 29.00,
                'kualitas'       => 'Sangat Baik',
                'catatan'        => 'Panen melimpah',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.jumlah_panen', 145);

        $this->assertDatabaseHas('panen', [
            'id_pengelolaan' => $batch->id_pengelolaan,
            'jumlah_panen'   => 145,
        ]);
    }

    public function test_cultivator_can_complete_and_uncomplete_todo_task(): void
    {
        $create = $this->actingAs($this->cultivator, 'sanctum')
            ->postJson('/api/v1/to-do', [
                'nama_tugas'    => 'Cek pH dan nutrisi air',
                'tanggal_tugas' => now()->toDateString(),
                'status'        => false,
            ]);

        $create->assertStatus(201)
            ->assertJsonPath('data.status', false);

        $todoId = $create->json('data.id_todo');

        $complete = $this->actingAs($this->cultivator, 'sanctum')
            ->postJson("/api/v1/to-do/{$todoId}/complete");

        $complete->assertOk()
            ->assertJsonPath('data.status', true);

        $this->assertDatabaseHas('to_do', [
            'id_todo' => $todoId,
            'status'  => true,
        ]);

        $uncheck = $this->actingAs($this->cultivator, 'sanctum')
            ->putJson("/api/v1/to-do/{$todoId}", [
                'status' => false,
            ]);

        $uncheck->assertOk()
            ->assertJsonPath('data.status', false)
            ->assertJsonPath('data.nama_tugas', 'Cek pH dan nutrisi air');

        $this->assertDatabaseHas('to_do', [
            'id_todo'    => $todoId,
            'nama_tugas' => 'Cek pH dan nutrisi air',
            'status'     => false,
        ]);
    }

    public function test_todo_history_carries_over_daily_list_and_blocks_past_and_future_edits(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        $oldDone = \App\Models\ToDo::create([
            'id_pembudidaya' => $this->cultivator->id_pengguna,
            'nama_tugas'     => 'Cek pH dan nutrisi air',
            'tanggal_tugas'  => $yesterday,
            'status'         => true,
            'created_at'     => now()->subDay(),
        ]);

        $oldPending = \App\Models\ToDo::create([
            'id_pembudidaya' => $this->cultivator->id_pengguna,
            'nama_tugas'     => 'Bersihkan instalasi pipa',
            'tanggal_tugas'  => $yesterday,
            'status'         => false,
            'created_at'     => now()->subDay(),
        ]);

        // Mengakses daftar hari ini menyalin daftar kemarin dengan status kembali belum selesai
        $todayRes = $this->actingAs($this->cultivator, 'sanctum')
            ->getJson("/api/v1/to-do?tanggal_tugas={$today}&per_page=100");

        $todayRes->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.nama_tugas', 'Cek pH dan nutrisi air')
            ->assertJsonPath('data.0.status', false)
            ->assertJsonPath('data.1.nama_tugas', 'Bersihkan instalasi pipa')
            ->assertJsonPath('data.1.status', false);

        // Riwayat kemarin tetap mempertahankan status selesai & belum selesai
        $yesterdayRes = $this->actingAs($this->cultivator, 'sanctum')
            ->getJson("/api/v1/to-do?tanggal_tugas={$yesterday}&per_page=100");

        $yesterdayRes->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', true)
            ->assertJsonPath('data.1.status', false);

        // Menambah kegiatan hari ini tidak mengubah daftar kemarin
        $this->actingAs($this->cultivator, 'sanctum')
            ->postJson('/api/v1/to-do', [
                'nama_tugas'    => 'Panen pagi',
                'tanggal_tugas' => $today,
            ])
            ->assertStatus(201);

        $this->actingAs($this->cultivator, 'sanctum')
            ->getJson("/api/v1/to-do?tanggal_tugas={$yesterday}&per_page=100")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Kegiatan tanggal kemarin tidak bisa dicentang atau dibatalkan
        $this->actingAs($this->cultivator, 'sanctum')
            ->postJson("/api/v1/to-do/{$oldPending->id_todo}/complete")
            ->assertStatus(422);

        $this->actingAs($this->cultivator, 'sanctum')
            ->putJson("/api/v1/to-do/{$oldDone->id_todo}", ['status' => false])
            ->assertStatus(422);

        // Tanggal besok tidak tersedia untuk dilihat atau ditambahkan
        $this->actingAs($this->cultivator, 'sanctum')
            ->getJson("/api/v1/to-do?tanggal_tugas={$tomorrow}")
            ->assertStatus(422);

        $this->actingAs($this->cultivator, 'sanctum')
            ->postJson('/api/v1/to-do', [
                'nama_tugas'    => 'Tugas besok',
                'tanggal_tugas' => $tomorrow,
            ])
            ->assertStatus(422);
    }

    public function test_phase_reminders_sync_without_h_prefix_for_h3_to_h0(): void
    {
        $semaiH3 = Pengelolaan::create([
            'id_pembudidaya'   => $this->cultivator->id_pengguna,
            'kode_pengelolaan' => 'BATCH-SEMAI-H3',
            'tanggal_tanam'    => now()->subDays(12)->toDateString(),
            'jumlah_tanaman'   => 100,
        ]);

        $peremajaanH0 = Pengelolaan::create([
            'id_pembudidaya'   => $this->cultivator->id_pengguna,
            'kode_pengelolaan' => 'BATCH-REMAJA-H0',
            'tanggal_tanam'    => now()->subDays(22)->toDateString(),
            'jumlah_tanaman'   => 100,
        ]);

        $response = $this->actingAs($this->cultivator, 'sanctum')
            ->getJson('/api/v1/notifications');

        $response->assertOk();

        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna'      => $this->cultivator->id_pengguna,
            'id_pengelolaan'   => $semaiH3->id_pengelolaan,
            'jenis_notifikasi' => 'PENGINGAT_FASE',
            'isi_notifikasi'   => 'BATCH-SEMAI-H3: 3 hari lagi waktunya pindah ke fase Peremajaan.',
        ]);

        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna'      => $this->cultivator->id_pengguna,
            'id_pengelolaan'   => $peremajaanH0->id_pengelolaan,
            'jenis_notifikasi' => 'PENGINGAT_FASE',
            'isi_notifikasi'   => 'BATCH-REMAJA-H0: Hari ini waktunya pindah ke fase Pendewasaan.',
        ]);

        // Hari berikutnya: notifikasi batch yang sama diperbarui isinya, bukan menumpuk duplikat
        $semaiH3->update(['tanggal_tanam' => now()->subDays(13)->toDateString()]);
        \App\Models\Notifikasi::where('id_pengelolaan', $semaiH3->id_pengelolaan)
            ->update(['waktu_notifikasi' => now()->subDay()]);

        $this->actingAs($this->cultivator, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertOk();

        $this->assertSame(
            2,
            \App\Models\Notifikasi::where('jenis_notifikasi', 'PENGINGAT_FASE')->count()
        );
        $this->assertDatabaseHas('notifikasi', [
            'id_pengelolaan'   => $semaiH3->id_pengelolaan,
            'jenis_notifikasi' => 'PENGINGAT_FASE',
            'isi_notifikasi'   => 'BATCH-SEMAI-H3: 2 hari lagi waktunya pindah ke fase Peremajaan.',
        ]);
    }
}
