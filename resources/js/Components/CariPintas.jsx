import React, { useEffect, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Building2, Search } from 'lucide-react';
import { Command as CommandPrimitive } from 'cmdk';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/shadcn/ui/dialog';
import { pindahKantor, tutup } from './GlobalBranchFilter';

// Menu = isi sidebar yang sedang tampil, dibaca saat palet dibuka: hak menu sudah
// dihitung Sidebar, jadi daftarnya selalu sama dengan sidebar. ponytail: sidebar
// HP (sheet) tidak ada di DOM selama tertutup, jadi pintasan ini untuk desktop.
const bacaMenu = () =>
  [...document.querySelectorAll('[data-sidebar="content"] a[href]')].map((a) => {
    const sub = a.closest('[data-cari-grup]')?.dataset.cariGrup;
    const grup = a.closest('[data-sidebar="group"]')?.querySelector('[data-sidebar="group-label"]')?.textContent?.trim();
    // Ikon: milik tautannya sendiri, atau ikon judul seksi (submenu tidak punya ikon).
    const ikon = (a.querySelector('svg') ?? a.closest('[data-cari-grup]')?.querySelector('svg'))?.outerHTML ?? '';
    return { judul: a.textContent.replace(/\bFIX\b/, '').trim(), href: a.getAttribute('href'), grup: sub ?? grup ?? '', ikon };
  });

/**
 * Palet: ukuran & warna disalin dari Command shadcn di app_laravel
 * (components/ui/command.tsx + CommandDialog), supaya dua aplikasi sama rasanya.
 */
const Palet = ({ open, onClose, judul, placeholder, kosong, children }) => (
  <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
    <DialogContent className="max-w-lg p-0 gap-0 overflow-hidden" closeClassName="top-3.5">
      <DialogTitle className="sr-only">{judul}</DialogTitle>
      <DialogDescription className="sr-only">{placeholder}</DialogDescription>
      <CommandPrimitive className="flex flex-col w-full h-full overflow-hidden rounded-md bg-white text-slate-950">
        <div className="flex items-center h-12 gap-2 px-3 pr-10 border-b">
          <Search className="w-5 h-5 opacity-50 shrink-0" />
          <CommandPrimitive.Input
            placeholder={placeholder}
            className="flex w-full h-12 py-3 text-sm bg-transparent border-0 rounded-md outline-none focus:ring-0 focus:outline-none placeholder:text-slate-500"
          />
        </div>
        <CommandPrimitive.List className="max-h-[300px] scroll-py-1 overflow-x-hidden overflow-y-auto">
          <CommandPrimitive.Empty className="py-6 text-sm text-center">{kosong}</CommandPrimitive.Empty>
          {children}
        </CommandPrimitive.List>
      </CommandPrimitive>
    </DialogContent>
  </Dialog>
);

const Grup = (props) => (
  <CommandPrimitive.Group
    {...props}
    className="overflow-hidden p-1 px-2 text-slate-950 [&_[cmdk-group-heading]]:px-2 [&_[cmdk-group-heading]]:py-1.5 [&_[cmdk-group-heading]]:text-xs [&_[cmdk-group-heading]]:font-medium [&_[cmdk-group-heading]]:text-slate-500"
  />
);

const Baris = ({ children, ...props }) => (
  <CommandPrimitive.Item
    {...props}
    className="relative flex items-center gap-2 px-2 py-3 text-sm rounded-sm outline-none cursor-default select-none data-[selected=true]:bg-slate-100 data-[selected=true]:text-slate-900 [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg]:w-5 [&_svg]:h-5 [&_svg]:text-slate-500"
  >
    {children}
  </CommandPrimitive.Item>
);

/** Ctrl+K = cari menu, Ctrl+Shift+K = pilih kantor; palet di tengah layar (sama dengan app_laravel). */
export default function CariPintas() {
  const { auth } = usePage().props;
  const kantor = auth?.global_filter?.allowed_branches ?? [];
  const [mode, setMode] = useState(null); // 'menu' | 'kantor' | null
  const [menu, setMenu] = useState([]);

  const buka = (m) => {
    if (m === 'menu') setMenu(bacaMenu());
    setMode((x) => (x === m ? null : m));
  };

  useEffect(() => {
    const tekan = (e) => {
      if (!(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'k') return;
      e.preventDefault();
      buka(e.shiftKey ? (kantor.length > 1 ? 'kantor' : null) : 'menu');
    };
    window.addEventListener('keydown', tekan);
    return () => window.removeEventListener('keydown', tekan);
  }, [kantor.length]);

  const grup = menu.reduce((g, m) => ((g[m.grup] ??= []).push(m), g), {});

  return (
    <>
      <button
        type="button"
        onClick={() => buka('menu')}
        className="hidden md:inline-flex items-center h-8 gap-2 px-2.5 text-xs border rounded-md text-slate-500 hover:bg-slate-50"
      >
        <Search className="w-3.5 h-3.5" />
        Cari menu
        <kbd className="px-1 font-mono text-[10px] border rounded bg-slate-100">Ctrl K</kbd>
      </button>

      <Palet open={mode === 'menu'} onClose={() => setMode(null)} judul="Cari menu" placeholder="Ketik nama menu…" kosong="Menu tidak ditemukan.">
          {Object.entries(grup).map(([g, isi]) => (
            <Grup key={g} heading={g}>
              {isi.map((m) => (
                <Baris
                  key={m.href + m.judul}
                  value={`${m.judul} ${g}`}
                  onSelect={() => {
                    setMode(null);
                    router.visit(m.href);
                  }}
                >
                  <span className="contents" dangerouslySetInnerHTML={{ __html: m.ikon }} />
                  <span>{m.judul}</span>
                  <span className="ml-auto text-xs tracking-widest text-slate-500">{g}</span>
                </Baris>
              ))}
            </Grup>
          ))}
      </Palet>

      <Palet open={mode === 'kantor'} onClose={() => setMode(null)} judul="Pindah kantor" placeholder="Ketik nama kantor…" kosong="Kantor tidak ditemukan.">
          <Grup heading="Pindah kantor">
            {kantor.map((b) => (
              <Baris
                key={b.id}
                value={`${b.unit} ${b.type ?? ''}`}
                onSelect={() => {
                  setMode(null);
                  pindahKantor(kantor, b.id);
                }}
              >
                <Building2 />
                <span>
                  {b.unit} {b.type ? <span className="text-slate-400">({b.type})</span> : ''}
                </span>
                {tutup(b) && <span className="text-[10px] font-semibold text-red-600">TUTUP</span>}
                {String(b.id) === String(auth.global_filter.active_branch_id) && (
                  <span className="ml-auto text-[10px] font-semibold rounded px-1.5 py-0.5 bg-emerald-100 text-emerald-700">aktif</span>
                )}
              </Baris>
            ))}
          </Grup>
      </Palet>
    </>
  );
}
