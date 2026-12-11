<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Jejak buka-tutup gembok. Lihat .agents/agregasi_rekap.md §3.6, §4.7.
 *
 * `tunai_sebelum`/`tunai_sesudah` bukan hiasan: `tunai` adalah generated column
 * yang tidak pernah tersimpan, jadi begitu kunci dibuka dan inputnya diubah,
 * angka yang dulu ditandatangani kasir hilang permanen. Tabel ini satu-satunya
 * tempat angka itu bisa ditemukan lagi.
 */
class TransactionLockHistory extends Model
{
    use HasFactory;

    public const AKSI_KUNCI = 'kunci';
    public const AKSI_BUKA = 'buka';
    /** Baris bulanan yang sudah diteken ditulis ulang karena koreksi hari lampau. */
    public const AKSI_PERBARUI = 'perbarui';
    /** Target hari itu dikoreksi tangan saat Ceklist Kepala (rantai putus). */
    public const AKSI_TARGET = 'target';
    /** ACC KM dijalankan otomatis saat kunci kasir (hari belum dicek KM). */
    public const AKSI_ACC_OTOMATIS = 'acc_auto';
    /** Satu perubahan (angsuran / pinjaman / pemutihan) selama hari itu dibuka: isinya di `alasan`. */
    public const AKSI_UBAH = 'ubah';

    protected $fillable = [
        'transaction_daily_closing_id',
        'transaction_monthly_closing_id',
        'transaction_loan_officer_grouping_id',
        'tanggal',
        'aksi',
        'user_id',
        'user_pemberi_izin',
        'tunai_sebelum',
        'tunai_sesudah',
        'alasan',
    ];

    protected $casts = [
        'tanggal' => 'date:Y-m-d',
    ];

    public function pelaku()
    {
        return $this->belongsTo(Employee::class, 'user_id', 'id');
    }

    public function pemberiIzin()
    {
        return $this->belongsTo(Employee::class, 'user_pemberi_izin', 'id');
    }

    public function dailyClosing()
    {
        return $this->belongsTo(TransactionDailyClosing::class, 'transaction_daily_closing_id', 'id');
    }
}
