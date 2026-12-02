<?php

namespace App\Http\Controllers;

use App\Helpers\AuthScope;
use App\Helpers\JasaModal;
use App\Models\Branch;
use App\Support\Unggahan;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard Kasir (mas 2026-10-15): ringkasan pembayaran kantor aktif per
 * bulan + tugas kasir hari ini + input iuran (Tabungan 1 Juta / BOP, gabungan)
 * dan setoran Goro Umrah, angsuran pinjaman modal. Semua tabel milik app_laravel (DB bersama); aturan
 * input disalin dari app_laravel IuranGabunganController / GoroUmrohController
 * (masa tenggang, kunci bulanan contribution_locks, bukti wajib, rekening).
 * BON Panjer sengaja tidak tampil (privasi). Pinjaman Modal per sumber dana.
 */
class PembayaranKantorController extends Controller
{
    private const TARGET_TABUNGAN = 1000000;
    private const TARGET_BOP = 1500000;
    private const SUMBER_MODAL = ['pusat' => 'Pinjaman Modal Pusat', 'tawan' => 'Pinjaman Modal Hertawan', 'sherly' => 'Pinjaman Modal Sherly'];
    /** Buku pinjaman modal (= app_laravel, mas 2026-10-21): tiap sumber TANPA modal awal + buku Modal Awal sendiri. */
    private const BUKU_MODAL = self::SUMBER_MODAL + [JasaModal::MODAL_AWAL => 'Modal Awal'];

    /** Halaman Dashboard Kasir; angkanya dimuat lewat ringkasan() (JSON). */
    public function halaman()
    {
        abort_unless(\App\Helpers\AppHelper::bolehAdmKantor(auth()->user()), 403, 'Dashboard kasir untuk kepala mantri, kasir, dan pimpinan.');

        $emp = auth()->user()->employee?->loadMissing('employment');
        $foto = null;
        if ($emp?->avatar && config('filesystems.disks.s3_publik.bucket')) {
            try {
                $foto = Storage::disk('s3_publik')->temporaryUrl($emp->avatar, now()->addHours(3));
            } catch (\Throwable $e) {
                $foto = null; // MinIO mati: tampil inisial
            }
        }
        $branch = $this->kantor();

        return \Inertia\Inertia::render('Kasir/Dashboard/Index', [
            'videos' => \App\Helpers\VideoTutorial::url(['iuran', 'pinjamanmodal', 'sksw', 'sksw_karyawan_baru', 'tabungangoro']),
            'video' => \App\Helpers\VideoPengumuman::url(),
            'profil' => [
                'nama' => $emp?->nama_karyawan ?? auth()->user()->name,
                'jabatan' => $emp?->employment?->jabatan,
                'kantor' => $branch->unit,
                'wilayah' => $branch->wilayah,
                'foto' => $foto,
            ],
        ]);
    }

    public function ringkasan(Request $request)
    {
        abort_unless(\App\Helpers\AppHelper::bolehAdmKantor(auth()->user()), 403);
        $branch = $this->kantor();
        $bulan = $this->bulan($request->input('bulan'));
        $awal = $bulan->copy()->startOfMonth()->toDateString();
        $akhir = $bulan->copy()->endOfMonth()->toDateString();
        $periode = $bulan->format('Y-m');

        return response()->json([
            'unit' => $branch->unit,
            'bulan' => $periode,
            'boleh_bayar' => $this->bolehBayar($branch->id),
            'rekening' => DB::table('rekening_tujuan')->where($this->rekeningKantor($branch->id))->orderBy('nomor')->get(['id', 'nomor', 'atas_nama', 'keterangan']),
            'tugas' => $this->tugas($branch->id),
            'kartu' => [
                'tabungan' => $this->iuran('tb_contributions', 'tb', $branch, $bulan, self::TARGET_TABUNGAN, $this->tenggangTb($branch, $periode)),
                'bop' => $this->iuran('ops_bop_contributions', 'bop', $branch, $bulan, self::TARGET_BOP, $this->tenggangBop($branch)),
                'modal' => $this->modal($branch->id, $awal, $akhir),
                'sksw' => $this->sksw($branch->id, $awal, $akhir),
                'umrah' => $this->umrah($branch->id, $awal, $akhir, $periode),
                'setoran' => $this->setoranKantor($branch->id, $periode),
                'kendaraan' => $this->pajakKendaraan($branch->id),
            ],
        ]);
    }

    /** Bayar iuran Tabungan 1 Juta dan/atau BOP sekali input (satu bukti), = app_laravel IuranGabungan. */
    public function bayarIuran(Request $request)
    {
        $branch = $this->kantor();
        abort_unless($this->bolehBayar($branch->id), 403, 'Input pembayaran untuk kasir, staf kontrol, pusat, dan superuser.');

        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'rekening_id' => $this->aturanRekening($branch->id),
            'bukti' => array_merge(['required'], Unggahan::ATURAN),
            'notes' => ['nullable', 'string', 'max:255'],
            'tb' => ['boolean'],
            'tb_amount' => ['required_if_accepted:tb', 'nullable', 'integer', 'min:1'],
            'bop' => ['boolean'],
            'bop_amount' => ['required_if_accepted:bop', 'nullable', 'integer', 'min:1'],
        ], [
            'rekening_id.required' => 'Pilih rekening tujuan.',
            'payment_date.before_or_equal' => 'Tanggal bayar tidak boleh di masa depan.',
        ] + Unggahan::pesan('bukti'));

        $tb = $request->boolean('tb');
        $bop = $request->boolean('bop');
        if (!$tb && !$bop) {
            throw ValidationException::withMessages(['tb' => 'Centang minimal satu: Tabungan 1 Juta atau BOP.']);
        }
        if ($tb) {
            if ($this->tenggangTb($branch, $data['period'])) {
                throw ValidationException::withMessages(['tb' => 'Kantor ini masih masa tenggang, belum wajib iuran 1 Juta.']);
            }
            $this->pastikanTerbuka('tb', $branch->id, $data['period']);
        }
        if ($bop) {
            if (!$branch->isactive || $this->tenggangBop($branch)) {
                throw ValidationException::withMessages(['bop' => 'Kantor ini belum wajib iuran BOP.']);
            }
            $this->pastikanTerbuka('bop', $branch->id, $data['period']);
        }

        $bukti = Unggahan::simpan($request->file('bukti'), 'iuran-bukti', 'bukti');
        $baris = [
            'branch_id' => $branch->id,
            'period' => $data['period'],
            'payment_date' => $data['payment_date'],
            'notes' => $data['notes'] ?? null,
            'rekening_id' => (int) $data['rekening_id'],
            'bukti_path' => $bukti,
            'created_by' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::transaction(function () use ($tb, $bop, $baris, $data) {
            if ($tb) {
                DB::table('tb_contributions')->insert($baris + ['amount' => (int) $data['tb_amount']]);
            }
            if ($bop) {
                DB::table('ops_bop_contributions')->insert($baris + ['amount' => (int) $data['bop_amount']]);
            }
        });

        return back()->with('message', 'Pembayaran iuran dicatat.');
    }

    /** Setoran Tabungan Goro Umrah, = app_laravel GoroUmrohController::storeSetoran. */
    public function setorUmrah(Request $request)
    {
        $branch = $this->kantor();
        abort_unless($this->bolehBayar($branch->id), 403, 'Input pembayaran untuk kasir, staf kontrol, pusat, dan superuser.');

        $data = $request->validate([
            'tanggal' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'integer', 'min:1'],
            'rekening_id' => $this->aturanRekening($branch->id),
            'notes' => ['nullable', 'string', 'max:255'],
            'bukti' => array_merge(['required'], Unggahan::ATURAN),
        ], ['tanggal.before_or_equal' => 'Tanggal setor tidak boleh di masa depan.', 'rekening_id.required' => 'Pilih rekening tujuan.'] + Unggahan::pesan('bukti'));

        $this->pastikanTerbuka('goro', $branch->id, substr((string) $data['tanggal'], 0, 7));
        $file = $request->file('bukti');
        $path = Unggahan::simpan($file, 'goro-umroh/setoran', 'bukti');

        DB::table('goro_umroh_setoran')->insert([
            'branch_id' => $branch->id,
            'tanggal' => $data['tanggal'],
            'amount' => (int) $data['amount'],
            'rekening_id' => (int) $data['rekening_id'],
            'notes' => $data['notes'] ?? null,
            'bukti_path' => $path,
            'bukti_name' => $file->getClientOriginalName(),
            'created_by' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('message', 'Setoran tabungan goro umrah dicatat.');
    }

    /** Hapus setoran Tabungan Goro Umrah sebelum dikunci staf kontrol. */
    public function destroyUmrah(Request $request, int $id)
    {
        $setoran = DB::table('goro_umroh_setoran')->where('id', $id)->first();
        abort_unless($setoran, 404, 'Data setoran tidak ditemukan.');

        abort_unless($this->bolehBayar((int) $setoran->branch_id), 403, 'Anda tidak memiliki hak akses untuk menghapus setoran kantor ini.');

        $periode = substr((string) $setoran->tanggal, 0, 7);
        $this->pastikanTerbuka('goro', (int) $setoran->branch_id, $periode);

        $bukti = $setoran->bukti_path;
        DB::table('goro_umroh_setoran')->where('id', $id)->delete();

        if ($bukti) {
            Storage::disk(Unggahan::DISK)->delete($bukti);
        }

        return back()->with('message', 'Setoran tabungan goro umrah berhasil dihapus.');
    }

    /**
     * Setoran Kantor (Stor DO) oleh kasir kantor (mas 2026-11-30), aturan = app_laravel
     * SetoranKantorController::storeTransaksi: periode belum dikunci (setoran_kantor per kantor)
     * dan bagi hasil goro belum dikunci. Tidak menunggu rekap wilayah dicek. Semua masuk DO;
     * staf kontrol memecah DO/Kas di app_laravel. Hapus hanya kasir pusat (app_laravel).
     * Kalau aturan di sana berubah, ikut ubah di sini.
     */
    public function setorKantor(Request $request)
    {
        $branch = $this->kantor();
        abort_unless($this->bolehBayar($branch->id), 403, 'Input pembayaran untuk kasir, staf kontrol, pusat, dan superuser.');

        $periodeOk = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('periode'));
        $data = $request->validate([
            'periode' => ['required', 'in:' . implode(',', array_column($this->periodeSetoran($branch->id), 'nilai'))],
            'tanggal' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:' . ($periodeOk ? $request->input('periode') . '-01' : 'today')],
            'amount' => ['required', 'integer', 'min:1'],
            'rekening_id' => $this->aturanRekening($branch->id),
            'notes' => ['nullable', 'string', 'max:255'],
            'bukti' => array_merge(['required'], Unggahan::ATURAN),
        ], [
            'periode.in' => 'Bulan itu sudah dikunci (kunci pusat / goro sudah dibagi), tidak bisa setor lagi.',
            'tanggal.before_or_equal' => 'Tanggal transfer tidak boleh di masa depan.',
            'tanggal.after_or_equal' => 'Tanggal transfer tidak boleh sebelum bulan setorannya.',
            'rekening_id.required' => 'Pilih rekening tujuan.',
        ] + Unggahan::pesan('bukti'));

        $periode = $data['periode'];
        if ($alasan = $this->halanganSetoran($branch->id, $periode)) {
            throw ValidationException::withMessages(['amount' => $alasan]);
        }

        $file = $request->file('bukti');
        $path = Unggahan::simpan($file, 'setoran-kantor', 'bukti');
        DB::table('setoran_kantor_transactions')->insert([
            'branch_id' => $branch->id,
            'periode' => $periode,
            'tanggal' => $data['tanggal'],
            'amount' => (int) $data['amount'],
            'amount_do' => (int) $data['amount'],
            'amount_kas' => 0,
            'rekening_id' => (int) $data['rekening_id'],
            'notes' => $data['notes'] ?? null,
            'bukti_path' => $path,
            'bukti_name' => $file->getClientOriginalName(),
            'created_by' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('message', 'Setoran kantor dicatat (masuk DO).');
    }

    /** Hapus setoran (mas 2026-11-30): penginput kantor berhak, bulannya belum dikunci / goro belum dibagi. */
    public function hapusSetoran(int $id)
    {
        $baris = DB::table('setoran_kantor_transactions')->where('id', $id)->first() ?? abort(404, 'Data setoran tidak ditemukan.');
        abort_unless($this->bolehHapusSetoran($baris), 403, 'Setoran ini tidak bisa dihapus (bulannya sudah dikunci).');

        DB::table('setoran_kantor_transactions')->where('id', $id)->delete();
        if ($baris->bukti_path) {
            try {
                Storage::disk(Unggahan::DISK)->delete($baris->bukti_path);
            } catch (\Throwable $e) {
                report($e); // baris sudah terhapus; file yatim tidak menghalangi
            }
        }

        return back()->with('message', 'Setoran dihapus.');
    }

    private function bolehHapusSetoran(object $baris): bool
    {
        return $this->bolehBayar((int) $baris->branch_id) && $this->halanganSetoran((int) $baris->branch_id, $baris->periode) === null;
    }

    /** Bulan ini, atau bulan lalu selama setoran kantor bulan itu belum dikunci; bawaan bulan lalu tanggal 1-7. */
    private function periodeSetoran(int $branchId): array
    {
        return self::pilihanPeriode(fn(string $p) => $this->halanganSetoran($branchId, $p) !== null);
    }

    /** Alasan setoran periode ini ditolak (null = boleh), = penjaga storeTransaksi app_laravel. */
    private function halanganSetoran(int $branchId, string $periode): ?string
    {
        if ($this->terkunci('setoran_kantor', $branchId, $periode)) {
            return "Setoran kantor bulan {$periode} sudah dikunci. Minta kasir pusat membuka kuncinya.";
        }
        // Tidak menunggu rekap wilayah dicek staf kontrol (mas 2026-11-30): setoran bisa
        // beberapa kali sebulan, dibayar sambil jalan.
        $cfg = DB::table('setoran_kantor_configs')->where('branch_id', $branchId)->first();
        $bagiHasil = match ($cfg?->jenis) {
            'goro' => DB::table('setoran_kantor_bagi_hasil')->where('periode', $periode)->where('branch_id', $branchId)->exists(),
            'goro_gabungan' => $cfg->grup_id && DB::table('setoran_kantor_bagi_hasil')->where('periode', $periode)->where('grup_id', $cfg->grup_id)->exists(),
            default => false,
        };

        return $bagiHasil ? "Bagi hasil bulan {$periode} untuk kantor/grup ini sudah dikunci. Minta superuser membuka kuncinya." : null;
    }

    /** Kartu Setoran Kantor: setoran berperiode bulan halaman + pilihan periode untuk form. */
    private function setoranKantor(int $branchId, string $periode): array
    {
        $baris = DB::table('setoran_kantor_transactions')->where('branch_id', $branchId)->where('periode', $periode);

        return [
            'total' => (int) (clone $baris)->sum('amount'),
            'kali' => (clone $baris)->count(),
            'terkunci' => $this->terkunci('setoran_kantor', $branchId, $periode),
            'periode_pilihan' => $this->periodeSetoran($branchId),
            'riwayat' => (clone $baris)->orderByDesc('tanggal')->orderByDesc('id')->get(['id', 'branch_id', 'periode', 'amount', 'tanggal', 'bukti_path'])
                ->map(fn($r) => [
                    'id' => $r->id,
                    'nominal' => (int) $r->amount,
                    'tanggal' => Carbon::parse($r->tanggal)->toDateString(),
                    'bukti' => $r->bukti_path ? route('dashboard.kasir.bukti', ['setoran', $r->id]) : null,
                    'hapus' => $this->bolehHapusSetoran($r) ? route('dashboard.kasir.setoran.destroy', $r->id) : null,
                ]),
        ];
    }

    /**
     * Angsuran pinjaman modal: SATU nominal untuk semua pinjaman aktif kantor (mas 2026-10-21,
     * revisi): dibagi JasaModal::alokasi (jasa wajib Modal Awal, jasa wajib lain, pokok Modal
     * Awal, pokok lain lewat tempo, lebihnya ke pinjaman tempo). Satu input = satu `slip` (uuid);
     * stafkontrol memindah / meng-0-kan bagiannya lewat re-split slip di app_laravel. Status ikut
     * sisa (active/paid). Tabel tunggakan jasa TIDAK ditulis - dibangun ulang app_laravel.
     * Pinjaman sumber Pusat ikut dibayar kasir juga (mas 2026-10-29; dulu hanya bendahara).
     * Tambah / hapus pinjaman Pusat juga boleh kasir (= app_laravel sumberPinjamanModalBoleh).
     */
    public function bayarModal(Request $request)
    {
        $branch = $this->kantor();
        abort_unless($this->bolehBayar($branch->id), 403, 'Input pembayaran untuk kasir, staf kontrol, pusat, dan superuser.');
        $data = $request->validate([
            'nominal' => ['required', 'integer', 'min:1'],
            'periode' => ['required', 'in:' . implode(',', array_column(self::periodeModal(), 'nilai'))],
            'payment_date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:' . (preg_match('/^\d{4}-\d{2}$/', (string) $request->input('periode')) ? $request->input('periode') . '-01' : 'today')],
            'rekening_id' => $this->aturanRekening($branch->id),
            'notes' => ['nullable', 'string', 'max:255'],
            'bukti' => array_merge(['required'], Unggahan::ATURAN),
        ], [
            'periode.in' => 'Masuk setoran bulan hanya bulan ini atau bulan lalu.',
            'payment_date.before_or_equal' => 'Tanggal transfer tidak boleh di masa depan.',
            'payment_date.after_or_equal' => 'Tanggal transfer tidak boleh sebelum bulan setorannya.',
            'rekening_id.required' => 'Pilih rekening tujuan.',
        ] + Unggahan::pesan('bukti'));

        $periode = $data['periode'];
        if (self::modalTerkunci($periode)) {
            throw ValidationException::withMessages(['periode' => "Pinjaman modal bulan {$periode} sudah dikunci kasir pusat."]);
        }

        [$pinjaman, $info, $hasil] = $this->bagiModal($branch->id, (int) $data['nominal'], $periode, $data['payment_date']);
        if ($pinjaman->isEmpty()) {
            throw ValidationException::withMessages(['nominal' => 'Tidak ada pinjaman modal aktif.']);
        }
        if ($hasil['lebih'] > 0) {
            $maks = (int) $data['nominal'] - $hasil['lebih'];
            throw ValidationException::withMessages(['nominal' => 'Nominal melebihi total sisa pokok + jasa (maks Rp ' . number_format($maks, 0, ',', '.') . ').']);
        }

        // Diunggah sesudah semua validasi lolos supaya tidak ada file yatim.
        $bukti = Unggahan::simpan($request->file('bukti'), 'modal-bukti', 'bukti');
        $slip = (string) \Illuminate\Support\Str::uuid();

        DB::transaction(function () use ($info, $hasil, $data, $bukti, $slip, $periode) {
            foreach ($hasil['bagian'] as $id => $b) {
                DB::table('tb_capital_loan_payments')->insert([
                    'tb_capital_loan_id' => $id,
                    'slip' => $slip,
                    'amount_principal' => $b['pokok'],
                    'amount_jasa_modal' => $b['jasa'],
                    'payment_date' => $data['payment_date'],
                    'periode' => $periode,
                    'rekening_id' => (int) $data['rekening_id'],
                    'notes' => $data['notes'] ?? null,
                    'created_by' => auth()->id(),
                    'bukti_path' => $bukti,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('tb_capital_loans')->where('id', $id)
                    ->update(['status' => $info[$id]['sisa'] - $b['pokok'] > 0 ? 'active' : 'paid', 'updated_at' => now()]);
            }
        });

        return back()->with('message', 'Pembayaran pinjaman modal dicatat. Pembagiannya bisa dipindah staf kontrol.');
    }

    /**
     * Pindah Sisa (app_laravel, mas 2026-10-29): sisa pokok satu pinjaman dipindah ke kantor
     * lain = baris bayar penutup di kantor asal (pindah_ke) + pinjaman baru di kantor tujuan
     * (pindahan_dari). Keduanya BUKAN uang: tidak ikut pokok/jasa bulan ini & riwayat, dan
     * hanya dibatalkan dari app_laravel (hapus baris pindah_ke -> pinjaman pindahan ikut).
     * Kolomnya dari migrasi app_laravel 2026_10_29_100000; sebelum itu dilewati.
     */
    private static function adaPindahSisa(): bool
    {
        static $ada;

        return $ada ??= Schema::hasColumn('tb_capital_loan_payments', 'pindah_ke');
    }

    /** Slip angsuran modal boleh dihapus: penginput berhak, bulannya belum dikunci, dan slip TERAKHIR kantor (alokasi slip sesudahnya bergantung padanya). */
    private function bolehHapusModal(int $paymentId): bool
    {
        $p = DB::table('tb_capital_loan_payments as p')->join('tb_capital_loans as l', 'l.id', '=', 'p.tb_capital_loan_id')
            ->where('p.id', $paymentId)->first(['p.periode', 'l.branch_id', ...(self::adaPindahSisa() ? ['p.pindah_ke'] : [])]);
        // Baris Pindah Sisa: hapus di sini meninggalkan pinjaman pindahan (sisa dobel).
        if (!$p || !empty($p->pindah_ke) || !$this->bolehBayar((int) $p->branch_id)) {
            return false;
        }
        if (self::modalTerkunci($p->periode)) {
            return false;
        }
        $terakhir = DB::table('tb_capital_loan_payments as p')->join('tb_capital_loans as l', 'l.id', '=', 'p.tb_capital_loan_id')
            ->where('l.branch_id', $p->branch_id)->max('p.id');
        $slip = fn($id) => DB::table('tb_capital_loan_payments')->where('id', $id)->value(DB::raw('COALESCE(slip, id)'));

        return (string) $slip($terakhir) === (string) $slip($paymentId);
    }

    /** Hapus satu slip angsuran modal (semua barisnya); status pinjaman dihitung ulang dari sisa pokok. */
    public function hapusModal(int $id)
    {
        abort_unless($this->bolehHapusModal($id), 403, 'Slip ini tidak bisa dihapus (bukan slip terakhir / bulan dikunci / tanpa hak).');
        $slip = DB::table('tb_capital_loan_payments')->where('id', $id)->value('slip');
        $baris = DB::table('tb_capital_loan_payments')->when($slip, fn($q) => $q->where('slip', $slip), fn($q) => $q->where('id', $id))->get();

        DB::transaction(function () use ($baris) {
            DB::table('tb_capital_loan_payments')->whereIn('id', $baris->pluck('id'))->delete();
            foreach ($baris->pluck('tb_capital_loan_id')->unique() as $loanId) {
                $pokok = (int) DB::table('tb_capital_loans')->where('id', $loanId)->value('amount');
                $bayar = (int) DB::table('tb_capital_loan_payments')->where('tb_capital_loan_id', $loanId)->sum('amount_principal');
                DB::table('tb_capital_loans')->where('id', $loanId)->update(['status' => $pokok - $bayar > 0 ? 'active' : 'paid', 'updated_at' => now()]);
            }
        });

        $bukti = $baris->first()?->bukti_path;
        if ($bukti && !DB::table('tb_capital_loan_payments')->where('bukti_path', $bukti)->exists()) {
            Storage::disk(Unggahan::DISK)->delete($bukti);
        }

        return back()->with('message', 'Angsuran pinjaman modal dihapus.');
    }

    /**
     * Tambah pinjaman modal kantor aktif dengan bukti transfer masuk (mas 2026-10-22),
     * = app_laravel storeCapitalLoan: jenis selalu Pinjaman Modal (Modal Awal dicatat
     * pusat); semua sumber termasuk Pusat (= app_laravel); kunci bulanan modal berlaku.
     */
    public function tambahModal(Request $request)
    {
        $branch = $this->kantor();
        abort_unless($this->bolehBayar($branch->id), 403, 'Input pinjaman modal untuk kasir, staf kontrol, pusat, dan superuser.');
        $data = $request->validate([
            'source' => ['required', 'in:' . implode(',', array_keys(self::SUMBER_MODAL))],
            'amount' => ['required', 'integer', 'min:1'],
            'loan_date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:255'],
            'bukti' => array_merge(['required'], Unggahan::ATURAN),
        ], ['loan_date.before_or_equal' => 'Tanggal pinjaman tidak boleh di masa depan.'] + Unggahan::pesan('bukti'));

        $periode = substr((string) $data['loan_date'], 0, 7);
        if (DB::table('contribution_locks')->where('module', 'modal')->whereNull('branch_id')->where('period', $periode)->exists()) {
            throw ValidationException::withMessages(['amount' => "Pinjaman modal bulan {$periode} sudah dikunci kasir pusat."]);
        }

        // Baris dulu (id = nama file bukti), lalu unggah; gagal unggah -> baris batal.
        DB::transaction(function () use ($request, $branch, $data) {
            $id = DB::table('tb_capital_loans')->insertGetId([
            'branch_id' => $branch->id,
            'source' => $data['source'],
            'jenis' => JasaModal::PINJAMAN,
            'amount' => (int) $data['amount'],
            'loan_date' => $data['loan_date'],
            'status' => 'active',
            'notes' => $data['notes'] ?? null,
            'created_by' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
            ]);
            Unggahan::simpan($request->file('bukti'), rtrim(self::BUKTI_PINJAMAN, '/'), 'bukti', (string) $id);
        });

        return back()->with('message', 'Pinjaman modal dicatat.');
    }

    /** Bukti transfer pinjaman modal: nama tetap per id (tanpa kolom di tb_capital_loans, mas 2026-10-23). */
    private const BUKTI_PINJAMAN = 'modal-pinjaman-bukti/';

    /**
     * Pinjaman modal boleh dihapus (= app_laravel destroyCapitalLoan): jenis Pinjaman Modal (Modal
     * Awal dicatat pusat), hak input, bulan belum dikunci, dan transaksi
     * TERAKHIR buku sumbernya (tidak ada angsuran sumber itu sesudahnya).
     */
    private function bolehHapusPinjaman(int $loanId): bool
    {
        $l = DB::table('tb_capital_loans')->find($loanId);
        // Pinjaman hasil Pindah Sisa dibatalkan dari kantor asal (app_laravel), bukan dihapus di sini.
        if (!$l || !empty($l->pindahan_dari) || $l->jenis !== JasaModal::PINJAMAN || !$this->bolehBayar((int) $l->branch_id)) {
            return false;
        }
        if (DB::table('contribution_locks')->where('module', 'modal')->whereNull('branch_id')->where('period', substr((string) $l->loan_date, 0, 7))->exists()) {
            return false;
        }
        $terakhir = DB::table('tb_capital_loans')->where('branch_id', $l->branch_id)->where('source', $l->source)
            ->orderByDesc('loan_date')->orderByDesc('id')->first();
        $bayar = DB::table('tb_capital_loan_payments as p')->join('tb_capital_loans as l', 'l.id', '=', 'p.tb_capital_loan_id')
            ->where('l.branch_id', $l->branch_id)->where('l.source', $l->source)
            ->orderByDesc('p.payment_date')->orderByDesc('p.id')->first(['p.payment_date', 'p.created_at']);
        $tglPinjaman = Carbon::parse($terakhir->loan_date)->toDateString();
        $bayarLebihBaru = $bayar && (Carbon::parse($bayar->payment_date)->toDateString() > $tglPinjaman
            || (Carbon::parse($bayar->payment_date)->toDateString() === $tglPinjaman && $bayar->created_at >= $terakhir->created_at));

        return (int) $terakhir->id === $loanId && !$bayarLebihBaru;
    }

    /** Hapus satu pinjaman modal (salah input) beserta foto bukti transfernya. */
    public function hapusPinjaman(int $id)
    {
        abort_unless($this->bolehHapusPinjaman($id), 403, 'Pinjaman ini tidak bisa dihapus (bukan transaksi terakhir / bulan dikunci / tanpa hak).');
        DB::table('tb_capital_loans')->where('id', $id)->delete();
        try {
            Storage::disk(Unggahan::DISK)->delete(self::BUKTI_PINJAMAN . $id);
        } catch (\Throwable $e) {
            report($e); // baris sudah terhapus; file yatim tidak menghalangi
        }

        return back()->with('message', 'Pinjaman modal dihapus.');
    }

    /** Pratinjau pembagian satu nominal (JSON) - angka yang sama dengan yang disimpan bayarModal. */
    public function pratinjauModal(Request $request)
    {
        $branch = $this->kantor();
        abort_unless($this->bolehBayar($branch->id), 403);
        $data = $request->validate(['nominal' => ['required', 'integer', 'min:0'], 'periode' => ['required', 'date_format:Y-m'], 'payment_date' => ['required', 'date']]);
        [$pinjaman, $info, $hasil] = $this->bagiModal($branch->id, (int) $data['nominal'], $data['periode'], $data['payment_date']);

        return response()->json([
            'rincian' => $pinjaman->filter(fn($l) => isset($hasil['bagian'][$l->id]))->values()->map(fn($l) => [
                'id' => $l->id,
                'label' => $this->labelPinjaman($l),
                'tempo' => $info[$l->id]['tempo'],
            ] + $hasil['bagian'][$l->id]),
            'lebih' => $hasil['lebih'],
        ]);
    }

    /**
     * Jasa & tempo dihitung untuk bulan $periode (masuk setoran bulan); sisa pokok per
     * tanggal transfer $tanggal.
     *
     * @return array{0:\Illuminate\Support\Collection,1:array,2:array} pinjaman aktif, info JasaModal, alokasi
     */
    private function bagiModal(int $branchId, int $nominal, string $periode, string $tanggal): array
    {
        $pinjaman = DB::table('tb_capital_loans')->where('branch_id', $branchId)->where('status', 'active')
            ->where('loan_date', '<=', $tanggal)
            ->orderBy('loan_date')->orderBy('id')->get(['id', 'amount', 'loan_date', 'source', 'jenis']);
        $info = JasaModal::perPinjaman($pinjaman, $periode . '-01', $tanggal);

        return [$pinjaman, $info, JasaModal::alokasi($pinjaman, $info, $nominal)];
    }

    private static function modalTerkunci(string $periode): bool
    {
        return DB::table('contribution_locks')->where('module', 'modal')->whereNull('branch_id')->where('period', $periode)->exists();
    }

    /**
     * Pilihan "masuk setoran bulan": bulan ini, atau bulan lalu selama belum dikunci. Bawaan
     * bulan lalu di minggu pertama (tanggal 1-7), selain itu bulan ini (mas 2026-11-30).
     *
     * @return array<int,array{nilai:string,label:string,bawaan:bool}>
     */
    private static function periodeModal(): array
    {
        return self::pilihanPeriode(fn(string $p) => self::modalTerkunci($p));
    }

    /** @param  callable(string):bool  $terkunci */
    private static function pilihanPeriode(callable $terkunci): array
    {
        // Bulan yang terkunci (kunci pusat / goro sudah dibagi) tidak ditawarkan sama sekali.
        $ini = now()->startOfMonth();
        $lalu = $ini->copy()->subMonthNoOverflow();
        $pilihan = array_values(array_filter([$lalu, $ini], fn($b) => !$terkunci($b->format('Y-m'))));
        $bawaan = count($pilihan) === 2 ? (now()->day <= 7 ? 0 : 1) : 0;

        return array_map(fn($b, $i) => ['nilai' => $b->format('Y-m'), 'label' => $b->locale('id')->isoFormat('MMMM Y'), 'bawaan' => $i === $bawaan], $pilihan, array_keys($pilihan));
    }

    private function labelPinjaman(object $l): string
    {
        return ($l->jenis === JasaModal::MODAL_AWAL ? 'Modal Awal' : self::BUKU_MODAL[$l->source] ?? $l->source)
            . ' ' . Carbon::parse($l->loan_date)->locale('id')->isoFormat('D MMM YY');
    }

    /** Halaman detail Tabungan Goro Umrah kantor aktif: rekap per bulan setahun + semua setoran. */
    public function detailUmrah(Request $request)
    {
        abort_unless(\App\Helpers\AppHelper::bolehAdmKantor(auth()->user()), 403);
        $branch = $this->kantor();
        $tahun = $request->input('tahun');
        $tahunFilter = preg_match('/^\d{4}$/', (string) $tahun) ? (int) $tahun : null;

        $query = DB::table('goro_umroh_setoran as s')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->leftJoin('employees as e', 'e.id', '=', 'u.employee_id')
            ->where('s.branch_id', $branch->id);

        if ($tahunFilter) {
            $query->whereYear('s.tanggal', $tahunFilter);
        }

        $setoran = $query
            ->orderByDesc('s.tanggal')
            ->orderByDesc('s.id')
            ->get(['s.id', 's.tanggal', 's.amount', 's.notes', 's.bukti_path', DB::raw('COALESCE(e.nama_karyawan, u.username) as oleh')]);

        $tahunAda = DB::table('goro_umroh_setoran')
            ->where('branch_id', $branch->id)
            ->selectRaw('DISTINCT YEAR(tanggal) t')
            ->orderByDesc('t')
            ->pluck('t');

        $totalAkumulasi = (int) DB::table('goro_umroh_setoran')->where('branch_id', $branch->id)->sum('amount');
        $bulanTerkunci = DB::table('contribution_locks')
            ->where('module', 'goro')
            ->where('branch_id', $branch->id)
            ->pluck('period')
            ->all();
        $bolehHapus = $this->bolehBayar($branch->id);

        return \Inertia\Inertia::render('Kasir/Dashboard/GoroUmrah', [
            'unit' => $branch->unit,
            'wilayah' => $branch->wilayah,
            'tahun' => $tahunFilter ? (string) $tahunFilter : 'semua',
            'tahun_ada' => $tahunAda,
            'total' => $totalAkumulasi,
            'total_tampil' => (int) $setoran->sum('amount'),
            'can_manage' => $bolehHapus,
            'setoran' => $setoran->map(fn($x) => [
                'id' => $x->id,
                'tanggal' => Carbon::parse($x->tanggal)->toDateString(),
                'nominal' => (int) $x->amount,
                'catatan' => $x->notes,
                'oleh' => $x->oleh,
                'bukti' => $x->bukti_path ? route('dashboard.kasir.bukti', ['umrah', $x->id]) : null,
                'can_delete' => $bolehHapus && !in_array(substr((string) $x->tanggal, 0, 7), $bulanTerkunci),
            ]),
        ]);
    }

    /**
     * Resume Tugas Harian (mas 2026-11-30): Rekap Setoran DO, Kas & Angsuran Motor satu bulan,
     * angka sama dengan halaman Setoran Kantor app_laravel:
     *  - drop: per hari kerja, isian staf kontrol (regional_circulation_recaps.drop) kalau ada,
     *    selain itu sistem (nominal_drop pinjaman sukses, tanpa nasabah saldo awal migrasi);
     *  - DO / Kas: setoran berperiode bulan itu; global = DO + Kas;
     *  - pengembalian & jasa modal: per tanggal transfer, tanpa Pindah Sisa;
     *  - angsuran motor: per tanggal bayar, motor di kantor ini (lokasi terakhir); "ke" per motor
     *    (beda-beda ditulis 8/1), "Lunas" kalau angsuran terakhirnya lunas bulan itu.
     */
    public function resumeSetoran(Request $request)
    {
        abort_unless(\App\Helpers\AppHelper::bolehAdmKantor(auth()->user()), 403);
        $branch = $this->kantor();
        $bulan = $this->bulan($request->input('bulan'));
        $periode = $bulan->format('Y-m');
        $awal = $bulan->copy()->startOfMonth()->toDateString();
        $akhir = $bulan->copy()->endOfMonth()->toDateString();

        $gids = DB::table('transaction_loan_officer_groupings')->where('branch_id', $branch->id)->pluck('id');
        $sistem = DB::table('transaction_loans as l')->whereIn('l.transaction_loan_officer_grouping_id', $gids)
            ->where('l.status', 'success')->whereBetween('l.drop_date', [$awal, $akhir])
            ->whereNotExists(fn($q) => $q->from('transaction_saldo_adjustments as sa')->whereColumn('sa.transaction_loan_id', 'l.id')->where('sa.jenis', 'saldo_awal'))
            ->groupBy('l.drop_date')->selectRaw('l.drop_date d, SUM(l.nominal_drop) n')->pluck('n', 'd')
            ->mapWithKeys(fn($n, $d) => [Carbon::parse($d)->toDateString() => (int) $n]);
        $isian = DB::table('regional_circulation_recaps')->where('branch_id', $branch->id)->whereBetween('tanggal', [$awal, $akhir])
            ->whereNotNull('drop')->pluck('drop', 'tanggal')->mapWithKeys(fn($n, $d) => [Carbon::parse($d)->toDateString() => (int) $n]);
        $drop = $isian->union($sistem)->sum();

        $setoran = DB::table('setoran_kantor_transactions')->where('branch_id', $branch->id)->where('periode', $periode)
            ->selectRaw('COALESCE(SUM(amount_do), 0) do_, COALESCE(SUM(amount_kas), 0) kas')->first();
        $modal = DB::table('tb_capital_loan_payments as p')->join('tb_capital_loans as l', 'l.id', '=', 'p.tb_capital_loan_id')
            ->where('l.branch_id', $branch->id)->whereBetween('p.payment_date', [$awal, $akhir])
            ->when(self::adaPindahSisa(), fn($q) => $q->whereNull('p.pindah_ke'))
            ->selectRaw('COALESCE(SUM(p.amount_principal), 0) pokok, COALESCE(SUM(p.amount_jasa_modal), 0) jasa')->first();

        $lokasi = DB::table('inv_locations')->selectRaw('MAX(id) id')->groupBy('asset_id');
        $motor = DB::table('inv_vehicle_loan_payments as p')->join('inv_vehicle_loans as vl', 'vl.id', '=', 'p.loan_id')
            ->join('inv_locations as loc', 'loc.asset_id', '=', 'vl.asset_id')->joinSub($lokasi, 'akhir', fn($j) => $j->on('akhir.id', '=', 'loc.id'))
            ->where('loc.branch_id', $branch->id)->whereBetween('p.tanggal_bayar', [$awal, $akhir])
            ->get(['p.loan_id', 'p.angsuran_ke', 'p.nominal', 'vl.tenor']);
        $ke = $motor->groupBy('loan_id')->map(fn($g) => (int) $g->max('angsuran_ke') >= (int) $g->first()->tenor && (int) $g->first()->tenor > 0
            ? 'Lunas' : (string) $g->max('angsuran_ke'))->unique()->values();

        return response()->json([
            'periode' => $periode,
            'drop' => (int) $drop,
            'do' => (int) $setoran->do_,
            'kas' => (int) $setoran->kas,
            'global' => (int) $setoran->do_ + (int) $setoran->kas,
            'pengembalian_modal' => (int) $modal->pokok,
            'jasa_modal' => (int) $modal->jasa,
            'angsuran_motor' => (int) $motor->sum('nominal'),
            'ke' => $ke->isEmpty() ? null : $ke->implode('/'),
        ]);
    }

    /** Halaman detail Setoran DO & Kas kantor aktif: semua setoran, filter tahun periode (masuk setoran bulan). */
    public function detailSetoran(Request $request)
    {
        abort_unless(\App\Helpers\AppHelper::bolehAdmKantor(auth()->user()), 403);
        $branch = $this->kantor();
        $tahun = preg_match('/^\d{4}$/', (string) $request->input('tahun')) ? (string) $request->input('tahun') : null;

        $setoran = DB::table('setoran_kantor_transactions as s')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->leftJoin('employees as e', 'e.id', '=', 'u.employee_id')
            ->leftJoin('rekening_tujuan as r', 'r.id', '=', 's.rekening_id')
            ->where('s.branch_id', $branch->id)
            ->when($tahun, fn($q) => $q->where('s.periode', 'like', $tahun . '-%'))
            ->orderByDesc('s.periode')->orderByDesc('s.tanggal')->orderByDesc('s.id')
            ->get(['s.id', 's.branch_id', 's.periode', 's.tanggal', 's.amount', 's.amount_do', 's.amount_kas', 's.notes', 's.bukti_path',
                'r.nomor as rekening', DB::raw('COALESCE(e.nama_karyawan, u.username) as oleh')]);
        $terkunci = DB::table('contribution_locks')->where('module', 'setoran_kantor')->where('branch_id', $branch->id)->pluck('period')->all();

        return \Inertia\Inertia::render('Kasir/Dashboard/SetoranKantor', [
            'unit' => $branch->unit,
            'wilayah' => $branch->wilayah,
            'tahun' => $tahun ?? 'semua',
            'tahun_ada' => DB::table('setoran_kantor_transactions')->where('branch_id', $branch->id)
                ->selectRaw('DISTINCT LEFT(periode, 4) t')->orderByDesc('t')->pluck('t'),
            'total' => (int) DB::table('setoran_kantor_transactions')->where('branch_id', $branch->id)->sum('amount'),
            'setoran' => $setoran->map(fn($x) => [
                'id' => $x->id,
                'periode' => $x->periode,
                'tanggal' => Carbon::parse($x->tanggal)->toDateString(),
                'nominal' => (int) $x->amount,
                'do' => (int) $x->amount_do,
                'kas' => (int) $x->amount_kas,
                'rekening' => $x->rekening,
                'catatan' => $x->notes,
                'oleh' => $x->oleh,
                'terkunci' => in_array($x->periode, $terkunci, true),
                'hapus' => $this->bolehHapusSetoran($x) ? route('dashboard.kasir.setoran.destroy', $x->id) : null,
                'bukti' => $x->bukti_path ? route('dashboard.kasir.bukti', ['setoran', $x->id]) : null,
            ]),
        ]);
    }

    /** Halaman detail Pinjaman Modal kantor aktif per sumber: daftar pinjaman + riwayat angsuran. */
    public function detailModal(Request $request)
    {
        abort_unless(\App\Helpers\AppHelper::bolehAdmKantor(auth()->user()), 403);
        $branch = $this->kantor();
        // Tab buku (= drawer app_laravel, mas 2026-10-21): Semua | Pusat | Hertawan | Sherly |
        // Modal Awal. Modal Awal hanya di bukunya sendiri, tidak di buku sumbernya.
        $buku = (string) $request->input('sumber');
        $buku = $buku === 'semua' || array_key_exists($buku, self::BUKU_MODAL) ? $buku : 'semua';

        $q = DB::table('tb_capital_loans')->where('branch_id', $branch->id);
        $pinjaman = ($buku === 'semua' ? $q : $this->pinjamanBuku($q, $buku))
            ->orderByDesc('loan_date')->orderByDesc('id')->get(['id', 'amount', 'loan_date', 'status', 'notes', 'source', 'jenis']);
        // Jasa dihitung atas SEMUA pinjaman kantor (pembulatan total per kantor), lalu dipilih bukunya.
        $info = JasaModal::perPinjaman(DB::table('tb_capital_loans')->where('branch_id', $branch->id)
            ->get(['id', 'amount', 'loan_date', 'source', 'jenis']), now());
        $bayar = DB::table('tb_capital_loan_payments as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.created_by')
            ->leftJoin('employees as e', 'e.id', '=', 'u.employee_id')
            ->whereIn('p.tb_capital_loan_id', $pinjaman->pluck('id'))
            ->orderByDesc('p.payment_date')->orderByDesc('p.id')
            ->get(['p.id', 'p.tb_capital_loan_id', 'p.amount_principal', 'p.amount_jasa_modal', 'p.payment_date', 'p.periode', 'p.notes', 'p.bukti_path', DB::raw('COALESCE(e.nama_karyawan, u.username) as oleh')]);
        $pokokPer = $bayar->groupBy('tb_capital_loan_id')->map(fn($g) => (int) $g->sum('amount_principal'));

        $daftar = $pinjaman->map(fn($l) => [
            'id' => $l->id,
            'tanggal' => Carbon::parse($l->loan_date)->toDateString(),
            'jumlah' => (int) $l->amount,
            'dibayar' => $pokokPer[$l->id] ?? 0,
            'sisa' => max(0, (int) $l->amount - ($pokokPer[$l->id] ?? 0)),
            'status' => $l->status,
            'catatan' => $l->notes,
            'jasa_wajib' => $info[$l->id]['wajib'], // bulan berjalan; Pusat selalu 0
            // Belum bulan ke-4 / Pusat (dan belum ada jasa dibayar bulan ini) -> jasa tidak ditampilkan.
            'jasa_berlaku' => $info[$l->id]['seharusnya'] > 0 || $info[$l->id]['dibayar'] > 0,
            'wajib_mulai' => $info[$l->id]['tempo'] ? JasaModal::wajibMulai($l->loan_date) : null,
            'sumber' => self::SUMBER_MODAL[$l->source] ?? $l->source,
            'jenis' => JasaModal::LABEL[$l->jenis] ?? $l->jenis,
            'bukti' => Unggahan::ada(self::BUKTI_PINJAMAN . $l->id) ? route('dashboard.kasir.bukti', ['pinjaman', $l->id]) : null,
            'hapus' => $this->bolehHapusPinjaman($l->id) ? route('dashboard.kasir.modal.pinjaman.destroy', $l->id) : null,
        ]);

        return \Inertia\Inertia::render('Kasir/Dashboard/PinjamanModal', [
            'unit' => $branch->unit,
            'sumber' => $buku,
            'sumber_ada' => collect(['semua' => 'Semua'] + self::BUKU_MODAL)->map(fn($judul, $k) => ['kunci' => $k, 'judul' => $judul])->values(),
            // Form Tambah pinjaman modal: semua sumber (kasir boleh Pusat juga, = app_laravel).
            // Pusat paling bawah supaya bukan pilihan bawaan.
            'boleh_tambah' => $this->bolehBayar($branch->id),
            'sumber_tambah' => collect(array_merge(array_diff_key(self::SUMBER_MODAL, ['pusat' => 1]), ['pusat' => self::SUMBER_MODAL['pusat']]))
                ->map(fn($judul, $k) => ['kunci' => $k, 'judul' => $judul])->values(),
            'ringkas' => [
                'total_pinjaman' => (int) $daftar->sum('jumlah'),
                'total_pokok' => (int) $bayar->sum('amount_principal'),
                'total_jasa' => (int) $bayar->sum('amount_jasa_modal'),
                'sisa' => (int) $daftar->sum('sisa'),
                'jasa_wajib' => $daftar->contains('jasa_berlaku', true) ? (int) $daftar->sum('jasa_wajib') : null,
            ],
            'pinjaman' => $daftar,
            'angsuran' => $bayar->map(fn($p) => [
                'id' => $p->id,
                'pinjaman_id' => $p->tb_capital_loan_id,
                'tanggal' => Carbon::parse($p->payment_date)->toDateString(),
                'periode' => $p->periode,
                'pokok' => (int) $p->amount_principal,
                'jasa' => (int) $p->amount_jasa_modal,
                'catatan' => $p->notes,
                'oleh' => $p->oleh,
                'bukti' => $p->bukti_path ? route('dashboard.kasir.bukti', ['modal', $p->id]) : null,
                // Hapus satu slip penuh (semua barisnya), hanya slip terakhir & bulan belum dikunci.
                'hapus' => $this->bolehHapusModal($p->id) ? route('dashboard.kasir.modal.destroy', $p->id) : null,
            ]),
        ]);
    }

    /** Foto bukti transfer (tb / bop / umrah / modal) kantor yang boleh diakses. */
    public function bukti(string $modul, int $id)
    {
        abort_unless(\App\Helpers\AppHelper::bolehAdmKantor(auth()->user()), 403);
        $tabel = ['tb' => 'tb_contributions', 'bop' => 'ops_bop_contributions', 'umrah' => 'goro_umroh_setoran', 'modal' => 'tb_capital_loan_payments', 'pinjaman' => 'tb_capital_loans', 'setoran' => 'setoran_kantor_transactions'][$modul] ?? abort(404);
        $baris = DB::table($tabel)->find($id) ?? abort(404);
        if ($modul === 'pinjaman') {
            $baris->bukti_path = self::BUKTI_PINJAMAN . $baris->id;
        }
        if ($modul === 'modal') {
            $baris->branch_id = DB::table('tb_capital_loans')->where('id', $baris->tb_capital_loan_id)->value('branch_id');
        }
        $boleh = Branch::getAllowedBranchIds(auth()->user());
        abort_unless($boleh === null || in_array((int) $baris->branch_id, $boleh), 403, 'Anda tidak memiliki akses ke kantor ini.');

        return Unggahan::tampilkan($baris->bukti_path, 'File bukti tidak ditemukan.');
    }

    // ------------------------------------------------------------------

    /**
     * Rekening tujuan yang boleh dipakai kantor ini, = app_laravel RekeningTujuan::aturan.
     * Rekening tanpa baris di rekening_tujuan_branch berlaku untuk semua kantor.
     */
    private function rekeningKantor(int $branchId): \Closure
    {
        $kaitan = fn($s) => $s->from('rekening_tujuan_branch as rb')->whereColumn('rb.rekening_id', 'rekening_tujuan.id');

        return fn($q) => $q->whereNull('rekening_tujuan.deleted_at')->where(fn($w) => $w
            ->whereNotExists($kaitan)
            ->orWhereExists(fn($s) => $kaitan($s)->where('rb.branch_id', $branchId)));
    }

    private function aturanRekening(int $branchId): array
    {
        return ['required', \Illuminate\Validation\Rule::exists('rekening_tujuan', 'id')->where($this->rekeningKantor($branchId))];
    }

    private function kantor(): Branch
    {
        $branchId = (int) AuthScope::resolve()->branch_id;
        $boleh = Branch::getAllowedBranchIds(auth()->user());
        abort_unless($boleh === null || in_array($branchId, $boleh), 403, 'Cabang ini bukan cabang Anda.');

        return Branch::findOrFail($branchId);
    }

    private function bulan($nilai): Carbon
    {
        return preg_match('/^\d{4}-\d{2}$/', (string) $nilai) ? Carbon::parse($nilai . '-01') : Carbon::now()->startOfMonth();
    }

    /** Input pembayaran: kasir, staf kontrol, pusat, superuser (mas 2026-10-15), untuk kantor yang boleh diakses. */
    private function bolehBayar(int $branchId): bool
    {
        $user = auth()->user();
        if (!$user->hasAnyRole(['kasir', 'stafkontrol', 'pusat', 'superuser'])) {
            return false;
        }
        $boleh = Branch::getAllowedBranchIds($user);

        return $boleh === null || in_array($branchId, $boleh);
    }

    private function terkunci(string $modul, int $branchId, string $periode): bool
    {
        return DB::table('contribution_locks')->where('module', $modul)->where('branch_id', $branchId)->where('period', $periode)->exists();
    }

    /** = app_laravel ContributionLock::pastikanTerbuka. */
    private function pastikanTerbuka(string $modul, int $branchId, string $periode): void
    {
        if ($this->terkunci($modul, $branchId, $periode)) {
            throw ValidationException::withMessages(['bukti' => "Bulan {$periode} untuk kantor ini sudah dikunci. Minta kasir pusat membuka kuncinya."]);
        }
    }

    /** = app_laravel IuranGabunganController::masaTenggangTb. */
    private function tenggangTb(Branch $branch, string $periode): bool
    {
        $buka = $branch->opening_date ? Carbon::parse($branch->opening_date) : Carbon::parse('2026-01-01');
        $bulan = Carbon::parse($periode . '-01');

        return $bulan->lt($buka) || $buka->diffInMonths($bulan) < 3;
    }

    /** = app_laravel IuranGabunganController::masaTenggangBop. */
    private function tenggangBop(Branch $branch): bool
    {
        return $branch->opening_date && Carbon::parse($branch->opening_date)->diffInMonths(Carbon::now()) < 3;
    }

    /** Tugas kasir hari ini: kunci/TTD Rekap 1, ACC KM, iuran bulan ini. */
    private function tugas(int $branchId): array
    {
        $hariIni = Carbon::today();
        $ids = DB::table('transaction_loan_officer_groupings')->where('branch_id', $branchId)->pluck('id');
        $migrasi = \App\Helpers\AgregasiScope::pakaiAgregatBaru($branchId, $hariIni);
        $harian = $migrasi
            ? DB::table('transaction_daily_closings')->whereIn('transaction_loan_officer_grouping_id', $ids)->whereDate('date', $hariIni)
                ->selectRaw('SUM(kepala_approval_at IS NOT NULL) km, SUM(kasir_lock_at IS NOT NULL) kasir')->first()
            : DB::table('transaction_daily_recaps')->whereIn('transaction_loan_officer_grouping_id', $ids)->whereDate('date', $hariIni)
                ->selectRaw('SUM(daily_kepala_approval IS NOT NULL) km, SUM(daily_kasir_approval IS NOT NULL) kasir')->first();
        $periode = $hariIni->format('Y-m');

        return [
            'tanggal' => $hariIni->toDateString(),
            'hari_kerja' => \App\Models\WorkDay::hariKerja($hariIni),
            'kelompok' => $ids->count(),
            'acc_km' => (int) ($harian->km ?? 0),
            'kunci' => (int) ($harian->kasir ?? 0),
            'migrasi' => $migrasi,
            'belum_kunci' => $migrasi ? \App\Helpers\Gembok::hariTerbuka($branchId) : \App\Helpers\Gembok::belumDikunciLama($branchId),
            'iuran_tb' => (int) DB::table('tb_contributions')->where('branch_id', $branchId)->where('period', $periode)->sum('amount'),
            'iuran_bop' => (int) DB::table('ops_bop_contributions')->where('branch_id', $branchId)->where('period', $periode)->sum('amount'),
            'target_tb' => self::TARGET_TABUNGAN,
            'target_bop' => self::TARGET_BOP,
        ];
    }

    /** Iuran bulanan ber-target (Tabungan 1 Juta / BOP). */
    private function iuran(string $tabel, string $modul, Branch $branch, Carbon $bulan, int $target, bool $tenggang): array
    {
        $periode = $bulan->format('Y-m');
        $baris = DB::table($tabel)->where('branch_id', $branch->id)->where('period', $periode);
        $dibayar = (int) (clone $baris)->sum('amount');
        $bolehHapus = $this->bolehBayar($branch->id) && !$this->terkunci($modul, $branch->id, $periode);
        $terakhirId = DB::table($tabel)->where('branch_id', $branch->id)
            ->orderByDesc('period')->orderByDesc('payment_date')->orderByDesc('id')->value('id');

        $status = 'belum';
        if ($tenggang && $dibayar === 0) {
            $status = 'tenggang';
        } elseif ($dibayar >= $target) {
            $status = 'lunas';
        } elseif ($dibayar > 0) {
            $status = 'kurang';
        }

        return [
            'target' => $target,
            'dibayar' => $dibayar,
            'kurang' => max(0, $target - $dibayar),
            'status' => $status,
            'tenggang' => $tenggang,
            'terkunci' => $this->terkunci($modul, $branch->id, $periode),
            'terakhir' => ($t = (clone $baris)->max('payment_date')) ? Carbon::parse($t)->toDateString() : null,
            'akumulasi' => (int) DB::table($tabel)->where('branch_id', $branch->id)->where('period', '<=', $periode)->sum('amount'),
            // Semua pembayaran bulan ini. Hapus = aturan TbContribution/BopContribution::destroy:
            // hanya transaksi terakhir kantor, bulannya belum dikunci.
            'riwayat' => (clone $baris)->orderByDesc('payment_date')->orderByDesc('id')
                ->get(['id', 'amount', 'payment_date', 'bukti_path'])
                ->map(fn($r) => [
                    'id' => $r->id,
                    'nominal' => (int) $r->amount,
                    'tanggal' => Carbon::parse($r->payment_date)->toDateString(),
                    'bukti' => $r->bukti_path ? route('dashboard.kasir.bukti', [$modul, $r->id]) : null,
                    'hapus' => $bolehHapus && $r->id === $terakhirId
                        ? route($modul === 'tb' ? 'tabungan.contributions.destroy' : 'bop.contributions.destroy', $r->id) : null,
                ]),
        ];
    }


    /** Pinjaman modal satu buku: sumber pusat/tawan/sherly TANPA modal awal, atau buku Modal Awal (semua sumber). */
    private function pinjamanBuku($query, string $buku)
    {
        return $buku === JasaModal::MODAL_AWAL
            ? $query->where('jenis', JasaModal::MODAL_AWAL)
            : $query->where('source', $buku)->where('jenis', '!=', JasaModal::MODAL_AWAL);
    }

    /**
     * Kartu Pinjaman Modal (satu kartu, mas 2026-10-21 revisi): per buku (Modal Awal, Hertawan,
     * Sherly, Pusat) sisa pokok + jasa 2% wajib bulan ini (null = belum ada yang lewat tempo /
     * Pusat) + bulan wajib pinjaman yang masih tempo; total jasa wajib & sisa; satu tombol Bayar.
     */
    private function modal(int $branchId, string $awal, string $akhir): array
    {
        $pinjaman = DB::table('tb_capital_loans')->where('branch_id', $branchId)->where('loan_date', '<=', $akhir)
            ->orderBy('loan_date')->orderBy('id')->get(['id', 'amount', 'loan_date', 'source', 'jenis', 'notes', ...(self::adaPindahSisa() ? ['pindahan_dari'] : [])]);
        $info = JasaModal::perPinjaman($pinjaman, $awal, $akhir);
        $aktif = $pinjaman->filter(fn($l) => $info[$l->id]['sisa'] > 0);
        $jasaAda = fn($l) => $info[$l->id]['seharusnya'] > 0 || $info[$l->id]['dibayar'] > 0;

        $urut = array_replace(array_flip([JasaModal::MODAL_AWAL, 'tawan', 'sherly', 'pusat']), self::BUKU_MODAL);
        $buku = collect($urut)->map(function ($judul, $kunci) use ($pinjaman, $aktif, $info, $jasaAda) {
            $isi = $pinjaman->filter(fn($l) => $kunci === JasaModal::MODAL_AWAL ? $l->jenis === JasaModal::MODAL_AWAL
                : $l->source === $kunci && $l->jenis !== JasaModal::MODAL_AWAL);
            $isiAktif = $aktif->intersectByKeys($isi);
            $tempo = $isiAktif->filter(fn($l) => $info[$l->id]['tempo']);

            return [
                'kunci' => $kunci,
                'judul' => $kunci === JasaModal::MODAL_AWAL ? $judul : str_replace('Pinjaman Modal', 'Pinjaman', $judul),
                'jumlah_aktif' => $isiAktif->count(),
                'sisa' => (int) $isiAktif->sum(fn($l) => $info[$l->id]['sisa']),
                'jasa_wajib' => $kunci !== 'pusat' && $isi->contains($jasaAda) ? (int) $isi->sum(fn($l) => $info[$l->id]['wajib']) : null,
                'tempo_sampai' => $tempo->isEmpty() ? null : JasaModal::wajibMulai($tempo->max('loan_date')),
            ];
        })->filter(fn($b) => $b['jumlah_aktif'] > 0 || $b['jasa_wajib'] !== null)->values();

        $bulanIni = DB::table('tb_capital_loan_payments as p')->join('tb_capital_loans as l', 'l.id', '=', 'p.tb_capital_loan_id')
            ->where('l.branch_id', $branchId)->whereBetween('p.payment_date', [$awal, $akhir])
            ->when(self::adaPindahSisa(), fn($q) => $q->whereNull('p.pindah_ke'));

        return [
            'buku' => $buku,
            'jumlah_aktif' => $aktif->count(),
            'sisa' => (int) $aktif->sum(fn($l) => $info[$l->id]['sisa']),
            'jasa_wajib' => $pinjaman->contains($jasaAda) ? (int) $pinjaman->sum(fn($l) => $info[$l->id]['wajib']) : null,
            'pokok_bulan_ini' => (int) (clone $bulanIni)->sum('p.amount_principal'),
            'jasa_bulan_ini' => (int) (clone $bulanIni)->sum('p.amount_jasa_modal'),
            'terakhir' => ($t = (clone $bulanIni)->max('p.payment_date')) ? Carbon::parse($t)->toDateString() : null,
            'boleh_bayar' => $this->bolehBayar($branchId),
            'periode_pilihan' => self::periodeModal(),
            'terkunci_modal' => DB::table('contribution_locks')->where('module', 'modal')->whereNull('branch_id')->where('period', substr($awal, 0, 7))->exists(),
            // Satu baris per slip (satu input kasir), bukti dari baris pertamanya.
            'riwayat' => (clone $bulanIni)->groupByRaw('COALESCE(p.slip, p.id)')
                ->selectRaw('MIN(p.id) id, SUM(p.amount_principal + p.amount_jasa_modal) nominal, MAX(p.payment_date) tanggal, MAX(p.bukti_path) bukti_path')
                ->orderByDesc('tanggal')->orderByDesc('id')->get()
                ->map(fn($r) => [
                    'id' => $r->id,
                    'nominal' => (int) $r->nominal,
                    'tanggal' => Carbon::parse($r->tanggal)->toDateString(),
                    'bukti' => $r->bukti_path ? route('dashboard.kasir.bukti', ['modal', $r->id]) : null,
                    'hapus' => $this->bolehHapusModal($r->id) ? route('dashboard.kasir.modal.destroy', $r->id) : null,
                ]),
            // Pinjaman yang masuk bulan ini (tambah pinjaman), hapus kalau boleh (mas 2026-10-27).
            'pinjaman_baru' => $pinjaman->filter(fn($l) => (string) $l->loan_date >= $awal && empty($l->pindahan_dari))->sortByDesc('id')->values()
                ->map(fn($l) => [
                    'id' => $l->id,
                    'nominal' => (int) $l->amount,
                    'tanggal' => Carbon::parse($l->loan_date)->toDateString(),
                    'keterangan' => $this->labelPinjaman($l),
                    'bukti' => Unggahan::ada(self::BUKTI_PINJAMAN . $l->id) ? route('dashboard.kasir.bukti', ['pinjaman', $l->id]) : null,
                    'hapus' => $this->bolehHapusPinjaman($l->id) ? route('dashboard.kasir.modal.pinjaman.destroy', $l->id) : null,
                ]),
        ];
    }

    /** SKSW: saldo SW / SK kantor per akhir bulan + mutasi bulan itu (void dikecualikan). */
    private function sksw(int $branchId, string $awal, string $akhir): array
    {
        $rows = DB::table('saving_transactions')
            ->where('branch_id', $branchId)->whereNull('voided_at')->where('transaction_date', '<=', $akhir)
            ->groupBy('jenis')
            ->selectRaw('jenis, SUM(debit - kredit) saldo,
                SUM(CASE WHEN transaction_date >= ? THEN debit ELSE 0 END) masuk,
                SUM(CASE WHEN transaction_date >= ? THEN kredit ELSE 0 END) keluar', [$awal, $awal])
            ->get()->keyBy('jenis');
        $ambil = fn($jenis, $k) => (int) ($rows[$jenis]->$k ?? 0);

        // Transaksi bulan ini. Hapus = SkswUnitController::hapus (batch bulan itu masih
        // terbuka, bukan data lama); mutasi cukup baris pertamanya (pasangannya ikut).
        $boleh = $this->bolehBayar($branchId);
        $mutasiPertama = [];
        $riwayat = \App\Models\SavingTransaction::with(['batch:id,status', 'rekening.employee:id,nama_karyawan'])
            ->where('branch_id', $branchId)->whereNull('voided_at')->whereBetween('transaction_date', [$awal, $akhir])
            ->orderBy('id')->get()
            ->map(function ($t) use ($boleh, &$mutasiPertama) {
                $pertama = !$t->mutasi_ref || !isset($mutasiPertama[$t->mutasi_ref]);
                if ($t->mutasi_ref) {
                    $mutasiPertama[$t->mutasi_ref] = true;
                }

                return [
                    'id' => $t->id,
                    'nominal' => (int) ($t->debit ?: $t->kredit),
                    'tanggal' => $t->transaction_date->toDateString(),
                    'keterangan' => trim(($t->rekening?->employee?->nama_karyawan ?? '') . ' · ' . $t->jenis . ($t->kredit > 0 ? ' keluar' : '')),
                    'hapus' => $boleh && $pertama && $t->batch_id && $t->batch?->status === 'open' ? route('sksw.hapus', $t->id) : null,
                ];
            })->reverse()->values();

        return [
            'saldo_sw' => $ambil('SW', 'saldo'),
            'saldo_sk' => $ambil('SK', 'saldo'),
            'masuk' => $ambil('SW', 'masuk') + $ambil('SK', 'masuk'),
            'keluar' => $ambil('SW', 'keluar') + $ambil('SK', 'keluar'),
            'riwayat' => $riwayat,
        ];
    }

    /**
     * Kendaraan aktif di kantor ini yang pajak (her) tahunannya sudah lewat atau jatuh tempo
     * <= 30 hari lagi (mas 2026-10-26). Selalu dihitung dari HARI INI, tidak ikut pilihan bulan.
     */
    private function pajakKendaraan(int $branchId): array
    {
        $hariIni = Carbon::today();

        return \App\Models\InvVehicle::query()
            ->with(['asset:id,name,status,category_id', 'asset.currentLocation']) // tanpa pilih kolom: latestOfMany join ke tabelnya sendiri -> 'asset_id' ambigu (prod 2026-10-26)
            ->whereHas('asset', fn($q) => $q->where('status', 'aktif')->where('category_id', \App\Models\InvCategory::KENDARAAN)
                ->whereHas('currentLocation', fn($l) => $l->where('branch_id', $branchId)))
            ->whereDate('tanggal_pajak_tahunan', '<=', $hariIni->copy()->addDays(30))
            ->orderBy('tanggal_pajak_tahunan')
            ->get()
            ->map(fn($v) => [
                'asset_id' => $v->asset_id,
                'plat' => $v->plat_nomor,
                'nama' => $v->asset?->name,
                'pengguna' => $v->asset?->currentLocation?->pengguna,
                'tanggal' => $v->tanggal_pajak_tahunan->toDateString(),
                'sisa_hari' => (int) $hariIni->diffInDays($v->tanggal_pajak_tahunan, false),
            ])->all();
    }

    /** Tabungan Goro Umrah (goro_umroh_setoran). */
    private function umrah(int $branchId, string $awal, string $akhir, string $periode): array
    {
        $bulanIni = DB::table('goro_umroh_setoran')->where('branch_id', $branchId)->whereBetween('tanggal', [$awal, $akhir]);
        $bolehHapus = $this->bolehBayar($branchId) && !$this->terkunci('goro', $branchId, $periode);

        return [
            'setoran_bulan_ini' => (int) (clone $bulanIni)->sum('amount'),
            'kali_bulan_ini' => (clone $bulanIni)->count(),
            'terkunci' => $this->terkunci('goro', $branchId, $periode),
            'total' => (int) DB::table('goro_umroh_setoran')->where('branch_id', $branchId)->where('tanggal', '<=', $akhir)->sum('amount'),
            'riwayat' => (clone $bulanIni)->orderByDesc('tanggal')->orderByDesc('id')
                ->get(['id', 'amount', 'tanggal', 'bukti_path'])
                ->map(fn($r) => [
                    'id' => $r->id,
                    'nominal' => (int) $r->amount,
                    'tanggal' => Carbon::parse($r->tanggal)->toDateString(),
                    'bukti' => $r->bukti_path ? route('dashboard.kasir.bukti', ['umrah', $r->id]) : null,
                    'hapus' => $bolehHapus ? route('dashboard.kasir.umrah.destroy', $r->id) : null,
                ]),
        ];
    }
}
