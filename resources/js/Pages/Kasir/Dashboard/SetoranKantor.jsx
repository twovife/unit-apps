import React from 'react';
import { Head, Link, router } from '@inertiajs/react';
import dayjs from 'dayjs';
import 'dayjs/locale/id';
import { ArrowLeft, History, Lock, Receipt, Trash2, Wallet } from 'lucide-react';
import { konfirmasi } from '@/lib/konfirmasi';
import { Label } from '@/shadcn/ui/label';
import { rp as rupiah } from '@/lib/rupiah';

dayjs.locale('id');

/** Detail Setoran DO & Kas kantor aktif (= /setoran-kantor app_laravel, baca saja; hapus di kasir pusat). */
export default function SetoranKantor({ unit, wilayah, tahun = 'semua', tahun_ada = [], total = 0, setoran = [] }) {
  const isSemua = tahun === 'semua' || !tahun;
  const jumlah = (k) => setoran.reduce((t, s) => t + s[k], 0);
  const bulan = (p) => dayjs(`${p}-01`).format('MMMM YYYY');
  const adaHapus = setoran.some((s) => s.hapus);
  const hapus = async (s) =>
    (await konfirmasi(`Hapus setoran ${dayjs(s.tanggal).format('DD MMM YYYY')} Rp ${rupiah(s.nominal)}? Bukti transfer ikut terhapus.`)) &&
    router.delete(s.hapus, { preserveScroll: true });

  return (
    <>
      <Head title="Setoran DO & Kas" />

      <div className="flex flex-col w-full gap-4">
        <header className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <Link
              href={route('dashboard.kasir')}
              className="inline-flex items-center gap-1.5 mb-2 text-xs font-medium text-slate-500 hover:text-slate-800 transition-colors"
            >
              <ArrowLeft className="w-3.5 h-3.5" /> Dashboard Kasir
            </Link>
            <h1 className="text-2xl font-bold text-zinc-900">Setoran DO &amp; Kas</h1>
            <p className="mt-1 text-sm text-muted-foreground">
              Semua setoran kantor. Pembagian DO / Kas diatur staf kontrol; hapus setoran lewat kasir pusat.
            </p>
          </div>
          <div className="flex w-full flex-col gap-1.5 sm:w-fit">
            <Label htmlFor="setoran-tahun" className="text-xs font-semibold tracking-wider uppercase text-zinc-500">
              Filter Tahun
            </Label>
            <select
              id="setoran-tahun"
              value={tahun}
              onChange={(e) =>
                router.get(route('dashboard.kasir.setoran_kantor'), e.target.value === 'semua' ? {} : { tahun: e.target.value }, {
                  preserveScroll: true,
                  preserveState: true,
                })
              }
              className="w-full px-3 text-sm border rounded-md sm:w-40 h-9 border-input bg-background focus:outline-none focus:ring-1 focus:ring-slate-900"
            >
              <option value="semua">Semua Tahun</option>
              {tahun_ada.map((t) => (
                <option key={t} value={t}>
                  Tahun {t}
                </option>
              ))}
            </select>
          </div>
        </header>

        <section className="flex flex-col gap-4 p-4 bg-white border shadow-sm rounded-xl sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-start min-w-0 gap-3">
            <div className="flex items-center justify-center w-10 h-10 rounded-lg shrink-0 bg-sky-50 text-sky-700">
              <Wallet className="w-5 h-5" />
            </div>
            <div className="min-w-0">
              <h2 className="text-lg font-semibold truncate text-zinc-900">{unit}</h2>
              {wilayah && <p className="mt-0.5 text-sm text-muted-foreground">Wilayah {wilayah}</p>}
            </div>
          </div>
          <div className="grid grid-cols-2 gap-x-6 gap-y-1 sm:min-w-64">
            <span className="text-xs text-muted-foreground">{isSemua ? 'Total Riwayat' : `Masuk Tahun ${tahun}`}</span>
            <span className="text-xs text-muted-foreground">Total Akumulasi</span>
            <strong className="text-sm tabular-nums text-sky-800">Rp {rupiah(jumlah('nominal'))}</strong>
            <strong className="text-sm tabular-nums text-zinc-900">Rp {rupiah(total)}</strong>
          </div>
        </section>

        <section className="overflow-hidden bg-white border shadow-sm rounded-xl">
          <div className="flex items-center justify-between gap-3 px-4 py-3 border-b">
            <h2 className="flex items-center gap-2 text-sm font-bold text-zinc-800">
              <History className="w-4 h-4 text-zinc-500" />
              Riwayat Setoran
            </h2>
            <span className="text-xs tabular-nums text-muted-foreground">{setoran.length} transaksi</span>
          </div>

          {setoran.length === 0 ? (
            <div className="px-4 py-12 text-sm text-center text-muted-foreground">
              <History className="mx-auto mb-2 h-7 w-7 text-zinc-300" />
              Belum ada setoran{isSemua ? '' : ` di tahun ${tahun}`}.
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm whitespace-nowrap">
                <thead className="text-xs font-semibold border-b bg-slate-50 text-slate-600">
                  <tr>
                    <th className="w-10 px-3 py-3 text-center">#</th>
                    <th className="px-4 py-3 text-left">Masuk Setoran Bulan</th>
                    <th className="px-4 py-3 text-left">Tanggal Transfer</th>
                    <th className="px-4 py-3 text-right">Nominal</th>
                    <th className="px-4 py-3 text-right">DO</th>
                    <th className="px-4 py-3 text-right">Kas</th>
                    <th className="px-4 py-3 text-left">Rekening</th>
                    <th className="px-4 py-3 text-left">Catatan</th>
                    <th className="px-4 py-3 text-left">Dicatat oleh</th>
                    <th className="px-4 py-3 text-center">Bukti</th>
                    {adaHapus && <th className="px-4 py-3 text-right">Aksi</th>}
                  </tr>
                </thead>
                <tbody className="divide-y divide-zinc-200">
                  {setoran.map((s, i) => (
                    <tr key={s.id} className="transition-colors hover:bg-slate-50/80">
                      <td className="px-3 py-3 text-xs text-center text-muted-foreground">{i + 1}</td>
                      <td className="px-4 py-3 font-medium whitespace-nowrap text-zinc-800">
                        {bulan(s.periode)}
                        {s.terkunci && <Lock className="inline w-3 h-3 ml-1 text-slate-400" title="Bulan ini sudah dikunci" />}
                      </td>
                      <td className="px-4 py-3 whitespace-nowrap text-zinc-700">{dayjs(s.tanggal).format('DD MMM YYYY')}</td>
                      <td className="px-4 py-3 font-semibold text-right tabular-nums text-zinc-900">Rp {rupiah(s.nominal)}</td>
                      <td className="px-4 py-3 text-right tabular-nums text-zinc-700">{rupiah(s.do)}</td>
                      <td className="px-4 py-3 text-right tabular-nums text-zinc-700">{rupiah(s.kas)}</td>
                      <td className="px-4 py-3 whitespace-nowrap text-zinc-600">{s.rekening || '—'}</td>
                      <td className="px-4 py-3 text-zinc-600">{s.catatan || '—'}</td>
                      <td className="px-4 py-3 whitespace-nowrap text-zinc-600">{s.oleh || '—'}</td>
                      <td className="px-4 py-3 text-center">
                        {s.bukti ? (
                          <a
                            href={s.bukti}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1 text-xs font-medium text-sky-700 hover:text-sky-900 hover:underline"
                          >
                            <Receipt className="w-3.5 h-3.5" /> Lihat
                          </a>
                        ) : (
                          <span className="text-zinc-400">—</span>
                        )}
                      </td>
                      {adaHapus && (
                        <td className="px-4 py-3 text-right">
                          {s.hapus ? (
                            <button type="button" title="Hapus setoran" className="text-rose-600 hover:text-rose-800" onClick={() => hapus(s)}>
                              <Trash2 className="w-4 h-4" />
                            </button>
                          ) : (
                            <span className="text-[11px] font-medium text-amber-700 bg-amber-50 px-2 py-0.5 rounded border border-amber-200">Terkunci</span>
                          )}
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
                <tfoot className="font-semibold border-t-2 bg-slate-50 text-zinc-900">
                  <tr>
                    <td colSpan={3} className="px-4 py-3 text-left">
                      Total {isSemua ? 'Semua Riwayat' : `Tahun ${tahun}`}
                    </td>
                    <td className="px-4 py-3 text-right tabular-nums text-sky-800">Rp {rupiah(jumlah('nominal'))}</td>
                    <td className="px-4 py-3 text-right tabular-nums">{rupiah(jumlah('do'))}</td>
                    <td className="px-4 py-3 text-right tabular-nums">{rupiah(jumlah('kas'))}</td>
                    <td colSpan={adaHapus ? 5 : 4} />
                  </tr>
                </tfoot>
              </table>
            </div>
          )}
        </section>
      </div>
    </>
  );
}
