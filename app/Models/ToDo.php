<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ToDo extends Model
{
    protected $table = 'to_do';
    protected $primaryKey = 'id_todo';
    public $timestamps = false;

    protected $fillable = [
        'id_pembudidaya',
        'id_pengelolaan',
        'nama_tugas',
        'tanggal_tugas',
        'status',
        'created_at',
    ];

    protected $casts = [
        'tanggal_tugas' => 'date',
        'status'        => 'boolean',
        'created_at'    => 'datetime',
    ];

    public function pembudidaya(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'id_pembudidaya', 'id_pengguna');
    }

    public function pengelolaan(): BelongsTo
    {
        return $this->belongsTo(Pengelolaan::class, 'id_pengelolaan', 'id_pengelolaan');
    }

    /**
     * Salin daftar kegiatan dari hari aktif terakhir ke hari ini dengan status belum selesai,
     * agar daftar kegiatan harian berlanjut tanpa mengubah riwayat centang hari sebelumnya.
     */
    public static function ensureDailyTasksForDate(int $userId, Carbon $date): void
    {
        if (!$date->isSameDay(Carbon::today())) {
            return;
        }

        $dateStr = $date->toDateString();

        DB::transaction(function () use ($userId, $dateStr) {
            $alreadyHasToday = self::where('id_pembudidaya', $userId)
                ->whereDate('tanggal_tugas', $dateStr)
                ->exists();

            if ($alreadyHasToday) {
                return;
            }

            $latestDate = self::where('id_pembudidaya', $userId)
                ->whereDate('tanggal_tugas', '<', $dateStr)
                ->max('tanggal_tugas');

            if (!$latestDate) {
                return;
            }

            $previousTasks = self::where('id_pembudidaya', $userId)
                ->whereDate('tanggal_tugas', Carbon::parse($latestDate)->toDateString())
                ->orderBy('id_todo', 'asc')
                ->get();

            $now = Carbon::now();
            foreach ($previousTasks as $prev) {
                self::create([
                    'id_pembudidaya' => $userId,
                    'id_pengelolaan' => $prev->id_pengelolaan,
                    'nama_tugas'     => $prev->nama_tugas,
                    'tanggal_tugas'  => $dateStr,
                    'status'         => false,
                    'created_at'     => $now,
                ]);
            }
        });
    }
}
