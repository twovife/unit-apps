import React, { useEffect, useState } from 'react';
import dayjs from 'dayjs';
import { router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { Check, Lock, LockOpen, PanelRightOpen, ScrollText, X } from 'lucide-react';
import { angka, useModeRibuan } from '@/lib/modeAngka';
import { Button } from '@/shadcn/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/shadcn/ui/dialog';

// Rekap 1 (dan Rekap per Mantri): angka dalam ribuan. Urutan kolom mengikuti
// buku kasir: kasbon s/d tunai, titipan 9%, SU Lapangan, Sisa Uang,
// lalu -/+.
const GRUP = [
  {
    judul: 'REKAP 1',
    kolom: [
      ['kasbon', 'Kasbon'],
      ['storting', 'Storting'],
      ['do11', 'DO 11%'],
      ['debit', 'Debit'],
      ['drop', 'Drop'],
      ['transport', 'Transport'],
      ['kredit', 'Kredit'],
      ['tunai', 'Tunai', 'font-semibold'],
    ],
  },
  { judul: '', kolom: [['titipan9', 'Titipan 9%']] },
  // Titipan 9% + Tunai.
  { judul: '', kolom: [['sisa_uang', 'Sisa Uang', 'font-semibold']] },
  // Grup STORTING (cash / transfer / katrol) disembunyikan dulu (mas
  // 2026-10-09); datanya masih dikirim server: storting_cash/_transfer/_katrol.
  // Uang yang dibawa pulang mantri (setoran_tunai).
  { judul: '', kolom: [['su_lapangan', 'SU Lapangan', 'font-semibold']] },
  // Setoran lewat transfer (setoran_transfer).
  { judul: '', kolom: [['setoran_transfer', 'Setor Transfer']] },
  // Katrolan diketik kasir (setoran_katrol), ikut -/+.
  { judul: '', kolom: [['setoran_katrol', 'Katrolan']] },
  // SU Lapangan - Sisa Uang: merah = kurang, hijau = lebih.
  { judul: '', kolom: [['selisih_uang', '-/+', 'font-bold', true]] },
];
const KOLOM = GRUP.flatMap((g) => g.kolom);
// Warna blok kolom hanya di baris total: Kasbon s/d Tunai kuning, Sisa Uang
// hijau, -/+ merah, sisanya biru. Isi & kepala tabel netral (mas 2026-10-12:
// blok warna terlalu mencolok).
const NETRAL = 'bg-white group-even:bg-slate-50 group-hover:bg-sky-50';
const KEPALA = 'bg-slate-100 text-slate-700';
// Warna kepala asli untuk layar yang tetap berwarna (Rencana Drop).
export const WARNA_KEPALA = {
  kuning: 'bg-amber-200 text-amber-900',
  hijau: 'bg-emerald-200 text-emerald-900',
  merah: 'bg-rose-200 text-rose-900',
  biru: 'bg-sky-200 text-sky-900',
};
export const WARNA = {
  kuning: { sel: NETRAL, kepala: KEPALA, total: 'bg-amber-200' },
  hijau: { sel: NETRAL, kepala: KEPALA, total: 'bg-emerald-200' },
  merah: { sel: NETRAL, kepala: KEPALA, total: 'bg-rose-200' },
  biru: { sel: NETRAL, kepala: KEPALA, total: 'bg-sky-200' },
};
const WARNA_KOLOM = {
  // Bawaan biru untuk kolom yang tidak disebut di bawah.
  ...Object.fromEntries(KOLOM.map(([k]) => [k, WARNA.biru])),
  ...Object.fromEntries(GRUP[0].kolom.map(([k]) => [k, WARNA.kuning])),
  sisa_uang: WARNA.hijau,
  selisih_uang: WARNA.merah,
};
// Kolom yang bisa diisi kasir -> nama kolom di daily_closings.
// Rekap 1: kasir mengisi kasbon, transport, SU Lapangan, setor transfer.
// Angka bawaan setoran yang belum diisi kasir: storting hari itu per cara
// bayar. Tampil abu-abu miring; dibekukan saat kunci kasir.
const BAWAAN = { su_lapangan: 'storting_cash', setoran_transfer: 'storting_transfer', setoran_katrol: 'storting_katrol' };
// Kolom yang hanya ada di alur baru; kantor belum migrasi tidak menampilkannya.
const KHUSUS_MIGRASI = ['sisa_uang', 'su_lapangan', 'setoran_transfer', 'setoran_katrol', 'selisih_uang'];
// Isian yang tersedia untuk kantor belum migrasi.
const ISI_LAMA = ['kasbon', 'transport'];
const KOLOM_ISI = {
  kasbon: 'kasbon',
  transport: 'transport',
  su_lapangan: 'setoran_tunai',
  setoran_transfer: 'setoran_transfer',
  setoran_katrol: 'setoran_katrol',
};

// Kosong = 0 (mas 2026-10-12); tanda – hanya untuk hari yang belum tiba.
const Angka = ({ n, bertanda = false, belum = false }) => {
  useModeRibuan();
  if (belum) return <span className="text-slate-300">–</span>;
  if (!Number(n)) return <span className="text-slate-400">0</span>;
  if (!bertanda) return angka(n);
  return (
    <span className={Number(n) < 0 ? 'text-red-600' : 'text-emerald-700'}>{Number(n) > 0 ? '+' : ''}{angka(n)}</span>
  );
};

/**
 * Kotak isian kasir di Rekap 1 (kasbon, transport, SU Lapangan, setor
 * transfer): memenuhi sel, untuk kantor alur baru & hari belum dikunci.
 * Diketik dalam RIBUAN (200 = 200.000, 37,5 = 37.500); "000" tampil sebagai
 * akhiran saat kotak sedang diisi. Bawaan & kosong = 0. Enter / pindah kotak menyimpan, hanya kalau
 * kasir benar-benar mengetik.
 */
const IsianSel = ({ r, k, kolom, kuning = false }) => {
  // Mode rupiah penuh (saklar header): akhiran .000 selalu tampil supaya isian
  // (tetap diketik dalam ribuan) tidak terbaca 1000x lebih kecil dari sel lain.
  const penuh = !useModeRibuan();
  const keRibu = (v) => (v ? Number(v) / 1000 : 0);
  // Belum diisi kasir -> angka bawaan dari angsuran (kalau kolom ini punya).
  const pakaiBawaan = (r[k] === null || r[k] === undefined) && BAWAAN[k];
  const awal = keRibu(pakaiBawaan ? r[BAWAAN[k]] : r[k]);
  const [nilai, setNilai] = useState(awal);
  const [diketik, setDiketik] = useState(false);
  useEffect(() => {
    setNilai(awal);
    setDiketik(false);
  }, [r[k], pakaiBawaan ? r[BAWAAN[k]] : null]);
  const simpan = () => {
    if (!diketik) return;
    setDiketik(false);
    const baru = Math.round((nilai === '' ? 0 : Number(nilai)) * 1000);
    if (baru === Number(r[k] ?? 0)) return;
    router.post(
      route('kasir.rekap.simpan_su_lapangan'),
      { id: r.id, date: r.tanggal, kolom, nilai: baru },
      { preserveScroll: true, preserveState: true },
    );
  };
  return (
    <div className="relative h-full">
      <input
        type="number"
        min={0}
        step="any"
        inputMode="decimal"
        placeholder="0"
        onFocus={(e) => e.currentTarget.select()}
        title={pakaiBawaan && !diketik ? 'Angka sistem (dari angsuran) — belum dikonfirmasi kasir' : undefined}
        className={`${pakaiBawaan && !diketik ? 'italic text-slate-400' : ''} peer block w-full h-full min-w-[7rem] py-1.5 pl-2 ${penuh ? 'pr-9' : 'pr-2'} focus:pr-9 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none text-right text-sm ${kuning ? 'bg-transparent' : 'bg-sky-50/60'} border-0 rounded-none outline-none tabular-nums focus:bg-white focus:ring-2 focus:ring-inset focus:ring-sky-500`}
        value={nilai}
        onChange={(e) => {
          setNilai(e.target.value);
          setDiketik(true);
        }}
        onBlur={simpan}
        onKeyDown={(e) => {
          if (e.key === 'Enter') e.currentTarget.blur();
          if (e.key === 'Escape') {
            setNilai(awal);
            setDiketik(false);
          }
        }}
      />
      {/* Akhiran .000 saat mengetik; di mode rupiah penuh selalu. */}
      <span className={`absolute ${penuh ? 'block' : 'hidden'} text-xs -translate-y-1/2 pointer-events-none right-2 top-1/2 text-slate-400 peer-focus:block`}>.000</span>
    </div>
  );
};

/**
 * Riwayat kunci -> blok: tiap "kunci" / "buka" satu blok; baris "ubah" masuk ke blok buka
 * terakhir. Buka otomatis saat hari sudah terbuka (atau yang langsung disusul barisnya
 * sendiri) tidak jadi blok/teks dobel; log lama tanpa baris "ubah" tampil sebagai teks.
 */
const blokLog = (log) => {
  const blok = [];
  const otomatis = (t) => typeof t === 'string' && t.startsWith('Dibuka otomatis');
  // Log lama (teks) dipecah ke kolom sebisanya:
  // "Yati (drop Des 2026) hapus angsuran 65.000" -> Hapus Angsuran | Yati | Des 2026 | -65.000.
  const kolom = (t) => {
    const teks = String(t ?? '').replace(/^Dibuka otomatis: /, '');
    const p = teks.match(/^(.*?) \(drop ([^)]+)\) (.*)$/);
    const aksi = p ? p[3] : teks;
    const m = aksi.match(/^(tambah|hapus|ubah|pindah) (angsuran|pemutihan|pinjaman)\b.*?(?:Rp )?([\d.]+)/i);
    const besar = (x) => x.charAt(0).toUpperCase() + x.slice(1).toLowerCase();
    const n = m ? Number(m[3].replace(/\./g, '')) : null;
    const rpAngka = (x) => Number(String(x).replace(/\./g, ''));
    const dasar = { nasabah: p ? p[1] : '-', drop: p ? p[2] : null };
    // "pinjaman baru drop 500.000" (tambah pinjaman).
    const baru = aksi.match(/^pinjaman baru drop ([\d.]+)/i);
    if (baru) return { ...dasar, diubah: 'Tambah Drop', nominal: rpAngka(baru[1]), ket: null };
    // "ubah drop 0 jadi 500.000, status gagal jadi success": efek = drop yang dihitung rekap
    // (status success) sesudah - sebelum. Hanya status tanpa nominal / pindah tanggal: tidak bisa dihitung.
    if (/^ubah (drop|status|tanggal drop|kelompok) /i.test(aksi)) {
      const d = aksi.match(/(?:^ubah |, )drop ([\d.]+) jadi ([\d.]+)/i);
      const st = aksi.match(/status (\S+) jadi (\S+)/i);
      const pindah = /tanggal drop|kelompok/i.test(aksi);
      let nominal = null;
      if (!pindah && d) {
        const [a, b] = [rpAngka(d[1]), rpAngka(d[2])];
        nominal = st ? (st[2] === 'success' ? b : 0) - (st[1] === 'success' ? a : 0) : b - a;
      }
      // Ditulis ulang seperti log baru: status dulu, sisanya dalam kurung.
      const sts = (x) => (x === 'success' ? 'sukses' : x);
      const tg = aksi.match(/tanggal drop (\S+) jadi (\S+)/i);
      const kl = aksi.match(/kelompok (\S+) jadi (\S+)/i);
      const lain = [
        d && `Drop ${d[1]} => ${d[2]}`,
        tg && `Tgl drop ${tg[1]} => ${tg[2]}`,
        kl && `Kelompok ${kl[1]} => ${kl[2]}`,
      ].filter(Boolean).join(', ');
      const ket = st ? `${sts(st[1])} jadi ${sts(st[2])}${lain ? ` (${lain})` : ''}` : lain || aksi;
      return { ...dasar, diubah: 'Ubah Drop', nominal, ket };
    }
    return {
      diubah: m ? `${besar(m[1])} ${m[2].toLowerCase() === 'pinjaman' ? 'Drop' : besar(m[2])}` : besar(aksi),
      nasabah: p ? p[1] : '-',
      drop: p ? p[2] : null,
      nominal: m && /^hapus$/i.test(m[1]) ? -n : m && /^tambah$/i.test(m[1]) ? n : null,
      ket: m && /^(ubah|pindah)$/i.test(m[1]) ? aksi : null,
    };
  };
  log.forEach((h, i) => {
    const disusulUbah = log[i + 1]?.aksi === 'ubah';
    const akhir = blok[blok.length - 1];
    if (h.aksi === 'ubah') {
      const r = typeof h.isi === 'string' ? kolom(h.isi) : h.isi;
      if (akhir?.aksi === 'buka') akhir.rows.push(r);
      else blok.push({ aksi: 'buka', oleh: h.oleh, pada: h.pada, rows: [r] });
      return;
    }
    if (h.aksi === 'buka' && akhir?.aksi === 'buka') {
      if (!disusulUbah) akhir.rows.push(kolom(h.isi));
      return;
    }
    const b = { ...h, alasan: h.isi, rows: [] };
    if (h.aksi === 'buka' && otomatis(h.isi)) {
      b.alasan = 'Dibuka otomatis';
      if (!disusulUbah) b.rows.push(kolom(h.isi));
    }
    blok.push(b);
  });
  return blok;
};

const TableRekapKasir = ({ datas = [], bacaSaja = false, onKlikKelompok = null, onKlikStorting = null, onKlikDrop = null, onKunci = null }) => {
  const { auth, server_filter } = usePage().props;
  const hariIni = dayjs().format('YYYY-MM-DD');

  const [barisBukaKunci, setBarisBukaKunci] = useState(null);
  const [alasanBuka, setAlasanBuka] = useState('');
  const [prosesBuka, setProsesBuka] = useState(false);
  // Ikon log di samping kunci: riwayat buka - ubah - kunci hari itu (null = memuat).
  const [logBaris, setLogBaris] = useState(null);
  const [logIsi, setLogIsi] = useState(null);
  const bukaLog = (r) => {
    setLogBaris(r);
    setLogIsi(null);
    axios
      .get(route('kasir.rekap.riwayat_kunci'), { params: { id: r.id, date: r.tanggal } })
      .then((res) => setLogIsi(res.data))
      .catch(() => setLogIsi([]));
  };

  // Superuser / can-edit yang boleh membuka kunci rekap
  const bolehBukaKunci = Boolean(
    auth?.roles?.includes('superuser') || auth?.permissions?.includes('can-edit')
  );

  const handleBukaKunci = () => {
    if (!barisBukaKunci || alasanBuka.trim().length < 5) return;
    router.post(
      route('kasir.rekap.buka_kunci'),
      { id: barisBukaKunci.id, date: barisBukaKunci.tanggal, alasan: alasanBuka.trim() },
      {
        preserveScroll: true,
        preserveState: true,
        onStart: () => setProsesBuka(true),
        onFinish: () => setProsesBuka(false),
        onSuccess: () => {
          setBarisBukaKunci(null);
          setAlasanBuka('');
        },
      }
    );
  };

  // Kunci / TTD kasir: hanya kasir & pimpinan (+ superuser); hari ini mulai jam_kunci WIB.
  // Server memeriksa ulang dengan jam server (zona Asia/Jakarta).
  // = AppHelper::bolehKunciRekap: superuser atau permission lock-rekap.
  const bolehKunci = !!auth?.menu?.kunciRekap;
  const kunciBelumJam = (r) =>
    !!server_filter?.jam_kunci &&
    dayjs(r.tanggal).format('YYYY-MM-DD') === hariIni &&
    dayjs().format('HH:mm') < server_filter.jam_kunci;
  const belum = (r) => !!r.tanggal && dayjs(r.tanggal).format('YYYY-MM-DD') > hariIni;
  // Angka yang bisa diklik -> drawer buku-nya, tanggal ini disorot.
  const KLIK = {
    storting: [onKlikStorting, 'Buka buku angsuran, tanggal ini disorot'],
    drop: [onKlikDrop, 'Buka buku drop, tanggal ini disorot'],
  };
  // Kantor belum migrasi (mas 2026-10-12): kolom setoran tidak ada, kasir
  // hanya mengisi kasbon & transport (disimpan ke tabel lama).
  const migrasi = !!server_filter?.migrasi;
  // Kolom setoran (Sisa Uang s/d -/+) disembunyikan juga untuk kantor migrasi
  // (mas 2026-10-23): Rekap 1 disamakan dulu dengan Rekap 1 lama. Datanya tetap dikirim.
  const KOLOM_TAMPIL = KOLOM.filter(([k]) => !KHUSUS_MIGRASI.includes(k));
  // Sel isian aktif: baris harian. Alur baru: sampai dikunci kasir. Kantor
  // lama: TTD kasir hanya tanda tangan, kasbon & transport tetap bisa diedit.
  const bisaIsi = (r, k) =>
    !bacaSaja &&
    !!KOLOM_ISI[k] &&
    // Hari terkunci tetap bisa diisi superuser / can-edit; server membuka kuncinya.
    (migrasi ? !r.status_approve_kasir || bolehBukaKunci : ISI_LAMA.includes(k)) &&
    r.type == 'daily' && auth?.permissions?.includes('can-approve');
  const total = Object.fromEntries(
    KOLOM.map(([k]) => [k, datas.reduce((a, r) => a + (Number(r[k]) || 0), 0)]),
  );

  const terkunci = server_filter?.migrasi && !bacaSaja ? datas.filter((r) => r.type == 'daily' && r.status_approve_kasir).length : 0;

  return (
    <>
    {terkunci > 0 && (
      <div className="p-2 mb-2 text-sm border rounded-md border-slate-300 bg-slate-50 text-slate-700">
        {terkunci === datas.length
          ? 'Tanggal ini sudah dikunci kasir — isian tidak bisa diubah.'
          : `${terkunci} kelompok sudah dikunci kasir — isiannya tidak bisa diubah.`}
      </div>
    )}
    <div className="overflow-x-auto bg-white border rounded-lg">
      <table className="w-full text-sm tabular-nums">
        <thead className="sticky top-0 z-10 bg-slate-100 text-slate-700">
          <tr>
            {/* Rekap per mantri: baris = tanggal, bukan kelompok. */}
            <th className={`sticky left-0 z-20 px-3 py-2 text-left ${WARNA.biru.kepala}`}>
              {datas.length && datas.every((r) => r.type != 'daily') ? 'Tanggal' : 'Kelompok'}
            </th>
            {KOLOM_TAMPIL.map(([k, label]) => (
              <th
                key={k}
                className={`px-3 py-2 font-medium text-right whitespace-nowrap ${WARNA_KOLOM[k]?.kepala ?? ''}`}
              >
                {label}
              </th>
            ))}
            {onKunci && <th className="px-3 py-2 font-medium text-center whitespace-nowrap">Kunci</th>}
            {onKunci && <th className="px-3 py-2 font-medium text-center whitespace-nowrap">ACC KM</th>}
          </tr>
        </thead>
        <tbody>
          {datas.length === 0 && (
            <tr>
              <td colSpan={KOLOM_TAMPIL.length + 1 + (onKunci ? 2 : 0)} className="py-6 text-center text-slate-500">
                Belum ada data.
              </td>
            </tr>
          )}
          {datas.map((r, i) => (
            <tr key={i} className="bg-white border-t group even:bg-slate-50 hover:bg-sky-50">
              <td className={`sticky left-0 px-3 py-1.5 font-medium text-left whitespace-nowrap ${WARNA.biru.sel}`}>
                {r.type != 'daily' ? (
                  dayjs(r.tanggal).format('DD-MM')
                ) : onKlikKelompok ? (
                  <button
                    type="button"
                    onClick={() => onKlikKelompok(r)}
                    className="inline-flex items-center gap-1 font-semibold text-sky-700 hover:text-sky-900 hover:underline"
                    title="Detail tunai per hari kelompok ini"
                  >
                    {r.kelompok}
                    <PanelRightOpen className="w-3.5 h-3.5" aria-hidden="true" />
                  </button>
                ) : (
                  r.kelompok
                )}
              </td>
              {KOLOM_TAMPIL.map(([k, , kelas, bertanda]) => (
                <td
                  key={k}
                  className={`${bisaIsi(r, k) ? 'p-0' : 'px-3 py-1.5'} text-right ${WARNA_KOLOM[k]?.sel ?? ''} ${kelas ?? ''}`}
                >
                  {bisaIsi(r, k) ? (
                    <IsianSel r={r} k={k} kolom={KOLOM_ISI[k]} kuning={!!WARNA_KOLOM[k]} />
                  ) : KLIK[k]?.[0] ? (
                    <button
                      type="button"
                      onClick={() => KLIK[k][0](r)}
                      className="text-sky-700 underline decoration-dotted hover:text-sky-900"
                      title={KLIK[k][1]}
                    >
                      <Angka n={r[k]} belum={belum(r)} />
                    </button>
                  ) : (
                    <Angka n={r[k]} bertanda={bertanda} belum={belum(r)} />
                  )}
                </td>
              ))}
              {onKunci && (
                <td className="px-2 py-1 text-center">
                  <div className="inline-flex items-center gap-1">
                  {r.type != 'daily' ? null : r.status_approve_kasir ? (
                    bolehBukaKunci ? (
                      <button
                        type="button"
                        onClick={() => {
                          setBarisBukaKunci(r);
                          setAlasanBuka('');
                        }}
                        title="Terkunci — Klik untuk Buka Kunci (Superuser)"
                        className="inline-flex items-center gap-1 h-7 px-2 text-xs font-semibold text-rose-700 bg-rose-50 hover:bg-rose-100 border border-rose-300 rounded-md cursor-pointer transition-colors"
                      >
                        <Lock className="w-3.5 h-3.5 text-rose-600" />
                        <span>Terkunci</span>
                      </button>
                    ) : (
                      <span
                        title="Terkunci"
                        className="inline-flex items-center gap-1 h-7 px-2 text-xs font-medium text-slate-600 bg-slate-100 rounded-md"
                      >
                        <Lock className="w-3.5 h-3.5 text-slate-500" />
                        <span>Terkunci</span>
                      </span>
                    )
                  ) : (
                    <button
                      type="button"
                      disabled={!bolehKunci || kunciBelumJam(r)}
                      title={
                        !bolehKunci
                          ? 'Butuh izin lock-rekap'
                          : kunciBelumJam(r)
                            ? `Hari ini baru bisa dikunci mulai jam ${server_filter?.jam_kunci} WIB`
                            : undefined
                      }
                      onClick={() => onKunci(r)}
                      className="inline-flex items-center gap-1 h-7 px-2 text-xs font-semibold text-white rounded-md bg-slate-800 hover:bg-slate-700 disabled:opacity-40 cursor-pointer"
                    >
                      <LockOpen className="w-3.5 h-3.5" />
                      Kunci
                    </button>
                  )}
                  {r.type == 'daily' && r.ada_log && (
                    <button
                      type="button"
                      onClick={() => bukaLog(r)}
                      title="Log buka kunci"
                      className="inline-flex items-center justify-center w-7 h-7 rounded-md text-amber-700 bg-amber-50 border border-amber-300 hover:bg-amber-100 cursor-pointer"
                    >
                      <ScrollText className="w-3.5 h-3.5" />
                    </button>
                  )}
                  </div>
                  {r.dibuka && (
                    <div title={r.dibuka.alasan ?? ''} className="mt-0.5 text-[10px] leading-tight text-amber-700 whitespace-nowrap">
                      Dibuka {r.dibuka.oleh} · {r.dibuka.pada}
                    </div>
                  )}
                </td>
              )}
              {/* ACC KM: centang = KM sudah mengecek; silang = belum, termasuk ACC
                  otomatis saat kunci / TTD kasir (alurnya tetap, tampilannya silang). */}
              {onKunci && (
                <td className="px-2 py-1 text-center">
                  {r.type != 'daily' ? null : r.status_approve_kepala && !r.kepala_otomatis ? (
                    <Check className="inline w-4 h-4 text-emerald-600" aria-label="Sudah ACC KM" />
                  ) : (
                    <X
                      className="inline w-4 h-4 text-rose-500"
                      aria-label={r.kepala_otomatis ? 'Belum dicek KM (ACC otomatis saat kunci / TTD)' : 'Belum ACC KM'}
                    />
                  )}
                </td>
              )}
            </tr>
          ))}
        </tbody>
        {datas.length > 0 && (
          <tfoot className="font-bold border-t-2 bg-slate-100 text-slate-900">
            <tr>
              <td className={`sticky left-0 px-3 py-2 text-left ${WARNA.biru.total}`}>Total</td>
              {KOLOM_TAMPIL.map(([k, , , bertanda]) => (
                <td key={k} className={`px-3 py-2 text-right ${WARNA_KOLOM[k]?.total ?? ''}`}>
                  <Angka n={total[k]} bertanda={bertanda} />
                </td>
              ))}
              {onKunci && <td />}
              {onKunci && <td />}
            </tr>
          </tfoot>
        )}
      </table>
    </div>

    {/* Dialog Buka Kunci untuk Superuser */}
    <Dialog open={!!barisBukaKunci} onOpenChange={(o) => !o && !prosesBuka && setBarisBukaKunci(null)}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2 text-rose-700">
            <LockOpen className="w-5 h-5 text-rose-600" />
            Buka Kunci Rekap
          </DialogTitle>
          <DialogDescription>
            Buka kunci Rekap 1 untuk kelompok{' '}
            <strong className="text-slate-900">{barisBukaKunci?.kelompok}</strong> tanggal{' '}
            <strong className="text-slate-900">
              {barisBukaKunci?.tanggal ? dayjs(barisBukaKunci.tanggal).format('dddd, DD MMMM YYYY') : ''}
            </strong>.
          </DialogDescription>
        </DialogHeader>

        <div className="py-2 space-y-3">
          <div className="p-3 text-xs border rounded-lg border-amber-200 bg-amber-50 text-amber-900">
            Setelah kunci dibuka, isian setoran/kasbon dan status transaksi kelompok ini dapat diubah kembali.
          </div>
          <div>
            <label className="block mb-1 text-xs font-medium text-slate-700">
              Alasan Buka Kunci <span className="text-rose-500">*</span>
            </label>
            <textarea
              rows={3}
              value={alasanBuka}
              onChange={(e) => setAlasanBuka(e.target.value)}
              placeholder="Tuliskan alasan mengapa kunci dibuka (min. 5 karakter)..."
              className="w-full px-3 py-2 text-sm border rounded-md border-slate-300 focus:outline-none focus:ring-2 focus:ring-rose-500"
            />
            {alasanBuka.length > 0 && alasanBuka.trim().length < 5 && (
              <p className="mt-1 text-xs text-rose-500">Alasan minimal 5 karakter.</p>
            )}
          </div>
        </div>

        <DialogFooter className="gap-2 sm:gap-0">
          <Button
            type="button"
            variant="outline"
            disabled={prosesBuka}
            onClick={() => {
              setBarisBukaKunci(null);
              setAlasanBuka('');
            }}
          >
            Batal
          </Button>
          <Button
            type="button"
            variant="destructive"
            disabled={prosesBuka || alasanBuka.trim().length < 5}
            onClick={handleBukaKunci}
          >
            {prosesBuka ? 'Membuka...' : 'Buka Kunci'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    {/* Log perubahan: blok kunci / buka, tiap blok buka berisi tabel perubahan sampai dikunci lagi. */}
    <Dialog open={!!logBaris} onOpenChange={(o) => !o && setLogBaris(null)}>
      <DialogContent className="max-w-2xl">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <ScrollText className="w-5 h-5 text-amber-600" />
            Log Perubahan
          </DialogTitle>
          <DialogDescription>
            Kelompok <strong className="text-slate-900">{logBaris?.kelompok}</strong>,{' '}
            <strong className="text-slate-900">{logBaris?.tanggal ? dayjs(logBaris.tanggal).format('dddd, DD MMMM YYYY') : ''}</strong>
          </DialogDescription>
        </DialogHeader>
        <div className="max-h-[65dvh] overflow-y-auto text-sm">
          {logIsi === null ? (
            <p className="py-4 text-center text-slate-400 animate-pulse">Memuat…</p>
          ) : logIsi.length === 0 ? (
            <p className="py-4 text-center text-slate-500">Belum ada log.</p>
          ) : (
            <ol className="space-y-2">
              {blokLog(logIsi).map((b, i) => (
                <li key={i} className={`p-2.5 rounded-md ${b.aksi === 'buka' ? 'bg-amber-50 text-amber-900' : 'bg-slate-100 text-slate-800'}`}>
                  <div className="flex items-center gap-2 font-semibold">
                    {b.aksi === 'buka' ? <LockOpen className="w-4 h-4 shrink-0" /> : <Lock className="w-4 h-4 shrink-0" />}
                    {b.aksi === 'buka' ? 'Dibuka' : 'Dikunci'} {b.oleh} · {b.pada}
                  </div>
                  <div className="pl-6 text-xs">
                    {b.alasan && <div>{b.alasan}</div>}
                    {b.aksi === 'buka' && b.tunai_sebelum != null && <div>Tunai saat dibuka {angka(b.tunai_sebelum)}</div>}
                    {b.aksi === 'kunci' && b.tunai_sesudah != null && <div>Tunai saat dikunci {angka(b.tunai_sesudah)}</div>}
                  </div>
                  {b.aksi === 'buka' && b.rows.length > 0 && (
                    <table className="w-full mt-2 text-xs bg-white border rounded border-amber-200">
                      <thead className="text-slate-600 bg-amber-100/60">
                        <tr>
                          <th className="w-8 px-2 py-1 text-right">No</th>
                          <th className="px-2 py-1 text-left">Diubah</th>
                          <th className="px-2 py-1 text-left">Nasabah</th>
                          <th className="px-2 py-1 text-left whitespace-nowrap">Tgl Drop</th>
                          <th className="px-2 py-1 text-right">Perubahan</th>
                        </tr>
                      </thead>
                      <tbody className="text-slate-800">
                        {b.rows.map((r, j) => (
                            <tr key={j} className="border-t border-amber-100">
                              <td className="px-2 py-1 text-right text-slate-500 align-top">{j + 1}</td>
                              <td className="px-2 py-1">
                                {r.diubah}
                                {r.ket && <span className="text-slate-500"> {r.ket}</span>}
                              </td>
                              <td className="px-2 py-1">{r.nasabah}</td>
                              <td className="px-2 py-1 whitespace-nowrap">{!r.drop ? '-' : /^\d{4}-\d{2}-\d{2}$/.test(r.drop) ? dayjs(r.drop).format('DD-MM-YYYY') : r.drop}</td>
                              <td className={`px-2 py-1 text-right whitespace-nowrap font-medium ${r.nominal < 0 ? 'text-rose-600' : r.nominal > 0 ? 'text-emerald-700' : ''}`}>
                                {r.nominal == null ? '-' : `${r.nominal > 0 ? '+' : ''}${angka(r.nominal)}`}
                              </td>
                            </tr>
                        ))}
                      </tbody>
                    </table>
                  )}
                </li>
              ))}
            </ol>
          )}
        </div>
      </DialogContent>
    </Dialog>
    </>
  );
};

export default TableRekapKasir;
