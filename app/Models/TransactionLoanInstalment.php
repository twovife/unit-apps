<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TransactionLoanInstalment extends Model
{
  use HasFactory;

  protected $fillable = [
    "transaction_loan_id",
    "settled_by_loan_id",
    "transaction_loan_officer_grouping_id",
    "transaction_date",
    "nominal",
    "status",
    "instalment_notes",
    "danatitipan",
    "is_transfer",
    "user_mantri",
    "user_input"
  ];


  private static function bukaKunci($groupingId, $tanggal, string $aksi, $nominal): void
  {
    \App\Helpers\Gembok::bukaOtomatis($groupingId, $tanggal,
      sprintf('%s Rp %s', $aksi, number_format((int) $nominal, 0, ',', '.')));
  }

  /**
   * Pinjaman yang sudah dilunasi drop pelunasan (topup) tertutup: angsuran
   * lain tidak boleh ditambah/diubah/dihapus, karena nominal pelunasan sudah
   * dipotong dari drop baru dan tidak ikut berubah -> saldo hidup lagi dan
   * nasabah tertagih dua kali. Angsuran pelunasan sendiri lolos (dibongkar
   * lewat reset/hapus drop pengganti, sesudah itu pinjaman bebas lagi).
   */
  private static function tolakKalauSudahDilunasiTopup(self $angsuran, $loanId): void
  {
    if ($angsuran->settled_by_loan_id || $angsuran->getOriginal('settled_by_loan_id')) {
      return;
    }
    $pengganti = self::where('transaction_loan_id', $loanId)
      ->whereNotNull('settled_by_loan_id')
      ->value('settled_by_loan_id');
    if ($pengganti) {
      throw new \DomainException("Pinjaman ini sudah dilunasi drop pelunasan #{$pengganti} - hapus/reset drop itu dulu.");
    }
  }

  protected static function boot()
  {
    parent::boot();

    // Paling awal: tolak sebelum hook lain membuka gembok / menulis log.
    static::creating(fn(self $a) => self::tolakKalauSudahDilunasiTopup($a, $a->transaction_loan_id));
    static::updating(function (self $a) {
      self::tolakKalauSudahDilunasiTopup($a, $a->getOriginal('transaction_loan_id'));
      if ($a->isDirty('transaction_loan_id')) {
        self::tolakKalauSudahDilunasiTopup($a, $a->transaction_loan_id);
      }
    });
    static::deleting(fn(self $a) => self::tolakKalauSudahDilunasiTopup($a, $a->transaction_loan_id));

    // Penjaga terakhir untuk semua jalur tulis (bayar, fastcreate, sinkron, batch).
    static::creating(function (self $angsuran) {
      if ($angsuran->nominal < 0) {
        throw new \DomainException('Nominal angsuran tidak boleh minus.');
      }
      self::bukaKunci($angsuran->transaction_loan_officer_grouping_id, $angsuran->transaction_date, 'tambah angsuran', $angsuran->nominal);
    });

    // Koreksi user can-edit di tanggal terkunci -> tanggalnya dibuka otomatis
    // (Gembok::bukaOtomatis). Tanggal lama & baru sama-sama.
    static::updating(function (self $angsuran) {
      self::bukaKunci($angsuran->getOriginal('transaction_loan_officer_grouping_id'), $angsuran->getOriginal('transaction_date'), 'ubah angsuran #' . $angsuran->id, $angsuran->getOriginal('nominal'));
      self::bukaKunci($angsuran->transaction_loan_officer_grouping_id, $angsuran->transaction_date, 'ubah angsuran #' . $angsuran->id, $angsuran->nominal);
    });

    static::deleting(function (self $angsuran) {
      self::bukaKunci($angsuran->transaction_loan_officer_grouping_id, $angsuran->transaction_date, 'hapus angsuran #' . $angsuran->id, $angsuran->nominal);
    });

    // Log isi buka kunci (Gembok::catatUbah): sesudah bukaKunci di atas, jadi
    // perubahan yang membuka kunci ikut tercatat.
    $isi = fn(self $a, string $diubah, int $nominal, ?string $ket = null) => \App\Helpers\Gembok::ubahIsi($diubah, $a->loan, $nominal, $ket);
    $rp = fn($n) => \App\Helpers\Gembok::rp($n);
    static::creating(fn(self $a) => \App\Helpers\Gembok::catatUbah($a->transaction_loan_officer_grouping_id, $a->transaction_date,
      fn() => $isi($a, 'Tambah Angsuran', (int) $a->nominal)));
    static::updating(function (self $a) use ($isi, $rp) {
      if (!$a->isDirty(['nominal', 'transaction_date', 'transaction_loan_officer_grouping_id'])) {
        return;
      }
      $gLama = $a->getOriginal('transaction_loan_officer_grouping_id');
      $tLama = \Carbon\Carbon::parse($a->getOriginal('transaction_date'))->toDateString();
      $tBaru = \Carbon\Carbon::parse($a->transaction_date)->toDateString();
      if ($gLama == $a->transaction_loan_officer_grouping_id && $tLama === $tBaru) {
        \App\Helpers\Gembok::catatUbah($gLama, $tLama,
          fn() => $isi($a, 'Ubah Angsuran', (int) $a->nominal - (int) $a->getOriginal('nominal'),
            $rp($a->getOriginal('nominal')) . ' jadi ' . $rp($a->nominal)));
        return;
      }
      \App\Helpers\Gembok::catatUbah($gLama, $tLama,
        fn() => $isi($a, 'Pindah Angsuran', -(int) $a->getOriginal('nominal'), 'ke ' . \Carbon\Carbon::parse($tBaru)->format('d-m-Y')));
      \App\Helpers\Gembok::catatUbah($a->transaction_loan_officer_grouping_id, $tBaru,
        fn() => $isi($a, 'Pindah Angsuran', (int) $a->nominal, 'dari ' . \Carbon\Carbon::parse($tLama)->format('d-m-Y')));
    });
    static::deleting(fn(self $a) => \App\Helpers\Gembok::catatUbah($a->transaction_loan_officer_grouping_id, $a->transaction_date,
      fn() => $isi($a, 'Hapus Angsuran', -(int) $a->nominal)));

    // Alur lama: tanggal yang barusan dibuka otomatis -> rekapnya disegarkan sesudah tertulis.
    $segarkan = function (self $angsuran) {
      \App\Helpers\Gembok::segarkanSesudahTulis($angsuran->getOriginal('transaction_loan_officer_grouping_id'), $angsuran->getOriginal('transaction_date'));
      \App\Helpers\Gembok::segarkanSesudahTulis($angsuran->transaction_loan_officer_grouping_id, $angsuran->transaction_date);
    };
    static::created($segarkan);
    static::updated($segarkan);
    static::deleted($segarkan);

    // F1: angsuran masuk/keluar -> status lunas induk dihitung ulang penuh dari
    // sumber (TransactionLoan::hitungUlangPelunasan). Di created/deleted, bukan
    // creating/deleting, supaya baris ini sudah / tidak lagi ikut terjumlah.
    // (Increment storting ke transaction_daily_recaps dicabut 2026-08-02.)
    static::created(function (self $angsuran) {
      if ($angsuran->nominal <= 0 || !$loan = $angsuran->loan) {
        return;
      }

      // Rekening -> 'ist' (istirahat): lunas lewat pelunasan MANUAL, tanpa
      // topup. Settlement topup (settled_by_loan_id) ditandai 'pelunasan' di
      // hook TransactionLoan. Penanda lunak.
      if ($loan->hitungUlangPelunasan() && !$angsuran->settled_by_loan_id) {
        \App\Helpers\SiklusRekening::tandai($loan->transaction_manage_customer_id, \App\Helpers\SiklusRekening::IST);
      }
    });

    static::deleted(function (self $angsuran) {
      if ($angsuran->nominal <= 0 || !$loan = $angsuran->loan) {
        return;
      }

      // Pelunasan manual dibatalkan -> siklus 'ist' ikut kosong. Baris
      // settlement topup dibersihkan lewat reverseAutoSettlement.
      if (!$loan->hitungUlangPelunasan() && !$angsuran->settled_by_loan_id) {
        \App\Helpers\SiklusRekening::bersihkan($loan->transaction_manage_customer_id);
      }
    });
  }

  public function loan()
  {
    return $this->belongsTo(TransactionLoan::class, 'transaction_loan_id', 'id');
  }

  public function usermantri()
  {
    return $this->belongsTo(Employee::class, 'user_mantri', 'id');
  }

  public function userinput()
  {
    return $this->belongsTo(Employee::class, 'user_input', 'id');
  }

  public function loan_officer_grouping()
  {
    return $this->belongsTo(TransactionLoanOfficerGrouping::class, 'transaction_loan_officer_grouping_id', 'id');
  }
}
