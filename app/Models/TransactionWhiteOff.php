<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TransactionWhiteOff extends Model
{

  protected $fillable = ["id", "transaction_loan_id", "transaction_loan_officer_grouping_id", "transaction_date", "nominal"];
  use HasFactory;

  // Koreksi user can-edit di tanggal terkunci -> tanggalnya dibuka otomatis,
  // sama dengan angsuran (TransactionLoanInstalment).
  protected static function boot()
  {
    parent::boot();
    $buka = fn(self $w, string $aksi) => \App\Helpers\Gembok::bukaOtomatis(
      $w->transaction_loan_officer_grouping_id,
      $w->transaction_date,
      sprintf('%s pemutihan Rp %s', $aksi, number_format((int) $w->nominal, 0, ',', '.'))
    );
    static::creating(fn(self $w) => $buka($w, 'tambah'));
    static::deleting(fn(self $w) => $buka($w, 'hapus'));

    // Log isi buka kunci (Gembok::catatUbah), sesudah $buka di atas.
    $catat = fn(self $w, string $aksi) => \App\Helpers\Gembok::catatUbah($w->transaction_loan_officer_grouping_id, $w->transaction_date,
      fn() => sprintf('%s %s pemutihan %s', \App\Helpers\Gembok::labelPinjaman($w->transaction_loan), $aksi, \App\Helpers\Gembok::rp($w->nominal)));
    static::creating(fn(self $w) => $catat($w, 'tambah'));
    static::deleting(fn(self $w) => $catat($w, 'hapus'));
  }


  public function transaction_loan()
  {
    return $this->belongsTo(TransactionLoan::class, 'transaction_loan_id', 'id');
  }

  public function transaction_loan_officer_grouping()
  {
    return $this->belongsTo(TransactionLoanOfficerGrouping::class, 'transaction_loan_officer_grouping_id', 'id');
  }
}
