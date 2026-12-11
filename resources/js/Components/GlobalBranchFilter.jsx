import { router, usePage } from "@inertiajs/react";
import React, { useState } from "react";
import { Check, ChevronsUpDown } from "lucide-react";
import { toast } from "sonner";

import { cn } from "@/lib/utils";
import { Button } from "@/shadcn/ui/button";
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from "@/shadcn/ui/command";
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from "@/shadcn/ui/popover";

// Kantor tutup = branches.isactive 0 / false.
export const tutup = (b) => b && (b.isactive === 0 || b.isactive === false || b.isactive === '0');

/** Pindah kantor aktif (dipakai combobox ini & palet Ctrl+Shift+K). */
export const pindahKantor = (daftar, branchId) => {
    // Muat ulang data kantor bisa lama: toast berputar sampai selesai, lalu
    // pesan server ("Cabang aktif berhasil diubah.") muncul lewat layout.
    const tujuan = daftar.find((b) => b.id.toString() === branchId.toString());
    const t = toast.loading(`Pindah ke ${tujuan?.unit ?? 'cabang lain'}…`);
    router.post(route('set-branch'), { branch_id: branchId }, {
        preserveState: false,
        preserveScroll: true,
        onFinish: () => toast.dismiss(t),
    });
};

export default function GlobalBranchFilter({ compact = false }) {
    const { auth } = usePage().props;
    const globalFilter = auth.global_filter;
    const [open, setOpen] = useState(false);

    if (!globalFilter || !globalFilter.allowed_branches || globalFilter.allowed_branches.length <= 1) {
        return null;
    }

    const handleChange = (branchId) => {
        setOpen(false);
        pindahKantor(globalFilter.allowed_branches, branchId);
    };

    const activeBranch = globalFilter.allowed_branches.find(
        (b) => b.id.toString() === globalFilter.active_branch_id?.toString()
    );

    const combobox = (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button
                    variant="outline"
                    role="combobox"
                    aria-expanded={open}
                    className={cn(
                        "justify-between font-normal",
                        compact ? "w-48 sm:w-60 h-8 text-xs" : "w-full bg-sidebar-background text-sm"
                    )}
                >
                    <span className="truncate">
                        {activeBranch
                            ? `${activeBranch.unit} ${activeBranch.type ? `(${activeBranch.type})` : ''}${tutup(activeBranch) ? ' (TUTUP)' : ''}`
                            : "Pilih cabang..."}
                    </span>
                    <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-[220px] p-0" align="start">
                <Command>
                    <CommandInput placeholder="Cari cabang..." />
                    <CommandList>
                        <CommandEmpty>Cabang tidak ditemukan.</CommandEmpty>
                        <CommandGroup>
                            {globalFilter.allowed_branches.map((branch) => (
                                <CommandItem
                                    key={branch.id}
                                    value={branch.unit}
                                    onSelect={() => handleChange(branch.id)}
                                >
                                    <Check
                                        className={cn(
                                            "mr-2 h-4 w-4",
                                            globalFilter.active_branch_id?.toString() === branch.id.toString()
                                                ? "opacity-100"
                                                : "opacity-0"
                                        )}
                                    />
                                    {branch.unit} {branch.type ? `(${branch.type})` : ''}
                                    {tutup(branch) && <span className="ml-1 text-[10px] font-semibold text-red-600">(TUTUP)</span>}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );

    if (compact) {
        return combobox;
    }

    return (
        <div className="px-4 py-3 border-b border-gray-700/50 bg-sidebar-accent/30">
            <label className="block text-[10px] text-gray-400 mb-1 uppercase tracking-wider font-semibold">
                Cabang Aktif
            </label>
            {combobox}
        </div>
    );
}
