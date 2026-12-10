import React, { useState } from 'react';
import dayjs from 'dayjs';

import SearchComponent from '@/Components/shadcn/SearchComponent';
import FilterBar from '@/Components/FilterBar';
import { router, usePage } from '@inertiajs/react';
import useMuatDrawer from '@/Hooks/useMuatDrawer';
import { FilterAngsuranContext } from './FilterAngsuran';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/shadcn/ui/sheet';
import { Popover, PopoverContent, PopoverTrigger } from '@/shadcn/ui/popover';
import AngsuranTable from './Components/AngsuranTable';
import BukuStorting from './Components/BukuStorting';
import { Button } from '@/shadcn/ui/button';
import { BookOpen, ChevronLeft, ChevronRight, FilterIcon } from 'lucide-react';
import AngsuranTableMobile from './Components/AngsuranTableMobile';
import { Input } from '@/shadcn/ui/input';
import BukuStortingMobile from './Components/BukuStortingMobile';
import SatuanAngka from '@/Components/SatuanAngka';
import VideoTutorialButton from '@/Components/VideoTutorialButton';

/**
 * Filter HP & desktop sama-sama `FilterBar` (chip instan, tanpa tombol
 * submit) seperti menu Drop; `SearchComponent` disisakan cuma untuk filter
 * Unit/Wilayah lewat popover kecil. HP (`mobile_apps.angsuran`) memilih
 * tanggal, desktop (`pinjaman.index_pinjaman`) memilih hari tagih + bulan.
 */
const Angsuran = ({
  datas,
  dateOfWeek,
  sirkulasi,
  urlLink,
  localState,
  type = 'desktop',
  judul = 'Angsuran Lancar',
  videoTutorials,
  aksi = null, // tombol tambahan di samping judul (mis. Input ML di menu ML)
}) => {
  const { server_filter } = usePage().props;
  const [stortingBuka, setStortingBuka] = useState(
    () => new URLSearchParams(window.location.search).get('tab') === 'bukustorting',
  );

  // Klik angka storting (desktop): tutup sheet, sorot + geser ke kolom tanggal itu
  // di buku angsuran halaman ini (sama dengan Perbaikan Angsuran). Drawer buku
  // angsuran tetap dipakai di Rekap 1, yang tidak punya buku di halamannya.
  const [sorot, setSorot] = useState(null);
  const keTanggal = (d) => {
    setStortingBuka(false);
    setSorot(null);
    requestAnimationFrame(() => setSorot(dayjs(d).format('YYYY-MM-DD')));
  };

  // Drawer storting desktop: geser bulan (prev/next) di dalam drawer. Bulan halaman =
  // data halaman; bulan lain dimuat dari buku_angsuran_json. Klik nama bulan =
  // pakai bulan itu sebagai filter halaman (mas 2026-12-05).
  const [bulanLihat, setBulanLihat] = useState(server_filter.month);
  const bulanLain = type === 'desktop' && stortingBuka && bulanLihat !== server_filter.month;
  const { isi: isiLain, galat: galatLain } = useMuatDrawer(
    bulanLain,
    route('pinjaman.buku_angsuran_json'),
    {
      kelompok: server_filter.kelompok,
      hari: server_filter.hari,
      month: bulanLihat,
      ...(server_filter.branch_id ? { branch_id: server_filter.branch_id } : {}),
      ...(server_filter.wilayah ? { wilayah: server_filter.wilayah } : {}),
    },
    `${server_filter.kelompok}|${server_filter.hari}|${bulanLihat}|${server_filter.branch_id}`,
    { muatUlangSesudahSimpan: true },
  );
  const geserBulan = (n) => setBulanLihat((b) => dayjs(`${b}-01`).add(n, 'month').format('YYYY-MM'));
  const pakaiBulan = () => {
    setStortingBuka(false);
    if (bulanLihat === server_filter.month) return;
    router.get(window.location.pathname, {
      ...Object.fromEntries(new URLSearchParams(window.location.search)),
      month: bulanLihat,
    });
  };
  const bukaStorting = (o) => {
    if (o) setBulanLihat(server_filter.month);
    setStortingBuka(o);
  };

  const canFilterUnit =
    server_filter.userAuthorized.canShowBranch ||
    server_filter.userAuthorized.canShowGroupingBranch;

  // Dibawa serta saat FilterBar bernavigasi, supaya pilihan Unit/Wilayah
  // yang sedang aktif tidak ikut hilang ketika user cuma ganti hari/bulan.
  const unitExtraParams = {};
  if (server_filter.branch_id) unitExtraParams.branch_id = server_filter.branch_id;
  if (server_filter.wilayah) unitExtraParams.wilayah = server_filter.wilayah;

  // Remount SearchComponent (filter Unit) tiap kali hari/bulan/kelompok
  // berubah lewat FilterBar - komponen itu cuma membaca server_filter SEKALI
  // saat mount, jadi tanpa key baru dia bisa submit nilai hari/bulan lama.
  const searchComponentKey = `${server_filter.tanggal ?? server_filter.hari}-${server_filter.month}-${server_filter.kelompok}`;

  return (
    <>
      {/* Satu tata letak untuk HP & desktop: filter chip instan (FilterBar),
          tanpa tombol submit. HP = buku harian (pilih tanggal), desktop =
          buku bulanan (pilih hari tagih + bulan). */}
      <div className="flex flex-wrap items-center justify-between gap-3 mb-3">
        <div>
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-xl font-semibold tracking-tight">{judul}</h1>
            <VideoTutorialButton videos={videoTutorials} menu="angsuran" buttonText="Video Panduan" />
            {aksi}
          </div>
          {type === 'desktop' && (
            <p className="text-xs text-muted-foreground">Buku angsuran bulanan per kelompok & hari tagih. <SatuanAngka /></p>
          )}
        </div>
        {canFilterUnit && (
          <Popover>
            <PopoverTrigger asChild>
              <Button variant="outline">
                <FilterIcon className="h-4" />
                <span className="sr-only sm:not-sr-only sm:whitespace-nowrap">Unit</span>
              </Button>
            </PopoverTrigger>
            <PopoverContent>
              <SearchComponent
                key={searchComponentKey}
                urlLink={urlLink}
                localState={localState}
                searchBranch={server_filter.userAuthorized.canShowBranch}
                searchGroupingBranch={server_filter.userAuthorized.canShowGroupingBranch}
              />
            </PopoverContent>
          </Popover>
        )}
      </div>

      <div className="mb-3">
        <FilterBar
          urlLink={urlLink}
          storageKey={localState}
          showHari={type === 'desktop'}
          showMonth={type === 'desktop'}
          showTanggal={type === 'mobile'}
          showKelompok={server_filter.userAuthorized.canShowKelompok}
          extraParams={unitExtraParams}
        />
      </div>

      {server_filter.is_libur && (
        <div className="p-3 mb-3 text-sm border rounded-lg border-amber-300 bg-amber-50/60 text-amber-900">
          <b>
            {server_filter.tanggal} — hari libur
            {server_filter.libur_alasan ? ` (${server_filter.libur_alasan})` : ''}
          </b>
          . Tidak ada tarikan pada hari libur, jadi tidak ada yang perlu diisi. Pilih tanggal hari kerja untuk melihat
          atau mengisi angsuran.
        </div>
      )}

      {server_filter.koreksi_kunci && (
        <div className="p-3 mb-3 text-sm border rounded-lg border-amber-300 bg-amber-50 text-amber-900">
          <b>Tanggal {server_filter.tanggal} sudah dikunci kasir.</b> Anda boleh mengoreksi — perubahan akan membuka kunci
          tanggal ini otomatis (tercatat). Kunci lagi lewat Rekap 1.
        </div>
      )}
      {server_filter.is_locked && (
        <div className="p-3 mb-3 text-sm border rounded-lg border-slate-300 bg-slate-50 text-slate-700">
          <b>Tanggal {server_filter.tanggal} sudah dikunci kasir.</b> Data bisa dilihat tapi tidak bisa diubah. Membuka
          kunci lewat jalur resmi kasir.
        </div>
      )}
      {type === 'mobile' && server_filter.is_libur ? null : (
      <>
        {/* Buku Storting dibuka sebagai drawer di atas buku angsuran (dulu
            tab). Datanya sama dengan halaman ini - tidak ada muat tambahan.
            ?tab=bukustorting (link dari Kesiapan Migrasi) membukanya langsung. */}
        <div className={type === 'desktop' ? 'sticky z-30 flex items-center justify-end h-12 bg-white top-14' : 'flex justify-end mb-2'}>
          {/* Tombol utama halaman ini - dibuat menonjol (isi biru, teks putih). */}
          <Button
            type="button"
            onClick={() => bukaStorting(true)}
            className="gap-1 font-semibold text-white shadow-sm bg-sky-600 hover:bg-sky-700"
          >
            <BookOpen className="w-4 h-4" />
            Buku Storting
          </Button>
        </div>
        {type === 'mobile' && <AngsuranTableMobile dateOfWeek={dateOfWeek} datas={datas} />}
        {type === 'desktop' && <AngsuranTable dateOfWeek={dateOfWeek} datas={datas} sorot={sorot} atasKepala="top-[6.5rem]" />}

        <Sheet open={stortingBuka} onOpenChange={bukaStorting}>
          <SheetContent side="right" className="flex flex-col w-full p-0 sm:max-w-5xl lg:max-w-none">
            <SheetHeader className="px-5 py-4 border-b pr-14 shrink-0">
              <SheetTitle>Buku Storting</SheetTitle>
              <SheetDescription>
                Kelompok {server_filter.kelompok}
                {server_filter.hari ? ` · ${server_filter.hari}` : ''}
                {type === 'mobile' && server_filter.tanggal ? ` · ${server_filter.tanggal}` : ''}
              </SheetDescription>
              {type === 'desktop' && (
                <div className="flex items-center gap-1 pt-1">
                  <Button type="button" variant="outline" size="icon" className="w-8 h-8" onClick={() => geserBulan(-1)} title="Bulan sebelumnya">
                    <ChevronLeft className="w-4 h-4" />
                  </Button>
                  <button
                    type="button"
                    onClick={pakaiBulan}
                    title="Pakai bulan ini sebagai filter halaman"
                    className="px-3 h-8 text-sm font-semibold capitalize rounded-md text-sky-700 bg-sky-50 border border-sky-200 hover:bg-sky-100"
                  >
                    {dayjs(`${bulanLihat}-01`).format('MMMM YYYY')}
                  </button>
                  <Button type="button" variant="outline" size="icon" className="w-8 h-8" onClick={() => geserBulan(1)} title="Bulan berikutnya">
                    <ChevronRight className="w-4 h-4" />
                  </Button>
                </div>
              )}
            </SheetHeader>
            <div className="flex-1 min-h-0 p-3 overflow-auto scrollbar-thin">
              {type === 'mobile' && (
                <BukuStortingMobile dateOfWeek={dateOfWeek} datas={datas} sirkulasi={sirkulasi} />
              )}
              {type === 'desktop' && !bulanLain && (
                <BukuStorting dateOfWeek={dateOfWeek} datas={datas} sirkulasi={sirkulasi} pas onKlikTanggal={keTanggal} />
              )}
              {bulanLain && galatLain && <div className="text-sm text-red-600">{galatLain}</div>}
              {bulanLain && !isiLain && !galatLain && <div className="text-sm text-slate-500 animate-pulse">Memuat…</div>}
              {bulanLain && isiLain && (
                <FilterAngsuranContext.Provider value={isiLain.server_filter}>
                  <BukuStorting dateOfWeek={isiLain.dateOfWeek} datas={isiLain.datas} sirkulasi={isiLain.sirkulasi} pas />
                </FilterAngsuranContext.Provider>
              )}
            </div>
          </SheetContent>
        </Sheet>
      </>
      )}
    </>
  );
};

export default Angsuran;
