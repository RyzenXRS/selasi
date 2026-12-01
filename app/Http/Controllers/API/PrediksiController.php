<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Pengelolaan;
use App\Models\Pesanan;
use App\Models\PrediksiPanen;
use App\Services\NotificationReminderService;
use App\Traits\ApiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class PrediksiController extends Controller
{
    use ApiResponse;

    /**
     * Get AI harvest readiness prediction for a cultivation batch.
     * Inputs are sourced from the batch's own cultivation record fields.
     * Only batches that have entered the Pendewasaan (maturation) phase are eligible.
     */
    public function panen(Request $request, int $batchId): JsonResponse
    {
        $batch = Pengelolaan::where('id_pembudidaya', $request->user()->id_pengguna)
            ->with(['perpindahanFase.fase'])
            ->findOrFail($batchId);

        // ── Verifikasi batch sudah masuk fase Pendewasaan ──────────────────
        $sudahPendewasaan = $batch->perpindahanFase->contains(function ($pf) {
            $namaFase = strtolower((string) ($pf->fase?->nama_fase ?? ''));
            return (int) $pf->id_fase === 3
                || str_contains($namaFase, 'pendewasaan')
                || str_contains($namaFase, 'dewasa');
        });

        // Juga boleh jika umur tanaman >= 22 hari (fase Pendewasaan, cadangan jika fase belum diatur)
        $umurHari = max(0, (int) Carbon::parse($batch->tanggal_tanam)->startOfDay()->diffInDays(Carbon::today(), false));
        if (!$sudahPendewasaan && $umurHari < 22) {
            return $this->errorResponse(
                'Batch ini belum memasuki fase Pendewasaan. Prediksi AI hanya tersedia untuk batch yang sudah dalam fase pendewasaan.',
                422
            );
        }

        // ── Ekstrak data dari pencatatan batch ─────────────────────────────
        $dataPendukung = $this->ekstrakDataBatch($batch, $umurHari);

        // ── Panggil layanan AI FastAPI ─────────────────────────────────────
        $aiUrl = rtrim((string) config('services.ai.url', 'http://127.0.0.1:8001'), '/');

        try {
            $aiResponse = Http::timeout(10)->post($aiUrl . '/predict', [
                'umur_tanaman_hari'  => $dataPendukung['umur_tanaman_hari'],
                'jumlah_tanaman'     => $dataPendukung['jumlah_tanaman'],
                'nilai_ppm'          => $dataPendukung['nilai_ppm'],
                'nilai_ph'           => $dataPendukung['nilai_ph'],
                'suhu'               => $dataPendukung['suhu'],
                'kondisi_tanaman'    => $dataPendukung['kondisi_tanaman'],
                'kondisi_instalasi'  => $dataPendukung['kondisi_instalasi'],
                'kondisi_cuaca'      => $dataPendukung['kondisi_cuaca'],
            ]);
        } catch (ConnectionException $e) {
            return $this->errorResponse(
                'Layanan AI Prediksi Panen tidak tersedia. Pastikan server Python FastAPI (port 8001) sedang berjalan.',
                503
            );
        }

        if ($aiResponse->failed()) {
            $detail = $aiResponse->json('detail') ?? 'Layanan AI mengembalikan error.';
            return $this->errorResponse(
                is_array($detail) ? implode('; ', array_column($detail, 'msg')) : (string) $detail,
                $aiResponse->status() >= 500 ? 502 : 422
            );
        }

        $aiData      = $aiResponse->json();
        $sisaHari    = max(0, (int) ($aiData['sisa_hari_panen'] ?? 0));
        $batasBawah  = max(0, (int) ($aiData['batas_bawah_hari'] ?? max(0, $sisaHari - 2)));
        $batasAtas   = max($batasBawah, (int) ($aiData['batas_atas_hari'] ?? ($sisaHari + 2)));
        $totalUmur   = (int) ($aiData['estimasi_total_umur'] ?? ($umurHari + $sisaHari));
        $statusAi    = (string) ($aiData['status_kesiapan'] ?? 'Belum Siap');
        $keterangan  = (string) ($aiData['keterangan'] ?? '');

        // Map status AI ke konstanta model secara konsisten
        $statusLower = strtolower($statusAi);
        if (str_contains($statusLower, 'mendekati')) {
            $statusKesiapan = PrediksiPanen::STATUS_MENDEKATI_SIAP;
        } elseif ((str_contains($statusLower, 'siap') && !str_contains($statusLower, 'belum')) || str_contains($statusLower, 'segera')) {
            $statusKesiapan = PrediksiPanen::STATUS_SIAP;
        } elseif ($sisaHari <= 2 || $batasBawah === 0) {
            $statusKesiapan = PrediksiPanen::STATUS_SIAP;
        } elseif ($sisaHari <= 7) {
            $statusKesiapan = PrediksiPanen::STATUS_MENDEKATI_SIAP;
        } else {
            $statusKesiapan = PrediksiPanen::STATUS_BELUM_SIAP;
        }

        $mulai   = Carbon::today()->addDays($batasBawah)->toDateString();
        $selesai = Carbon::today()->addDays($batasAtas)->toDateString();

        // ── Simpan / perbarui hasil prediksi ──────────────────────────────
        // Hapus prediksi lama lalu buat baru (tabel tidak punya updated_at)
        PrediksiPanen::where('id_pengelolaan', $batch->id_pengelolaan)->delete();
        $prediksi = PrediksiPanen::create([
            'id_pengelolaan'            => $batch->id_pengelolaan,
            'status_kesiapan'           => $statusKesiapan,
            'perkiraan_tanggal_mulai'   => $mulai,
            'perkiraan_tanggal_selesai' => $selesai,
            'nilai_prediksi'            => round($batch->jumlah_tanaman * 0.20, 2),
            'created_at'                => Carbon::now(),
        ]);

        return $this->successResponse([
            'prediksi' => [
                'sisa_hari_panen'           => $sisaHari,
                'batas_bawah_hari'          => $batasBawah,
                'batas_atas_hari'           => $batasAtas,
                'estimasi_total_umur'       => $totalUmur,
                'rentang_panen'             => $aiData['rentang_panen'] ?? ($batasBawah . ' - ' . $batasAtas . ' hari'),
                'status_kesiapan'           => $statusAi,
                'status_kesiapan_kode'      => $statusKesiapan,
                'keterangan'                => $keterangan,
                'perkiraan_tanggal_mulai'   => $mulai,
                'perkiraan_tanggal_selesai' => $selesai,
                'algoritma'                 => 'Gradient Boosting Regressor',
            ],
            'data_pendukung' => $dataPendukung,
        ], 'Prediksi kesiapan panen berhasil didapatkan.');
    }

    /**
     * Extract and normalize all 8 AI model input features from the batch's cultivation record.
     * Fields: kondisi_tanaman, kondisi_air_nutrisi (ppm), kondisi_instalasi,
     *         kondisi_lingkungan (suhu + cuaca from pembudidaya's own input), nilai_ph, jumlah_tanaman.
     */
    private function ekstrakDataBatch(\App\Models\Pengelolaan $batch, int $umurHari): array
    {
        $kondisiLingkungan = (string) ($batch->kondisi_lingkungan ?? '');
        $kondisiTanamanRaw = (string) ($batch->kondisi_tanaman ?? '');
        $kondisiInstalasi  = (string) ($batch->kondisi_instalasi ?? '');
        $kondisiAirNutrisi = (string) ($batch->kondisi_air_nutrisi ?? '');

        // ── PPM: ekstrak angka (atau rata-rata rentang) dari kondisi_air_nutrisi ─
        $nilaiPpm = 700;
        if (preg_match('/(\d{1,2}[.,]\d{3}|\d{3,4})\s*(?:ppm)?\s*(?:-|–|—|s\/d|sd|sampai)\s*(\d{1,2}[.,]\d{3}|\d{3,4})\s*(?:ppm)?/i', $kondisiAirNutrisi, $mr)) {
            $a = (int) str_replace(['.', ','], '', $mr[1]);
            $b = (int) str_replace(['.', ','], '', $mr[2]);
            $nilaiPpm = (int) round(($a + $b) / 2);
        } elseif (preg_match('/(\d{1,2}[.,]\d{3}|\d{3,4})\s*(?:ppm)?/i', $kondisiAirNutrisi, $m)) {
            $nilaiPpm = (int) str_replace(['.', ','], '', $m[1]);
        }
        $nilaiPpm = max(200, min(1500, $nilaiPpm));

        // ── Suhu: ekstrak dari kondisi_lingkungan (dengan atau tanpa °C) ───
        $suhu = 28.0;
        $lingTanpaMetrikLain = preg_replace('/(?:kelembaban|kelembapan|rh|dli)\s*[:=]?\s*[\d.,]+\s*%?/i', '', $kondisiLingkungan) ?? $kondisiLingkungan;
        if (preg_match('/suhu\s*[:=]?\s*([\d]+(?:[.,]\d+)?)\s*(?:°\s*C|C)?/i', $kondisiLingkungan, $ms)) {
            $suhu = (float) str_replace(',', '.', $ms[1]);
        } elseif (preg_match('/([\d]+(?:[.,]\d+)?)\s*°\s*C/i', $kondisiLingkungan, $ms)) {
            $suhu = (float) str_replace(',', '.', $ms[1]);
        } elseif (preg_match('/([\d]+(?:[.,]\d+)?)\s*C\b/i', $kondisiLingkungan, $ms)) {
            $suhu = (float) str_replace(',', '.', $ms[1]);
        } elseif (preg_match('/\b(1[5-9]|[23]\d|40)(?:[.,]\d+)?\b(?!\s*%)/', $lingTanpaMetrikLain, $ms)) {
            $suhu = (float) str_replace(',', '.', $ms[0]);
        }
        $suhu = max(15.0, min(40.0, $suhu));

        // ── Kondisi cuaca: ekstrak dari kondisi_lingkungan (inputan pembudidaya) ─
        $ling = strtolower($kondisiLingkungan);
        if (str_contains($ling, 'hujan') || str_contains($ling, 'gerimis') || str_contains($ling, 'badai')) {
            $kondisiCuaca = 'hujan';
        } elseif (str_contains($ling, 'mendung')) {
            $kondisiCuaca = 'mendung';
        } elseif (str_contains($ling, 'berawan') || str_contains($ling, 'awan')) {
            $kondisiCuaca = 'berawan';
        } else {
            $kondisiCuaca = 'cerah';
        }

        // ── Kondisi tanaman: normalisasi ke enum model ─────────────────────
        $tanamanLower = strtolower($kondisiTanamanRaw);
        if (str_contains($tanamanLower, 'kuning') || str_contains($tanamanLower, 'menguning')) {
            $kondisiTanaman = 'daun_menguning';
        } elseif (str_contains($tanamanLower, 'lambat') || str_contains($tanamanLower, 'terhambat') || str_contains($tanamanLower, 'kerdil')) {
            $kondisiTanaman = 'pertumbuhan_lambat';
        } elseif (str_contains($tanamanLower, 'layu')) {
            $kondisiTanaman = 'layu';
        } elseif (str_contains($tanamanLower, 'kutilang') || str_contains($tanamanLower, 'etiolasi')) {
            $kondisiTanaman = 'kutilang';
        } else {
            $kondisiTanaman = 'sehat';
        }

        // ── Kondisi instalasi: normalisasi ke enum model ───────────────────
        $instalLower = strtolower($kondisiInstalasi);
        if (str_contains($instalLower, 'rusak') || str_contains($instalLower, 'bocor') || str_contains($instalLower, 'patah') || str_contains($instalLower, 'mati')) {
            $kondisiInstalasiNorm = 'rusak';
        } elseif (str_contains($instalLower, 'terganggu') || str_contains($instalLower, 'gangguan') || str_contains($instalLower, 'tersumbat') || str_contains($instalLower, 'mampet')) {
            $kondisiInstalasiNorm = 'terganggu';
        } else {
            $kondisiInstalasiNorm = 'normal';
        }

        // ── Nilai pH ───────────────────────────────────────────────────────
        $nilaiPh = (float) ($batch->nilai_ph ?? 6.2);
        $nilaiPh = max(4.0, min(8.0, $nilaiPh));

        // ── Jumlah tanaman (clamp sesuai batas model 1..500) ───────────────
        $jumlahAsli = (int) ($batch->jumlah_tanaman ?? 100);
        $jumlahModel = max(1, min(500, $jumlahAsli));

        // ── Umur tanaman (clamp sesuai range model 21..55) ─────────────────
        $umurModel = max(21, min(55, $umurHari));

        return [
            'umur_tanaman_hari'        => $umurModel,
            'umur_tanaman_hari_asli'   => $umurHari,
            'jumlah_tanaman'           => $jumlahModel,
            'jumlah_tanaman_asli'      => $jumlahAsli,
            'nilai_ppm'                => $nilaiPpm,
            'nilai_ph'                 => $nilaiPh,
            'suhu'                     => $suhu,
            'kondisi_tanaman'          => $kondisiTanaman,
            'kondisi_tanaman_asli'     => $kondisiTanamanRaw,
            'kondisi_instalasi'        => $kondisiInstalasiNorm,
            'kondisi_instalasi_asli'   => $kondisiInstalasi,
            'kondisi_cuaca'            => $kondisiCuaca,
            'kondisi_lingkungan_asli'  => $kondisiLingkungan,
            'kondisi_air_nutrisi_asli' => $kondisiAirNutrisi,
            'kode_pengelolaan'         => $batch->kode_pengelolaan,
            'tanggal_tanam'            => $batch->tanggal_tanam?->format('Y-m-d'),
        ];
    }

    /**
     * Get real-time market demand forecast (Training dataset + real DB purchase transactions -> Linear Regression 3-month recursive)
     */
    public function permintaan(Request $request): JsonResponse
    {
        $userId = $request->user()->id_pengguna;
        $aiUrl = rtrim((string) config('services.ai.url', 'http://127.0.0.1:8001'), '/');

        try {
            $healthRes = Http::timeout(8)->get($aiUrl . '/predict-pasar/health');
        } catch (ConnectionException $e) {
            return $this->errorResponse(
                'Layanan AI Prediksi Pasar tidak tersedia. Pastikan server Python FastAPI (port 8001) sedang berjalan.',
                503
            );
        }

        if ($healthRes->failed()) {
            return $this->errorResponse('Gagal terhubung ke layanan AI Prediksi Pasar.', 502);
        }

        $healthData = $healthRes->json();
        $trainingHistoris = $healthData['historis_bulanan'] ?? [];

        if (empty($trainingHistoris)) {
            $evalFile = base_path('selasi-ai/model_pasar_eval.json');
            if (is_file($evalFile)) {
                $evalJson = json_decode((string) file_get_contents($evalFile), true);
                $trainingHistoris = $evalJson['historis_bulanan'] ?? [];
            }
        }

        [$mergedHistoris, $sumberData] = $this->buildCombinedMonthlyHistory($userId, $trainingHistoris);

        if ($mergedHistoris->count() < 3) {
            return $this->errorResponse(
                'Minimal diperlukan 3 bulan data historis untuk melakukan prediksi Linear Regression (lag_1, lag_2, lag_3).',
                422
            );
        }

        $lastThree = $mergedHistoris->slice(-3)->values();
        $lagValues = $lastThree->map(fn($r) => (float) $r['total_penjualan_kg'])->all();
        $lastPeriod = $lastThree->last()['periode'];

        try {
            $response = Http::timeout(10)->post($aiUrl . '/predict-pasar', [
                'historis'    => $lagValues,
                'last_period' => $lastPeriod,
            ]);
        } catch (ConnectionException $e) {
            return $this->errorResponse(
                'Layanan AI Prediksi Pasar tidak tersedia. Pastikan server Python FastAPI (port 8001) sedang berjalan.',
                503
            );
        }

        if ($response->failed()) {
            $detail = $response->json('detail') ?? 'Gagal memproses prediksi pada layanan AI.';
            return $this->errorResponse($detail, $response->status() >= 400 ? $response->status() : 502);
        }

        $aiData = $response->json();
        $prediksiList = $aiData['prediksi'] ?? [];
        $lastActual = $mergedHistoris->last();

        app(NotificationReminderService::class)->notifyMonthlyMarketPrediction(
            $userId,
            $prediksiList,
            $lastPeriod
        );

        return $this->successResponse([
            'insufficient_data' => false,
            'historis'          => $mergedHistoris->values(),
            'prediksi'          => $prediksiList,
            'ringkasan'         => [
                'bulan_terakhir_aktual' => $lastActual,
                'prediksi_bulan_1'      => $prediksiList[0] ?? null,
                'prediksi_bulan_2'      => $prediksiList[1] ?? null,
                'prediksi_bulan_3'      => $prediksiList[2] ?? null,
            ],
            'model_info'        => [
                'algoritma'          => $aiData['algoritma'] ?? 'Linear Regression',
                'fitur'              => $aiData['fitur'] ?? ['lag_1', 'lag_2', 'lag_3'],
                'horizon_bulan'      => $aiData['horizon_bulan'] ?? 3,
                'satuan'             => $aiData['satuan'] ?? 'kg',
                'last_data_date'     => $lastPeriod,
                'last_training_date' => $aiData['training_info']['last_training_date'] ?? null,
                'status'             => 'Aktif (Terhubung FastAPI)',
                'sumber_data'        => $sumberData,
            ],
            'evaluasi'          => $aiData['evaluasi'] ?? [],
        ], 'Prediksi permintaan pasar berhasil diambil.');
    }

    /**
     * Get monthly aggregated historical sales (training + database)
     */
    public function riwayatPermintaan(Request $request): JsonResponse
    {
        $userId = $request->user()->id_pengguna;
        $aiUrl = rtrim((string) config('services.ai.url', 'http://127.0.0.1:8001'), '/');

        $trainingHistoris = [];
        try {
            $healthRes = Http::timeout(5)->get($aiUrl . '/predict-pasar/health');
            if ($healthRes->successful()) {
                $trainingHistoris = $healthRes->json('historis_bulanan') ?? [];
            }
        } catch (ConnectionException $e) {
            // Abaikan jika AI offline, tetap lanjut baca file evaluasi / data DB
        }

        if (empty($trainingHistoris)) {
            $evalFile = base_path('selasi-ai/model_pasar_eval.json');
            if (is_file($evalFile)) {
                $evalJson = json_decode((string) file_get_contents($evalFile), true);
                $trainingHistoris = $evalJson['historis_bulanan'] ?? [];
            }
        }

        [$mergedHistoris, $sumberData] = $this->buildCombinedMonthlyHistory($userId, $trainingHistoris);

        return $this->successResponse([
            'sumber_data' => $sumberData,
            'total_bulan' => $mergedHistoris->count(),
            'historis'    => $mergedHistoris->values(),
        ], 'Riwayat penjualan bulanan berhasil diambil.');
    }

    /**
     * Get model evaluation metrics from FastAPI
     */
    public function evaluasiPermintaan(): JsonResponse
    {
        $aiUrl = rtrim((string) config('services.ai.url', 'http://127.0.0.1:8001'), '/');

        try {
            $response = Http::timeout(8)->get($aiUrl . '/predict-pasar/health');
        } catch (ConnectionException $e) {
            return $this->errorResponse(
                'Layanan AI Prediksi Pasar tidak tersedia (port 8001).',
                503
            );
        }

        if ($response->failed()) {
            return $this->errorResponse('Gagal mengambil evaluasi model dari layanan AI.', 502);
        }

        return $this->successResponse($response->json(), 'Evaluasi model prediksi pasar berhasil diambil.');
    }

    /**
     * Combine monthly training dataset history with real completed purchase transactions from database.
     *
     * @return array{0: Collection, 1: string}
     */
    private function buildCombinedMonthlyHistory(int $userId, array $trainingHistoris): array
    {
        $merged = [];

        foreach ($trainingHistoris as $row) {
            $periode = $row['periode'] ?? null;
            if (!$periode) {
                continue;
            }
            $merged[$periode] = [
                'periode'            => $periode,
                'total_penjualan_kg' => round((float) ($row['total_penjualan_kg'] ?? 0), 2),
                'jumlah_transaksi'   => (int) ($row['jumlah_transaksi'] ?? 0),
                'sumber'             => 'Dataset Training',
            ];
        }

        $dbMonthly = $this->queryMonthlySales($userId);
        if ($dbMonthly->isEmpty()) {
            $dbMonthly = $this->queryMonthlySales(null);
        }

        $hasDbData = $dbMonthly->isNotEmpty();

        foreach ($dbMonthly as $row) {
            $periode = $row->periode;
            $dbKg = round((float) $row->total_penjualan_kg, 2);
            $dbTrx = (int) $row->jumlah_transaksi;

            if (isset($merged[$periode])) {
                $merged[$periode]['total_penjualan_kg'] = round($merged[$periode]['total_penjualan_kg'] + $dbKg, 2);
                $merged[$periode]['jumlah_transaksi'] += $dbTrx;
                $merged[$periode]['sumber'] = 'Dataset Training + Transaksi Pembelian';
            } else {
                $merged[$periode] = [
                    'periode'            => $periode,
                    'total_penjualan_kg' => $dbKg,
                    'jumlah_transaksi'   => $dbTrx,
                    'sumber'             => 'Transaksi Pembelian',
                ];
            }
        }

        ksort($merged);

        $sumberLabel = $hasDbData
            ? 'Dataset Training + Riwayat Transaksi Pembelian (Database)'
            : 'Dataset Training (dataset_pasar_new.csv)';

        return [collect(array_values($merged)), $sumberLabel];
    }

    private function queryMonthlySales(?int $userId): Collection
    {
        $query = DB::table('detail_pesanan')
            ->join('pesanan', 'detail_pesanan.id_pesanan', '=', 'pesanan.id_pesanan')
            ->leftJoin('produk', 'detail_pesanan.id_produk', '=', 'produk.id_produk')
            ->where('pesanan.status_pesanan', Pesanan::STATUS_SELESAI);

        if ($userId !== null) {
            $query->where(function ($q) use ($userId) {
                $q->where('detail_pesanan.id_pembudidaya_snapshot', $userId)
                    ->orWhere('produk.id_pembudidaya', $userId);
            });
        }

        return $query
            ->selectRaw("DATE_FORMAT(pesanan.tanggal_pesanan, '%Y-%m') as periode, SUM(detail_pesanan.jumlah) as total_penjualan_kg, COUNT(DISTINCT pesanan.id_pesanan) as jumlah_transaksi")
            ->groupBy('periode')
            ->orderBy('periode', 'asc')
            ->get();
    }
}
