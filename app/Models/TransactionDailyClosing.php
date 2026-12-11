<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Znck\Eloquent\Traits\BelongsToThrough;

/**
 * Agregat HARIAN alur baru. Lihat .agents/agregasi_rekap.md §3, §4, §10.1.
 *
 * ⚠️ Enam kolom di tabel ini GENERATED STORED dan TIDAK BISA DITULIS:
 * `do11`, `titipan9`, `debit`, `kredit`, `tunai`, `selisih`. Mereka sengaja
 * TIDAK dimasukkan ke $fillable — MySQL akan menolak penulisannya (error 1906),
 * dan tabel lama membuat jebakan ini dengan mencantumkannya di $fillable.
 */
class TransactionDailyClosing extends Model
{
    use HasFactory, BelongsToThrough;

    /**
     * Kolom yang dihitung aplikasi dari tabel SUMBER saat pengesahan.
     * Sifatnya cache: selalu bisa dihitung ulang, dan harus bisa diverifikasi
     * ulang terhadap sumbernya.
     */
    public const KOLOM_TURUNAN = [
        'drop', 'storting',
        'storting_month1', 'storting_month2', 'storting_ccm',
        'storting_cm', 'storting_mb', 'storting_ml',
        'pemutihan',
    ];

    /**
     * Input manusia — sumber kebenaran sendiri, tidak diturunkan dari mana pun.
     * Justru karena itu WAJIB ikut beku saat dikunci: mengunci tabel sumber
     * tidak membekukan kolom-kolom ini, padahal kasbon & transport masuk ke
     * rumus tunai.
     */
    public const KOLOM_MANUAL = [
        'kasbon', 'transport', 'keluar', 'target', 'target_on',
        'target_source', 'setoran_tunai', 'setoran_transfer', 'setoran_katrol',
    ];

    /** Asal-usul angka target. Lihat §5.3. */
    public const TARGET_RANTAI = 'rantai';
    public const TARGET_RECOUNT = 'recount';
    public const TARGET_MANUAL = 'manual';

    protected $fillable = [
        'transaction_loan_officer_grouping_id',
        'date',
        ...self::KOLOM_TURUNAN,
        ...self::KOLOM_MANUAL,
        'kepala_approval_at', 'kepala_approval_user',
        'kasir_lock_at', 'kasir_lock_user',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'target_on' => 'date:Y-m-d',
        'kepala_approval_at' => 'datetime',
        'kasir_lock_at' => 'datetime',
        'setoran_tunai' => 'integer',
        'setoran_transfer' => 'integer',
        'setoran_katrol' => 'integer',
    ];

    public function loan_officer_grouping()
    {
        return $this->belongsTo(
            TransactionLoanOfficerGrouping::class,
            'transaction_loan_officer_grouping_id',
            'id'
        );
    }

    public function branch()
    {
        return $this->belongsToThrough(Branch::class, TransactionLoanOfficerGrouping::class);
    }

    public function kepala()
    {
        return $this->belongsTo(Employee::class, 'kepala_approval_user', 'id');
    }

    public function kasir()
    {
        return $this->belongsTo(Employee::class, 'kasir_lock_user', 'id');
    }

    /** Terkunci = seluruh baris ini + sumbernya di tanggal itu beku. */
    public function terkunci(): bool
    {
        return $this->kasir_lock_at !== null;
    }

    public function sudahDisetujuiKepala(): bool
    {
        return $this->kepala_approval_at !== null;
    }


    /**
     * Baris pertama yang lahir di suatu bulan (lewat jalur mana pun: input, cek KM,
     * target D+7, rombak resort) melengkapi sebulan penuh untuk kantornya. Pengganti
     * job closing:generate yang tidak pernah jalan karena VPS tanpa cron.
     */
    protected static function booted(): void
    {
        static::created(function (self $baris) {
            $branchId = TransactionLoanOfficerGrouping::whereKey($baris->transaction_loan_officer_grouping_id)->value('branch_id');
            if ($branchId) {
                self::lengkapiBulan($baris->date, (int) $branchId);
            }
        });
    }

    /** Bangkitkan sebulan untuk satu kantor kalau barisnya di hari kerja belum lengkap. */
    public static function lengkapiBulan($periode, int $branchId): int
    {
        $tanggal = WorkDay::hariKerjaBulan($periode)->map->toDateString()->all();
        $gids = TransactionLoanOfficerGrouping::where('branch_id', $branchId)->pluck('id');
        $ada = self::whereIn('transaction_loan_officer_grouping_id', $gids)->whereIn('date', $tanggal)->count();

        return $ada < $gids->count() * count($tanggal) ? self::bangkitkanBulan($periode, $branchId) : 0;
    }

    /**
     * Baris harian nol untuk semua kelompok x semua hari kerja bulan itu, hanya kantor
     * alur baru yang mulainya sudah tiba. insertOrIgnore massal: baris yang ada (unik
     * grouping+date) tidak disentuh, termasuk yang terkunci; tanpa event model.
     *
     * @return int jumlah baris baru
     */
    public static function bangkitkanBulan($periode, ?int $branchId = null): int
    {
        $periode = \Carbon\Carbon::parse($periode)->startOfMonth();
        $tanggal = WorkDay::hariKerjaBulan($periode)->map->toDateString()->all();
        $gids = TransactionLoanOfficerGrouping::query()
            ->join('branches as b', 'b.id', '=', 'transaction_loan_officer_groupings.branch_id')
            ->whereNotNull('b.mulai_pendataan_baru')
            ->where('b.mulai_pendataan_baru', '<=', $periode->copy()->endOfMonth()->toDateString())
            ->when($branchId, fn($q) => $q->where('b.id', $branchId))
            ->pluck('transaction_loan_officer_groupings.id');

        $sekarang = now();
        $baru = 0;
        foreach ($gids->chunk(100) as $potong) {
            $isi = [];
            foreach ($potong as $g) {
                foreach ($tanggal as $t) {
                    $isi[] = ['transaction_loan_officer_grouping_id' => $g, 'date' => $t, 'created_at' => $sekarang, 'updated_at' => $sekarang];
                }
            }
            $baru += \Illuminate\Support\Facades\DB::table('transaction_daily_closings')->insertOrIgnore($isi);
        }

        return $baru;
    }

    public function scopeTerkunci($query)
    {
        return $query->whereNotNull('kasir_lock_at');
    }

    public function scopeBelumTerkunci($query)
    {
        return $query->whereNull('kasir_lock_at');
    }
}
