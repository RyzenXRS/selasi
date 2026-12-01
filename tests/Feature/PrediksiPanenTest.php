<?php

namespace Tests\Feature;

use App\Models\Pengelolaan;
use App\Models\Pengguna;
use App\Models\PrediksiPanen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PrediksiPanenTest extends TestCase
{
    use RefreshDatabase;

    public function test_harvest_prediction_rejects_batch_before_pendewasaan_phase(): void
    {
        $cultivator = Pengguna::factory()->create(['role' => Pengguna::PERAN_PEMBUDIDAYA]);

        $batch = Pengelolaan::create([
            'id_pembudidaya'   => $cultivator->id_pengguna,
            'kode_pengelolaan' => 'SLD-PEREMAJAAN',
            'tanggal_tanam'    => now()->subDays(18)->toDateString(),
            'jumlah_tanaman'   => 120,
        ]);

        $this->actingAs($cultivator, 'sanctum')
            ->getJson("/api/v1/pengelolaan/{$batch->id_pengelolaan}/prediksi-panen")
            ->assertStatus(422);
    }

    public function test_harvest_prediction_extracts_batch_inputs_and_uses_quantile_range(): void
    {
        $cultivator = Pengguna::factory()->create(['role' => Pengguna::PERAN_PEMBUDIDAYA]);

        $batch = Pengelolaan::create([
            'id_pembudidaya'      => $cultivator->id_pengguna,
            'kode_pengelolaan'    => 'SLD-DEWASA-01',
            'tanggal_tanam'       => now()->subDays(35)->toDateString(),
            'jumlah_tanaman'      => 140,
            'nilai_ph'            => 6.3,
            'kondisi_air_nutrisi' => '900 - 1100 ppm',
            'kondisi_lingkungan'  => 'Suhu 27.5, berawan',
            'kondisi_tanaman'     => 'Pertumbuhan lambat',
            'kondisi_instalasi'   => 'Terganggu aliran pompa',
        ]);

        Http::fake([
            '*/predict' => Http::response([
                'sisa_hari_panen'     => 14,
                'batas_bawah_hari'    => 12,
                'batas_atas_hari'     => 16,
                'estimasi_total_umur' => 49,
                'rentang_panen'       => '12 - 16 hari',
                'status_kesiapan'     => 'Belum Siap',
                'keterangan'          => 'Tanaman diperkirakan siap panen dalam ~14 hari lagi.',
            ], 200),
        ]);

        $response = $this->actingAs($cultivator, 'sanctum')
            ->getJson("/api/v1/pengelolaan/{$batch->id_pengelolaan}/prediksi-panen");

        $response->assertOk()
            ->assertJsonPath('data.prediksi.sisa_hari_panen', 14)
            ->assertJsonPath('data.prediksi.batas_bawah_hari', 12)
            ->assertJsonPath('data.prediksi.batas_atas_hari', 16)
            ->assertJsonPath('data.prediksi.rentang_panen', '12 - 16 hari')
            ->assertJsonPath('data.prediksi.status_kesiapan', 'Belum Siap')
            ->assertJsonPath('data.prediksi.status_kesiapan_kode', PrediksiPanen::STATUS_BELUM_SIAP)
            ->assertJsonPath('data.prediksi.perkiraan_tanggal_mulai', now()->addDays(12)->toDateString())
            ->assertJsonPath('data.prediksi.perkiraan_tanggal_selesai', now()->addDays(16)->toDateString())
            ->assertJsonPath('data.data_pendukung.umur_tanaman_hari', 35)
            ->assertJsonPath('data.data_pendukung.jumlah_tanaman', 140)
            ->assertJsonPath('data.data_pendukung.nilai_ppm', 1000)
            ->assertJsonPath('data.data_pendukung.nilai_ph', 6.3)
            ->assertJsonPath('data.data_pendukung.suhu', 27.5)
            ->assertJsonPath('data.data_pendukung.kondisi_tanaman', 'pertumbuhan_lambat')
            ->assertJsonPath('data.data_pendukung.kondisi_instalasi', 'terganggu')
            ->assertJsonPath('data.data_pendukung.kondisi_cuaca', 'berawan');

        Http::assertSent(function ($request) {
            $body = $request->data();
            return $body['umur_tanaman_hari'] === 35
                && $body['jumlah_tanaman'] === 140
                && $body['nilai_ppm'] === 1000
                && $body['nilai_ph'] === 6.3
                && $body['suhu'] === 27.5
                && $body['kondisi_tanaman'] === 'pertumbuhan_lambat'
                && $body['kondisi_instalasi'] === 'terganggu'
                && $body['kondisi_cuaca'] === 'berawan';
        });
    }

    public function test_harvest_prediction_maps_near_ready_and_ready_statuses(): void
    {
        $cultivator = Pengguna::factory()->create(['role' => Pengguna::PERAN_PEMBUDIDAYA]);

        $batch = Pengelolaan::create([
            'id_pembudidaya'      => $cultivator->id_pengguna,
            'kode_pengelolaan'    => 'SLD-DEWASA-02',
            'tanggal_tanam'       => now()->subDays(45)->toDateString(),
            'jumlah_tanaman'      => 100,
            'nilai_ph'            => 6.1,
            'kondisi_air_nutrisi' => '950 ppm',
            'kondisi_lingkungan'  => 'Suhu 25 °C, cerah',
            'kondisi_tanaman'     => 'Sehat',
            'kondisi_instalasi'   => 'Normal',
        ]);

        Http::fake([
            '*/predict' => Http::sequence()
                ->push([
                    'sisa_hari_panen'     => 4,
                    'batas_bawah_hari'    => 2,
                    'batas_atas_hari'     => 6,
                    'estimasi_total_umur' => 49,
                    'rentang_panen'       => '2 - 6 hari',
                    'status_kesiapan'     => 'Mendekati Siap Panen',
                    'keterangan'          => 'Mendekati masa panen.',
                ], 200)
                ->push([
                    'sisa_hari_panen'     => 2,
                    'batas_bawah_hari'    => 0,
                    'batas_atas_hari'     => 4,
                    'estimasi_total_umur' => 50,
                    'rentang_panen'       => '0 - 4 hari',
                    'status_kesiapan'     => 'Siap Panen',
                    'keterangan'          => 'Siap dipanen.',
                ], 200),
        ]);

        $this->actingAs($cultivator, 'sanctum')
            ->getJson("/api/v1/pengelolaan/{$batch->id_pengelolaan}/prediksi-panen")
            ->assertOk()
            ->assertJsonPath('data.prediksi.status_kesiapan_kode', PrediksiPanen::STATUS_MENDEKATI_SIAP);

        $this->actingAs($cultivator, 'sanctum')
            ->getJson("/api/v1/pengelolaan/{$batch->id_pengelolaan}/prediksi-panen")
            ->assertOk()
            ->assertJsonPath('data.prediksi.status_kesiapan_kode', PrediksiPanen::STATUS_SIAP)
            ->assertJsonPath('data.prediksi.perkiraan_tanggal_mulai', now()->toDateString());
    }
}
