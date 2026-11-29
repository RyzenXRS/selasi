<?php

namespace App\Services;

use App\Models\Notifikasi;
use App\Models\Pengelolaan;
use App\Models\Pengguna;
use App\Models\PerpindahanFase;
use App\Models\PrediksiPanen;
use App\Models\ToDo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class NotificationReminderService
{
    /**
     * Sinkronisasi notifikasi pengingat harian/bulanan untuk satu pembudidaya.
     */
    public function syncForCultivator(int $userId): void
    {
        $today = Carbon::today();

        $this->syncPhaseReminders($userId, $today);
        $this->syncTodoReminders($userId, $today);
        $this->syncHarvestWindowReminders($userId, $today);
        $this->syncMonthlyMarketReminder($userId, $today);
    }

    /**
     * Sinkronisasi untuk seluruh pembudidaya (dipakai oleh Artisan command).
     */
    public function syncAll(): int
    {
        $cultivatorIds = Pengguna::whereIn('peran', ['PEMBUDIDAYA', 'pembudidaya', 'cultivator'])
            ->pluck('id_pengguna');

        foreach ($cultivatorIds as $id) {
            $this->syncForCultivator((int) $id);
        }

        return $cultivatorIds->count();
    }

    /**
     * Buat notifikasi prediksi pasar bulanan (maksimal 1x per bulan per pembudidaya).
     */
    public function notifyMonthlyMarketPrediction(int $userId, array $prediksiList, ?string $lastPeriod = null): void
    {
        if (empty($prediksiList)) {
            return;
        }

        $now = Carbon::now();
        $alreadyExists = Notifikasi::where('id_pengguna', $userId)
            ->where('jenis_notifikasi', Notifikasi::JENIS_PREDIKSI_PASAR)
            ->whereYear('waktu_notifikasi', $now->year)
            ->whereMonth('waktu_notifikasi', $now->month)
            ->exists();

        if ($alreadyExists) {
            return;
        }

        $ringkas = collect($prediksiList)
            ->take(3)
            ->map(function ($item, $idx) {
                $periode = $item['periode'] ?? ('Bulan +' . ($idx + 1));
                $kg = (int) round((float) ($item['prediksi_penjualan_kg'] ?? 0));
                return "{$periode}: {$kg} kg";
            })
            ->implode(', ');

        Notifikasi::create([
            'id_pengguna'      => $userId,
            'id_pengelolaan'   => null,
            'jenis_notifikasi' => Notifikasi::JENIS_PREDIKSI_PASAR,
            'isi_notifikasi'   => "Pembaruan AI Prediksi Pasar bulan ini ({$now->translatedFormat('F Y')}): perkiraan permintaan 3 bulan ke depan — {$ringkas}.",
            'status_dibaca'    => false,
            'waktu_notifikasi' => $now,
        ]);
    }

    private function syncPhaseReminders(int $userId, Carbon $today): void
    {
        $todayStr = $today->toDateString();

        $phasesToday = PerpindahanFase::with(['pengelolaan', 'fase'])
            ->whereHas('pengelolaan', function ($q) use ($userId) {
                $q->where('id_pembudidaya', $userId)
                  ->where('status', Pengelolaan::STATUS_AKTIF);
            })
            ->where(function ($q) use ($todayStr) {
                $q->whereDate('tanggal_mulai', $todayStr)
                  ->orWhereDate('tanggal_selesai', $todayStr);
            })
            ->get();

        foreach ($phasesToday as $phase) {
            $batch = $phase->pengelolaan;
            if (!$batch) {
                continue;
            }

            if ($this->existsToday($userId, $batch->id_pengelolaan, Notifikasi::JENIS_PENGINGAT_FASE, $today)) {
                continue;
            }

            $namaFase = $phase->fase?->nama_fase ?? 'fase berikutnya';
            $isHariSelesai = $phase->tanggal_selesai && $phase->tanggal_selesai->toDateString() === $todayStr;
            $pesan = $isHariSelesai
                ? "Hari-H pindah fase! Batch {$batch->kode_pengelolaan} dijadwalkan menyelesaikan fase {$namaFase} hari ini ({$today->format('d/m/Y')}). Segera periksa dan lanjutkan ke fase berikutnya."
                : "Hari-H pindah fase! Batch {$batch->kode_pengelolaan} memasuki fase {$namaFase} hari ini ({$today->format('d/m/Y')}).";

            Notifikasi::create([
                'id_pengguna'      => $userId,
                'id_pengelolaan'   => $batch->id_pengelolaan,
                'jenis_notifikasi' => Notifikasi::JENIS_PENGINGAT_FASE,
                'isi_notifikasi'   => $pesan,
                'status_dibaca'    => false,
                'waktu_notifikasi' => Carbon::now(),
            ]);
        }
    }

    private function syncTodoReminders(int $userId, Carbon $today): void
    {
        if ($this->existsToday($userId, null, Notifikasi::JENIS_PENGINGAT_TODO, $today)) {
            return;
        }

        $pendingTodos = ToDo::where('id_pembudidaya', $userId)
            ->where('status', false)
            ->whereDate('tanggal_tugas', '<=', $today->toDateString())
            ->orderBy('tanggal_tugas', 'asc')
            ->get();

        if ($pendingTodos->isEmpty()) {
            return;
        }

        $daftar = $pendingTodos->take(3)->pluck('nama_tugas')->implode(', ');
        $sisa = $pendingTodos->count() > 3 ? ' (+' . ($pendingTodos->count() - 3) . ' lainnya)' : '';

        Notifikasi::create([
            'id_pengguna'      => $userId,
            'id_pengelolaan'   => $pendingTodos->first()->id_pengelolaan,
            'jenis_notifikasi' => Notifikasi::JENIS_PENGINGAT_TODO,
            'isi_notifikasi'   => "Pengingat To-Do harian: ada {$pendingTodos->count()} tugas yang perlu dikerjakan hari ini ({$daftar}{$sisa}).",
            'status_dibaca'    => false,
            'waktu_notifikasi' => Carbon::now(),
        ]);
    }

    private function syncHarvestWindowReminders(int $userId, Carbon $today): void
    {
        $todayStr = $today->toDateString();

        $prediksiList = PrediksiPanen::with('pengelolaan')
            ->whereHas('pengelolaan', function ($q) use ($userId) {
                $q->where('id_pembudidaya', $userId)
                  ->where('status', Pengelolaan::STATUS_AKTIF);
            })
            ->whereDate('perkiraan_tanggal_mulai', '<=', $todayStr)
            ->whereDate('perkiraan_tanggal_selesai', '>=', $todayStr)
            ->get();

        foreach ($prediksiList as $pred) {
            $batch = $pred->pengelolaan;
            if (!$batch) {
                continue;
            }

            if ($this->existsToday($userId, $batch->id_pengelolaan, Notifikasi::JENIS_PREDIKSI_PANEN, $today)) {
                continue;
            }

            $mulai = $pred->perkiraan_tanggal_mulai?->format('d/m/Y') ?? '-';
            $selesai = $pred->perkiraan_tanggal_selesai?->format('d/m/Y') ?? '-';
            $estimasi = $pred->nilai_prediksi !== null ? " Estimasi hasil: {$pred->nilai_prediksi} kg." : '';

            Notifikasi::create([
                'id_pengguna'      => $userId,
                'id_pengelolaan'   => $batch->id_pengelolaan,
                'jenis_notifikasi' => Notifikasi::JENIS_PREDIKSI_PANEN,
                'isi_notifikasi'   => "Pengingat Panen AI: Batch {$batch->kode_pengelolaan} berada dalam rentang perkiraan panen ({$mulai} s/d {$selesai}).{$estimasi} Segera periksa kesiapan panen hari ini.",
                'status_dibaca'    => false,
                'waktu_notifikasi' => Carbon::now(),
            ]);
        }
    }

    private function syncMonthlyMarketReminder(int $userId, Carbon $today): void
    {
        $alreadyExists = Notifikasi::where('id_pengguna', $userId)
            ->where('jenis_notifikasi', Notifikasi::JENIS_PREDIKSI_PASAR)
            ->whereYear('waktu_notifikasi', $today->year)
            ->whereMonth('waktu_notifikasi', $today->month)
            ->exists();

        if ($alreadyExists) {
            return;
        }

        $evalFile = base_path('selasi-ai/model_pasar_eval.json');
        if (!is_file($evalFile)) {
            return;
        }

        $evalJson = json_decode((string) file_get_contents($evalFile), true);
        $trainingHistoris = $evalJson['historis_bulanan'] ?? [];
        if (count($trainingHistoris) < 3) {
            return;
        }

        $merged = [];
        foreach ($trainingHistoris as $row) {
            if (!empty($row['periode'])) {
                $merged[$row['periode']] = (float) ($row['total_penjualan_kg'] ?? 0);
            }
        }

        $dbMonthly = DB::table('detail_pesanan')
            ->join('pesanan', 'detail_pesanan.id_pesanan', '=', 'pesanan.id_pesanan')
            ->join('produk', 'detail_pesanan.id_produk', '=', 'produk.id_produk')
            ->where('pesanan.status_pesanan', 'SELESAI')
            ->where('produk.id_pembudidaya', $userId)
            ->selectRaw("DATE_FORMAT(pesanan.tanggal_pesanan, '%Y-%m') as periode, SUM(detail_pesanan.jumlah) as total_kg")
            ->groupBy('periode')
            ->orderBy('periode', 'asc')
            ->get();

        foreach ($dbMonthly as $row) {
            $merged[$row->periode] = ($merged[$row->periode] ?? 0) + (float) $row->total_kg;
        }

        ksort($merged);
        if (count($merged) < 3) {
            return;
        }

        $lastThreeValues = array_values(array_slice($merged, -3));
        $lastPeriod = array_key_last($merged);
        $aiUrl = rtrim((string) config('services.ai.url', 'http://127.0.0.1:8001'), '/');

        try {
            $res = Http::timeout(3)->post($aiUrl . '/predict-pasar', [
                'historis'    => $lastThreeValues,
                'last_period' => $lastPeriod,
            ]);

            if ($res->successful()) {
                $prediksiList = $res->json('prediksi') ?? [];
                $this->notifyMonthlyMarketPrediction($userId, $prediksiList, $lastPeriod);
            }
        } catch (\Throwable $e) {
            // Abaikan jika FastAPI sedang offline agar daftar notifikasi tetap cepat terbuka
        }
    }

    private function existsToday(int $userId, ?int $pengelolaanId, string $jenis, Carbon $today): bool
    {
        $query = Notifikasi::where('id_pengguna', $userId)
            ->where('jenis_notifikasi', $jenis)
            ->whereDate('waktu_notifikasi', $today->toDateString());

        if ($pengelolaanId !== null) {
            $query->where('id_pengelolaan', $pengelolaanId);
        }

        return $query->exists();
    }
}
