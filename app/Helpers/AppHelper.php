<?php

namespace App\Helpers;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmploymentPermission;
use App\Models\TransactionCustomer;
use Carbon\Carbon;
use Faker\Core\Number;
use Illuminate\Bus\Batch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AppHelper
{
  /*
   * Hak menu per peran (mas 2026-10-19). Sidebar membaca auth.menu (HandleInertiaRequests)
   * yang dihitung dari fungsi-fungsi di bawah, dan gerbang server memakai fungsi yang
   * sama - tampilan dan server tidak bisa beda aturan.
   *  - mantri       : Input Mantri, Buku Angsuran Lancar, Buku Macet, Rekap Mantri.
   *  - kepala-mantri: + Rekap 1/2, Rencana Drop, Fastcreate, Data Karyawan.
   *  - 6 peran kantor: semua menu (+ Administrasi Cabang, Dashboard Kasir).
   */
  public const PERAN_ADM_KANTOR = ['kasir', 'stafkontrol', 'pusat', 'superuser', 'pimpinan', 'pengawas'];
  public const PERAN_REKAP_PENUH = [...self::PERAN_ADM_KANTOR, 'kepala-mantri'];

  /**
   * Kelompok aktif (branch + kelompok dari AuthScope) - pengganti ...->first() lalu ->id
   * yang crash 500 ("Attempt to read property id on null") kalau kelompoknya tidak ada:
   * mantri dengan area 0/kosong, atau kantor yang belum punya kelompok sama sekali.
   * Sekarang berhenti dengan pesan yang jelas (403).
   */
  public static function kelompokAktif($branchId, $kelompok): \App\Models\TransactionLoanOfficerGrouping
  {
    $grouping = \App\Models\TransactionLoanOfficerGrouping::where('branch_id', $branchId)->where('kelompok', $kelompok)->first();
    if ($grouping) {
      return $grouping;
    }

    $unit = \App\Models\Branch::whereKey($branchId)->value('unit') ?? 'aktif';
    $user = auth()->user();
    $pesan = $user && !$user->hasPermissionTo('view-all-groups')
      ? "Akun Anda belum punya kelompok di kantor {$unit} (area " . ($user->employee?->area ?? 'kosong') . '). Hubungi kasir / IT untuk mengisi area mantri.'
      : "Kantor {$unit} belum punya kelompok" . ($kelompok ? " {$kelompok}" : '') . '. Pilih kantor lain.';
    abort(403, $pesan);
  }

  /** Administrasi Cabang (kecuali Data Karyawan) + Dashboard Kasir: hanya 6 peran kantor. */
  public static function bolehAdmKantor($user): bool
  {
    return $user && $user->hasAnyRole(self::PERAN_ADM_KANTOR);
  }

  /** Rekap 1/2, Rencana Drop, Fastcreate, Data Karyawan: semua kecuali mantri. */
  public static function bolehRekapPenuh($user): bool
  {
    return $user && $user->hasAnyRole(self::PERAN_REKAP_PENUH);
  }

  /** Lamaran Kerja: 6 peran kantor, atau siapa pun yang diberi permission input-lamaran. */
  public static function bolehLamaran($user): bool
  {
    return $user && (self::bolehAdmKantor($user) || $user->can('input-lamaran'));
  }

  /** Kunci / TTD Rekap 1: superuser atau permission lock-rekap (bukan cek peran lagi). */
  public static function bolehKunciRekap($user): bool
  {
    return $user && ($user->hasRole('superuser') || $user->can('lock-rekap'));
  }

  // Bisa create pengajuan? Cermin resolusi cabang/kelompok di store: butuh
  // grouping yang bisa diselesaikan di CABANG AKTIF.
  //  - view-all-groups: cukup ada grouping mana pun di cabang aktif (bisa pilih
  //    kelompok lewat selector).
  //  - selain itu: grouping(cabang aktif, employee->area) harus ada. area 0/null
  //    (mis. pusat) -> tidak ada grouping -> tidak bisa create.
  public static function canCreateLoan(?\App\Models\User $user = null): bool
  {
    $user = $user ?: auth()->user();
    if (!$user || !$user->employee) {
      return false;
    }

    // Harus punya izin fitur DAN feasible (ada grouping di cabang aktif).
    if (!$user->can('can-create')) {
      return false;
    }

    $branchId = \App\Helpers\AuthScope::getActiveBranchId();
    $query = \App\Models\TransactionLoanOfficerGrouping::where('branch_id', $branchId);

    if ($user->can('view-all-groups')) {
      return $query->exists();
    }

    return $query->where('kelompok', $user->employee->area)->exists();
  }

  // 2
  private static function generateUnknownNik($request)
  {
    $drop_date = Carbon::parse($request->drop_date)->format('ym');
    $branch_id = sprintf("%04d",  auth()->user()->employee->branch_id);
    $kelompok_id = sprintf("%02d",  auth()->user()->employee->area);
    $randomNumber = random_int(1, 999999);
    $formattedNumber = sprintf("%06d", $randomNumber);
    return  $branch_id . $kelompok_id . $drop_date .  $formattedNumber;
  }

  // 3
  private static function generateUnknownNik2($request)
  {
    $drop_date = Carbon::parse($request->drop_date)->format('dym');
    $branch_id = sprintf("%04d",  $request->branch_id);
    $kelompok_id = sprintf("%02d",  $request->kelompok);
    $randomNumber = random_int(1, 999999);
    $formattedNumber = sprintf("%04d", $randomNumber);
    // dd([$branch_id, $kelompok_id, $drop_date, $formattedNumber]);
    return  $branch_id . $kelompok_id . $drop_date .  $formattedNumber;
  }

  public static function getMantri($officerGrouping)
  {

    // Aturan seragam atribusi user_mantri (dan user_drop):
    //  c. kalau yang login sendiri mantri/KM/pimpinan -> atas nama dia.
    //  a. selain itu, cari mantri AKTIF (date_resign null) di kelompok itu.
    //  b. kalau lebih dari satu, ambil yang TERBARU (id terbesar).
    //  Tak ada -> NULL. Sengaja TIDAK jatuh ke mantri resign atau ke user login,
    //  supaya kolom mantri jujur kosong saat kelompok memang tanpa mantri aktif.
    $user = auth()->user();
    if ($user && $user->hasAnyRole(['mantri', 'kepala-mantri', 'pimpinan'])) {
      return $user->employee?->id;
    }

    return Employee::where('branch_id', $officerGrouping->branch_id)
      ->where('area', $officerGrouping->kelompok)
      ->whereNull('date_resign')
      ->orderBy('id', 'desc')
      ->value('id');
  }

  public static function getMantriNoauth($officerGrouping, $idpimpinan)
  {
    $mantri = Employee::where('branch_id', $officerGrouping->branch_id)
      ->where('area', $officerGrouping->kelompok)
      ->whereNull('date_resign')
      ->orderBy('id', 'desc')
      ->value('id');

    return $mantri ?? $idpimpinan;
  }




  public static function dateName($date)
  {
    return strtolower(Carbon::parse($date)->locale('id')->dayName);
  }

  /**
   * Hari tagih buku yang dibuka: pilihan user, atau hari ini. Minggu tidak
   * punya buku tagih, jadi diarahkan ke Sabtu (buku terakhir) - tanpa ini
   * layar dibuka hari Minggu tampil kosong.
   */
  public static function hariTagih(?string $hari = null): string
  {
    $hari = strtolower($hari ?: self::dateName(Carbon::now()));

    return $hari === 'minggu' ? 'sabtu' : $hari;
  }


  // 1
  public static function callUnknownNik($request, $batch = false)
  {

    $prefix = strtoupper(substr($request->nik, 0, 2));
    // Inisialisasi variabel untuk menyimpan newNik
    $newNik = null;

    // Cek jika prefix adalah "UB" atau "ML"
    if ($prefix == "UB" || $prefix == "ML") {

      // Lakukan looping sampai menemukan newNik yang unik
      do {
        // Generate newNik
        $newNik = $batch ? self::generateUnknownNik2($request) : self::generateUnknownNik($request);
        // Cari nasabah dengan newNik di database
        $nasabah = TransactionCustomer::where('nik', $newNik)->first();
      } while ($nasabah); // Ulangi jika nasabah ditemukan

      return $newNik;
    }

    return $request->nik;
  }


  public static function monthNumber($date)
  {
    return strtolower(Carbon::parse($date)->format('Y-m'));
  }
  public static function monthName($date)
  {
    return strtolower(Carbon::parse($date)->locale('id')->monthName);
  }

  public static function status_pinjaman($parameter)
  {
    if ($parameter == 1 || $parameter == null) {
      return "normal";
    }
    if ($parameter == 2) {
      return "cm";
    }
    if ($parameter == 3) {
      return "mb";
    }
    if ($parameter == 4) {
      return "ml";
    }
    return "normal";
  }

  public static function format()
  {
    return new AppHelper();
  }

  public static function getCheckAuth($request)
  {
    if (Auth::check() && Auth::user()->hasPermissionTo($request)) {
      return true;
    } else {
      return false;
    }
  }
  public static function getNumbDays($request)
  {
    $req = strtolower($request);

    if ($req == "senin") {
      return 1;
    }
    if ($req == "selasa") {
      return 2;
    }
    if ($req == "rabu") {
      return 3;
    }
    if ($req == "kamis") {
      return 4;
    }
    if ($req == "jumat") {
      return 5;
    }
    if ($req == "sabtu") {
      return 6;
    }
    return 0;
  }

  public static function getNumberToNameDays($request)
  {
    $req = strtolower($request);

    if ($req == 1) {
      return "senin";
    }
    if ($req == 2) {
      return "selasa";
    }
    if ($req == 3) {
      return "rabu";
    }
    if ($req == 4) {
      return "kamis";
    }
    if ($req == 5) {
      return "jumat";
    }
    if ($req == 6) {
      return "sabtu";
    }
    return "minggu";
  }

  public static function getIsPaid($max_date, $req_day)
  {
    // dd([$max_date, Carbon::parse(Carbon::now())->format('Y-m-d')]);
    $today = Carbon::today()->dayOfWeek;
    $reqday = self::getNumbDays($req_day);
    $prevDay = Carbon::parse(Carbon::today())->previous($reqday)->format('Y-m-d');

    if ($today == $reqday) {
      return Carbon::parse(Carbon::now())->format('Y-m-d') == $max_date ? 1 : 0;
    }
    return $prevDay == $max_date ? 1 : 0;
  }


  /** Input Macet: batas tanggal drop, akhir bulan sebelum kantor online. */
  // Batas drop Input Macet: semua kantor sama, drop s/d 31 Mei 2026 (mas
  // 2026-11-06), sama dengan Input ML (PecahanMacetLama::BATAS_DROP). Dulu dari
  // online_branches, dengan cadangan "4 bulan lalu" yang terus bergeser dan
  // membuka pintu input ulang pinjaman yang sudah tercatat (Jember 5, 27 Okt).
  public static function batasDropMacet($branchId = null): string
  {
    return Carbon::parse(\App\Helpers\PecahanMacetLama::BATAS_DROP)->subDay()->toDateString();
  }

  public static function getStortingShowDate($req_day)
  {
    $today = Carbon::today()->dayOfWeek;
    $reqday = self::getNumbDays($req_day);

    // Hari tagih terakhir untuk $req_day: hari ini kalau kebetulan hari tagih,
    // kalau tidak mundur ke kejadian sebelumnya.
    $tanggal = ($today == $reqday)
      ? Carbon::today()
      : Carbon::parse(Carbon::today())->previous($reqday);

    // Mundur terus selama jatuh di hari libur. Dulu fungsi ini mundur SATU
    // langkah tanpa peduli libur: kelompok Senin dibuka Selasa 18 Agu menunjuk
    // 17 Agu (Kemerdekaan, 0 tarikan) sehingga seluruh nasabah tampak nunggak.
    // Dibatasi 8 minggu supaya tak berputar tanpa henti.
    for ($i = 0; $i < 8 && !\App\Models\WorkDay::hariKerja($tanggal); $i++) {
      $tanggal = $tanggal->copy()->subWeek();
    }

    return $tanggal->format('Y-m-d');
  }

  public static function generateStatusAngsuran($tanggal_drop, $request_date): Int
  {
    $drop = Carbon::createFromFormat('Y-m-d', $tanggal_drop)->startOfMonth();
    $request = Carbon::createFromFormat('Y-m-d', $request_date)->startOfMonth();

    $monthDifference = $drop->diffInMonths($request, false);
    // dd($monthDifference);

    if ($monthDifference < 3) {
      return 1;
    }
    if ($monthDifference == 3) {
      return 2;
    }
    if ($monthDifference == 4) {
      return 3;
    }
    if ($monthDifference > 4) {
      return 4;
    }
    return $monthDifference;
  }
  public static function generateStatusAngsuranString($tanggal_drop, $request_date): string
  {
    $drop = Carbon::createFromFormat('Y-m-d', $tanggal_drop)->startOfMonth();
    $request = Carbon::createFromFormat('Y-m-d', $request_date)->startOfMonth();

    $monthDifference = $drop->diffInMonths($request, false);
    // dd($monthDifference);

    if ($monthDifference < 3) {
      return "normal";
    }
    if ($monthDifference == 3) {
      return "cm";
    }
    if ($monthDifference == 4) {
      return "mb";
    }
    if ($monthDifference > 4) {
      return "ml";
    }
    return "normal";
  }
  public static function generateStatusAngsuranString2($tanggal_drop, $request_date): string
  {
    $drop = Carbon::createFromFormat('Y-m-d', $tanggal_drop)->startOfMonth();
    $request = Carbon::createFromFormat('Y-m-d', $request_date)->startOfMonth();

    $monthDifference = $drop->diffInMonths($request, false);
    // dd($monthDifference);

    if ($monthDifference == 1) {
      return "n1";
    }
    if ($monthDifference == 2) {
      return "ccm";
    }
    if ($monthDifference == 3) {
      return "cm";
    }
    if ($monthDifference == 4) {
      return "mb";
    }
    if ($monthDifference > 4) {
      return "ml";
    }
    return "normal";
  }

  public static function user_permission(): string
  {
    // Cukup gunakan Role pertama yang dimiliki user
    $roles = auth()->user()->getRoleNames();
    return $roles->first() ?? 'mantri';
  }

  public static function branch_permission($authorized, $branch_id)
  {
    // Backward compatibility shim untuk UI lama
    return collect([
      'canShowGroupingBranch' => false,
      'canShowBranch' => false, // Global filter digunakan, matikan lokal
      'canShowKelompok' => $authorized->hasPermissionTo('view-all-groups'),
      'canCreate' => $authorized->hasPermissionTo('can-create'),
      'branches' => collect() // Dikosongkan karena menggunakan Global Selector
    ]);
  }

  public static function user_authorized($authorized)
  {
    // Global filter digunakan, data branches dihandle oleh Middleware
    return collect();
  }
  public static function get_closed_date($date)
  {

    if (auth()->user()->hasRole('superuser') || auth()->user()->hasRole('stafkontrol')) {
      return null;
    }

    if (auth()->user()->hasPermissionTo('can-edit')) {
      return null;
    }

    if (auth()->user()->hasAnyRole(['kasir', 'pimpinan', 'kepala-mantri', 'pengawas'])) {
      $closedUnitTransaction = Carbon::parse($date)->copy()->subMonth(1)->startOfMonth()->format('Y-m-d');
      return $closedUnitTransaction;
    }
    if (auth()->user()->hasRole('mantri')) {
      return $date;
    }
    return $date;
  }

  /**
   * Boleh menyentuh pinjaman ini? Kantor pinjaman harus ada di daftar kantor
   * user (Branch::getAllowedBranchIds, null = semua kantor). User tanpa
   * 'view-all-groups' (mantri) juga dibatasi ke kelompoknya sendiri.
   *
   * Sengaja TIDAK memakai kantor aktif di sesi: pengawas yang membuka dua tab
   * beda kantor tetap boleh menyimpan di tab yang lama - datanya diambil dari
   * pinjaman, bukan dari sesi.
   */
  public static function bolehAksesPinjaman(?\App\Models\TransactionLoan $loan): bool
  {
    return self::bolehAksesKelompok($loan?->loan_officer_grouping);
  }

  /**
   * Kelompok ini milik kantor yang boleh diakses user, dan (tanpa
   * view-all-groups) kelompoknya sendiri. Dipakai semua endpoint yang menerima
   * id kelompok / baris closing dari browser.
   */
  public static function bolehAksesKelompok(?\App\Models\TransactionLoanOfficerGrouping $grouping): bool
  {
    $user = auth()->user();
    if (!$user || !$grouping) {
      return false;
    }

    $kantor = Branch::getAllowedBranchIds($user);
    if ($kantor !== null && !in_array($grouping->branch_id, $kantor)) {
      return false;
    }

    return $user->hasPermissionTo('view-all-groups') || (int) $grouping->kelompok === (int) $user->employee?->area;
  }

  public const PESAN_BUKAN_WILAYAH = 'Pinjaman ini bukan kantor / kelompok Anda.';

  /**
   * Pesan untuk user saat tulisan gagal. Penolakan trigger kunci kasir
   * (SQLSTATE 45000) membawa kalimat yang memang untuk user, jadi diteruskan;
   * selain itu pesan umum.
   */
  public static function pesanGagal(\Throwable $e, string $umum): string
  {
    // DomainException = penolakan aturan bisnis dari model (pesannya untuk pemakai).
    if ($e instanceof \DomainException) {
      return $e->getMessage();
    }

    return $e instanceof \Illuminate\Database\QueryException && $e->getCode() === '45000'
      ? ($e->errorInfo[2] ?? $umum)
      : $umum;
  }

  public static function havePermissionByDate($date)
  {
    $date = Carbon::parse($date);
    $now = Carbon::now();

    // can-edit / superuser (koreksi): tanpa batas tanggal & peran - hari
    // terkunci dibuka otomatis, data beku tetap ditolak trigger.
    if (\App\Helpers\Gembok::bolehBuka(auth()->user())) {
      return ["status" => true];
    }

    if (auth()->user()->hasRole('mantri')) {
      if ($date->lt($now->subDays(2))) {
        return ["status" => false, 'message' => 'Tanggal Sudah Lewat 2 Hari, Hubungi Pimpinan Untuk Merubah'];
      }
      return ["status" => true];
    }

    if (auth()->user()->hasAnyRole(['kasir', 'pimpinan', 'kepala-mantri', 'pengawas'])) {
      if ($date->lt($now->subMonthsNoOverflow(2))) {
        return ["status" => true];
      }
      return ["status" => true];
    }

    return ["status" => false, 'message' => 'User Tidak Punya Akses Merubah Data'];
  }

  /**
   * Gerbang khusus HAPUS PINJAMAN (destroy_loan). Sengaja dipisah dari
   * havePermissionByDate() - aturan tanggal 2 hari & bug "selalu true" di
   * sana tidak relevan untuk hapus, dan havePermissionByDate masih dipakai
   * destroy_angsuran/updateEverything jadi tidak boleh diubah di sini.
   *
   *  - mantri     : boleh hanya jika drop_date ATAU request_date pinjaman itu
   *                 adalah HARI INI. Selain itu ditolak, tanpa pengecualian.
   *  - can-approve (kasir, pimpinan, kepala-mantri, pengawas, stafkontrol,
   *                 superuser): boleh selama hari drop BELUM dikunci kasir
   *                 (lihat tanggalTerkunci). Begitu terkunci, TIDAK ADA pengecualian
   *                 (termasuk superuser - beda dengan Reset Pinjaman).
   *  - lainnya    : ditolak.
   */
  /**
   * true = pinjaman ini sudah dijadikan dasar pengajuan lain yang masih
   * aktif (top-up lewat previous_loan_id ATAU Tundaan lewat
   * postponed_loan_id, status open/acc/success). Dipakai `canDeleteLoan()`
   * dan gerbang Reset Pinjaman di `updateEverything()` - keduanya harus
   * memblokir tanpa pengecualian role apa pun, sama seperti gerbang
   * tampilan di RemoveLoan.jsx/ChangeDetail.jsx.
   */
  public static function sudahDiajukanPengganti(\App\Models\TransactionLoan $transactionLoan): bool
  {
    return \App\Models\TransactionLoan::where(function ($q) use ($transactionLoan) {
      $q->where('previous_loan_id', $transactionLoan->id)
        ->orWhere('postponed_loan_id', $transactionLoan->id);
    })
      ->whereIn('status', ['open', 'acc', 'success'])
      ->exists();
  }

  /**
   * Hari drop pinjaman sudah dikunci kasir: kasir_lock_at di gembok baru
   * (transaction_daily_closings), atau TTD kasir di rekap lama.
   */
  public static function hariDropTerkunci(\App\Models\TransactionLoan $loan): bool
  {
    // Pinjaman pindahan: kunci hari drop ada di kelompok saat drop (kelompok lama).
    return self::tanggalTerkunci(\App\Helpers\Mutasi::kelompokPada($loan, $loan->drop_date), $loan->drop_date);
  }

  /**
   * Tanggal sebelum migrasi kantor kelompok ini = beku (data patokan migrasi).
   * Pasangan aplikasi untuk trigger beku di DB (2026_10_10_100000).
   */
  public static function tanggalBeku($groupingId, $tanggal): bool
  {
    $branchId = \App\Models\TransactionLoanOfficerGrouping::whereKey($groupingId)->value('branch_id');
    $mulai = \App\Helpers\AgregasiScope::tanggalMulai($branchId);

    return $mulai !== null && Carbon::parse($tanggal)->startOfDay()->lt(Carbon::parse($mulai)->startOfDay());
  }

  /** Tanggal ini di kelompok ini sudah dikunci (aturan sama dengan hariDropTerkunci). */
  public static function tanggalTerkunci($groupingId, $tanggal): bool
  {
    if (self::tanggalBeku($groupingId, $tanggal)) {
      return true;
    }
    // can-edit / superuser boleh mengoreksi hari terkunci - kuncinya dibuka
    // otomatis saat perubahan ditulis (Gembok::bukaOtomatis).
    if (\App\Helpers\Gembok::bolehBuka(auth()->user())) {
      return false;
    }

    $hari = fn($q) => $q->where('transaction_loan_officer_grouping_id', $groupingId)
      ->whereDate('date', Carbon::parse($tanggal)->toDateString());

    // Terkunci hanya sesudah KASIR mengunci / TTD (mas 2026-10-15). ACC KM /
    // pimpinan belum mengunci: mantri masih boleh input di hari itu.
    return \App\Models\TransactionDailyClosing::where($hari)->whereNotNull('kasir_lock_at')->exists()
      || \App\Models\TransactionDailyRecap::where($hari)->whereNotNull('daily_kasir_approval')->exists();
  }

  /**
   * Kantor BELUM migrasi (mas 2026-10-10): selain superuser, kasir, pusat &
   * can-edit, hapus angsuran / drop hanya untuk tanggal 7 hari terakhir
   * (hari ini - 6 s/d hari ini). Kantor migrasi dijaga gembok harian.
   *
   * @return string|null  pesan penolakan; null = boleh
   */
  public static function tolakHapusLewatSeminggu($groupingId, $tanggal, string $apa): ?string
  {
    $user = auth()->user();
    if (!$tanggal || $user->hasAnyRole(['superuser', 'kasir', 'pusat']) || $user->hasPermissionTo('can-edit')) {
      return null;
    }
    $branchId = \App\Models\TransactionLoanOfficerGrouping::whereKey($groupingId)->value('branch_id');
    if (\App\Helpers\AgregasiScope::sudahMigrasi($branchId)) {
      return null;
    }
    $batas = Carbon::today()->subDays(6);

    return Carbon::parse($tanggal)->startOfDay()->lt($batas)
      ? "Hapus {$apa} hanya untuk 7 hari terakhir (sejak " . $batas->locale('id')->isoFormat('D MMM Y') . '). Hubungi kasir / pusat.'
      : null;
  }

  public static function canDeleteLoan(\App\Models\TransactionLoan $transactionLoan): array
  {
    $user = auth()->user();
    $kelompokDrop = $transactionLoan->drop_date
      ? \App\Helpers\Mutasi::kelompokPada($transactionLoan, $transactionLoan->drop_date)
      : $transactionLoan->transaction_loan_officer_grouping_id;

    if ($pesan = self::tolakHapusLewatSeminggu($kelompokDrop, $transactionLoan->drop_date, 'drop')) {
      return ["status" => false, 'message' => $pesan];
    }

    if (self::sudahDiajukanPengganti($transactionLoan)) {
      return ["status" => false, 'message' => 'Transaksi ini sudah diajukan (jadi dasar pengajuan/Tundaan lain yang masih berjalan), tidak bisa dihapus.'];
    }

    // Drop sebelum migrasi = beku: buka kunci harian tidak menolong, sebut jalannya.
    if (self::tanggalBeku($kelompokDrop, $transactionLoan->drop_date)) {
      $mulai = \App\Helpers\AgregasiScope::tanggalMulai(\App\Models\TransactionLoanOfficerGrouping::whereKey($kelompokDrop)->value('branch_id'));
      return ["status" => false, 'message' => 'Data sebelum migrasi (' . Carbon::parse($mulai)->locale('id')->isoFormat('D MMM Y') . ') beku, buka kunci harian tidak berlaku. Hapus lewat menu Koreksi Data Beku (superuser).'];
    }

    // Hari drop sudah dikunci: tidak ada yang boleh menghapus, semua peran.
    if (self::hariDropTerkunci($transactionLoan)) {
      return ["status" => false, 'message' => 'Hari drop pinjaman ini sudah dikunci, pinjaman tidak bisa dihapus.'];
    }

    // can-edit / superuser (koreksi): boleh menghapus pinjaman apa pun yang
    // lolos pagar di atas, termasuk akun mantri ber-can-edit. Hari drop yang
    // terkunci (kantor migrasi) dibuka otomatis saat dihapus; data beku tetap
    // ditolak (hariDropTerkunci di atas).
    if (\App\Helpers\Gembok::bolehBuka($user)) {
      return ["status" => true];
    }

    if ($user->hasRole('mantri')) {
      $today = Carbon::now()->format('Y-m-d');
      $dropDate = $transactionLoan->drop_date ? Carbon::parse($transactionLoan->drop_date)->format('Y-m-d') : null;
      $requestDate = $transactionLoan->request_date ? Carbon::parse($transactionLoan->request_date)->format('Y-m-d') : null;

      // Sudah di-ACC KM: keputusan KM, mantri tidak bisa membatalkannya.
      if ($transactionLoan->status === 'acc') {
        return ["status" => false, 'message' => 'Pengajuan sudah di-ACC oleh KM, hanya KM yang bisa menghapus.'];
      }

      if ($dropDate === $today || $requestDate === $today) {
        return ["status" => true];
      }

      // Pengajuan (minggu depan) yang belum di-ACC KM masih milik mantri:
      // boleh dihapus selama statusnya open dan tanggal drop belum lewat.
      if ($transactionLoan->status === 'open' && $dropDate >= $today) {
        return ["status" => true];
      }

      return ["status" => false, 'message' => 'Mantri hanya bisa menghapus pinjaman hari ini, atau pengajuan yang belum di-ACC KM. Hubungi KM / Pimpinan untuk yang lain.'];
    }

    if ($user->hasPermissionTo('can-approve')) {
      return ["status" => true];
    }

    return ["status" => false, 'message' => 'Anda tidak mempunyai akses menghapus pinjaman.'];
  }

  public static function havePermissionByPermission($params)
  {
    if (auth()->user()->hasPermissionTo($params)) {
      return true;
    }
    return false;
  }

  public static function getFirstDayOfMonthID($dayNameID, $month)
  {
    $dayMap = [
      'minggu' => 'Sunday',
      'senin' => 'Monday',
      'selasa' => 'Tuesday',
      'rabu' => 'Wednesday',
      'kamis' => 'Thursday',
      'jumat' => 'Friday',
      'sabtu' => 'Saturday'
    ];

    $dayName = $dayMap[strtolower($dayNameID)] ?? null;

    if (!$dayName) {
      return 'Nama hari tidak valid!';
    }

    $date = Carbon::parse($month)->startOfMonth();
    return $date->copy()->isSameDay($date->copy()->next($dayName)->subWeek()) ? $date : $date->next($dayName);
  }
}
