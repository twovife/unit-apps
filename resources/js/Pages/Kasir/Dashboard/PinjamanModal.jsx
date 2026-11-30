import { Head, Link, router } from '@inertiajs/react';
import dayjs from 'dayjs';
import 'dayjs/locale/id';
import { ArrowLeft, Landmark, Plus } from 'lucide-react';
import { useState } from 'react';
import { rpLengkap as rp, rpInput } from '@/lib/rupiah';
import { IsiBukti, kecilkan } from '@/Components/PembayaranKantor';
import { Button } from '@/shadcn/ui/button';
import { Input } from '@/shadcn/ui/input';
import { Label } from '@/shadcn/ui/label';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/shadcn/ui/dialog';

/** Detail Pinjaman Modal kantor aktif per sumber (baca-saja; bayar dari Dashboard Kasir). */
const tgl = (d) => (d ? dayjs(d).format('DD MMM YYYY') : '–');

/** Ringkasan satu kartu, gaya halaman Iuran Tabungan 1 Juta: ikon + judul kiri, angka kanan. */
const Ringkas = ({ r, judul, unit }) => {
  const persen = r.total_pinjaman > 0 ? Math.min(100, Math.round((r.total_pokok / r.total_pinjaman) * 100)) : 0;
  const isi = [
    ['Total pinjaman', r.total_pinjaman, ''],
    ['Pokok dibayar', r.total_pokok, 'text-emerald-700'],
    ['Jasa modal dibayar', r.total_jasa, ''],
    ...(r.jasa_wajib !== null && r.jasa_wajib !== undefined
      ? [['Jasa wajib bulan ini', r.jasa_wajib, r.jasa_wajib > 0 ? 'text-red-600' : 'text-emerald-700']]
      : []),
    ['Sisa pokok', r.sisa, 'text-violet-700'],
  ];

  return (
    <section className="flex flex-col gap-4 p-4 bg-white border shadow-sm rounded-xl lg:flex-row lg:items-center lg:justify-between">
      <div className="flex items-start min-w-0 gap-3">
        <div className="flex items-center justify-center w-10 h-10 rounded-lg shrink-0 bg-violet-50 text-violet-700">
          <Landmark className="w-5 h-5" />
        </div>
        <div className="min-w-0">
          <h2 className="text-lg font-semibold truncate text-zinc-900">{unit}</h2>
          <p className="mt-0.5 text-sm text-muted-foreground">
            {judul} · {persen}% pokok sudah dibayar
          </p>
        </div>
      </div>
      <div className="grid grid-cols-2 gap-x-6 gap-y-2 sm:grid-cols-5">
        {isi.map(([label, nilai, kelas]) => (
          <div key={label}>
            <div className="text-xs text-muted-foreground">{label}</div>
            <strong className={`text-sm tabular-nums ${kelas}`}>{rp(nilai)}</strong>
          </div>
        ))}
      </div>
    </section>
  );
};

/** Tambah pinjaman modal kantor aktif + bukti transfer masuk (PembayaranKantorController::tambahModal). */
const DialogTambah = ({ buka, tutup, sumber = [] }) => {
  const kosong = { source: sumber[0]?.kunci ?? '', amount: '', loan_date: dayjs().format('YYYY-MM-DD'), notes: '' };
  const [isi, setIsi] = useState(kosong);
  const [file, setFile] = useState(null);
  const [galat, setGalat] = useState({});
  const [proses, setProses] = useState(false);
  const ubah = (k, v) => setIsi((x) => ({ ...x, [k]: v }));
  const selesai = () => {
    setIsi(kosong);
    setFile(null);
    setGalat({});
    tutup();
  };
  const simpan = async () => {
    setProses(true);
    const bukti = await kecilkan(file);
    router.post(route('dashboard.kasir.modal.tambah'), { ...isi, bukti }, {
      forceFormData: true,
      preserveScroll: true,
      onError: setGalat,
      onSuccess: selesai,
      onFinish: () => setProses(false),
    });
  };

  return (
    <Dialog open={buka} onOpenChange={(o) => !o && !proses && selesai()}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <DialogTitle>Tambah pinjaman modal</DialogTitle>
          <DialogDescription>Uang modal yang masuk ke kantor ini. Jasa 2% mulai bulan ke-4; Modal Awal dicatat pusat.</DialogDescription>
        </DialogHeader>
        <div className="grid gap-3">
          <div className="grid gap-1">
            <Label>Sumber dana</Label>
            <select
              value={isi.source}
              onChange={(e) => ubah('source', e.target.value)}
              className="h-9 px-3 text-sm border rounded-md border-input bg-background"
            >
              {sumber.map((x) => (
                <option key={x.kunci} value={x.kunci}>
                  {x.judul}
                </option>
              ))}
            </select>
            {galat.source && <span className="text-xs text-red-600">{galat.source}</span>}
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div className="grid gap-1">
              <Label>Nominal</Label>
              <Input inputMode="numeric" value={rpInput(isi.amount)} onChange={(e) => ubah('amount', e.target.value.replace(/\D/g, ''))} />
              {galat.amount && <span className="text-xs text-red-600">{galat.amount}</span>}
            </div>
            <div className="grid gap-1">
              <Label>Tanggal masuk</Label>
              <Input type="date" max={dayjs().format('YYYY-MM-DD')} value={isi.loan_date} onChange={(e) => ubah('loan_date', e.target.value)} />
              {galat.loan_date && <span className="text-xs text-red-600">{galat.loan_date}</span>}
            </div>
          </div>
          <IsiBukti file={file} setFile={setFile} galat={galat.bukti} />
          <div className="grid gap-1">
            <Label>Catatan</Label>
            <Input value={isi.notes} onChange={(e) => ubah('notes', e.target.value)} />
          </div>
        </div>
        <DialogFooter className="flex-row justify-between gap-2 sm:justify-between">
          <Button variant="outline" disabled={proses} onClick={selesai}>
            Batal
          </Button>
          <Button disabled={proses || !file || !Number(isi.amount) || !isi.source} onClick={simpan}>
            {proses ? 'Menyimpan…' : 'Simpan pinjaman'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
};

/**
 * Neraca pinjaman modal per bulan (mas 2026-11-30): satu baris per bulan, terbaru di atas.
 * Saldo akhir = saldo awal + pinjaman masuk - bayar pokok. Angsuran per tanggal transfer;
 * jasa tidak mengubah saldo. Bukti & hapus ada di kartu Dashboard Kasir.
 */
const Neraca = ({ pinjaman, angsuran }) => {
  const per = {};
  const tambah = (tanggal, f, n) => {
    const b = tanggal.slice(0, 7);
    per[b] = per[b] ?? { masuk: 0, pokok: 0, jasa: 0 };
    per[b][f] += n;
  };
  pinjaman.forEach((l) => tambah(l.tanggal, 'masuk', l.jumlah));
  angsuran.forEach((p) => {
    tambah(p.tanggal, 'pokok', p.pokok);
    tambah(p.tanggal, 'jasa', p.jasa);
  });
  const awal = Object.keys(per).sort()[0];
  if (!awal) {
    return <div className="py-10 text-center bg-white border rounded-lg text-slate-500">Kantor ini tidak punya pinjaman di buku ini.</div>;
  }

  const baris = [];
  let saldo = 0;
  for (let b = dayjs(`${awal}-01`); !b.isAfter(dayjs(), 'month'); b = b.add(1, 'month')) {
    const x = per[b.format('YYYY-MM')] ?? { masuk: 0, pokok: 0, jasa: 0 };
    const mulai = saldo;
    saldo += x.masuk - x.pokok;
    baris.push({ bulan: b, awal: mulai, ...x, akhir: saldo });
  }
  baris.reverse();

  const th = 'px-3 py-2 font-medium text-right';
  return (
    <div className="overflow-x-auto bg-white border rounded-lg">
      <table className="w-full text-sm whitespace-nowrap">
        <thead className="bg-slate-100 text-slate-700">
          <tr>
            <th className="px-3 py-2 font-medium text-left">Bulan</th>
            <th className={th}>Saldo awal</th>
            <th className={th}>Pinjaman masuk</th>
            <th className={th}>Bayar pokok</th>
            <th className={th}>Saldo akhir</th>
            <th className={th}>Jasa dibayar</th>
          </tr>
        </thead>
        <tbody>
          {baris.map((n) => (
            <tr key={n.bulan.format('YYYY-MM')} className="border-t even:bg-slate-50">
              <td className="px-3 py-2 font-medium text-slate-800">{n.bulan.locale('id').format('MMMM YYYY')}</td>
              <td className="px-3 py-2 text-right tabular-nums">{rp(n.awal)}</td>
              <td className="px-3 py-2 text-right tabular-nums text-sky-700">{n.masuk ? rp(n.masuk) : '–'}</td>
              <td className="px-3 py-2 text-right tabular-nums text-emerald-700">{n.pokok ? rp(n.pokok) : '–'}</td>
              <td className="px-3 py-2 font-semibold text-right tabular-nums text-slate-900">{rp(n.akhir)}</td>
              <td className="px-3 py-2 text-right tabular-nums">{n.jasa ? rp(n.jasa) : '–'}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
};

export default function PinjamanModal({ unit, sumber, sumber_ada = [], ringkas, pinjaman = [], angsuran = [], boleh_tambah = false, sumber_tambah = [] }) {
  const [tambah, setTambah] = useState(false);
  // Tab buku = drawer app_laravel: Semua | Pusat | Hertawan | Sherly | Modal Awal.
  const judul = sumber_ada.find((x) => x.kunci === sumber)?.judul ?? 'Pinjaman Modal';
  const ke = (q) => router.get(route('dashboard.kasir.pinjaman_modal'), { sumber, ...q }, { preserveScroll: true });

  return (
    <>
      <Head title={judul} />
      <div className="space-y-4">
        <div>
          <Link href={route('dashboard.kasir')} className="inline-flex items-center gap-1 mb-1 text-xs font-medium text-slate-500 hover:text-slate-800">
            <ArrowLeft className="w-3.5 h-3.5" /> Dashboard Kasir
          </Link>
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h1 className="flex items-center gap-2 text-xl font-semibold text-slate-900">
              <Landmark className="w-5 h-5 text-violet-600" /> {judul} — {unit}
            </h1>
            {boleh_tambah && sumber_tambah.length > 0 && (
              <Button size="sm" className="gap-1" onClick={() => setTambah(true)}>
                <Plus className="w-4 h-4" /> Tambah pinjaman modal
              </Button>
            )}
          </div>
        </div>
        <DialogTambah buka={tambah} tutup={() => setTambah(false)} sumber={sumber_tambah} />

        <div className="inline-flex p-1 rounded-lg bg-slate-100">
          {sumber_ada.map((x) => (
            <button
              key={x.kunci}
              type="button"
              onClick={() => ke({ sumber: x.kunci })}
              className={`px-3 py-1.5 text-sm font-medium rounded-md ${
                x.kunci === sumber ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'
              }`}
            >
              {x.judul.replace('Pinjaman Modal ', '')}
            </button>
          ))}
        </div>


        <Ringkas r={ringkas} judul={judul} unit={unit} />

        <Neraca pinjaman={pinjaman} angsuran={angsuran} />
      </div>
    </>
  );
}
