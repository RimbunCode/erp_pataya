import { router } from "@inertiajs/react";

import { Input } from "@/Components/ui/input";
import { Label } from "@/Components/ui/label";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/Components/ui/select";

// Radix Select tidak menerima nilai kosong, jadi "semua" memakai sentinel ini.
const ALL_OPTION = "__all__";

// Bar filter dasar laporan (spec Req 2). Setiap perubahan langsung memuat ulang
// halaman lewat Inertia. Semua kunci dikirim, termasuk yang kosong, supaya
// ReportFilterStore memperlakukannya sebagai filter eksplisit dan menimpa nilai
// lama di session.
export default function ReportFilterBar({ fields = [], values = {} }) {
  if (fields.length === 0) {
    return null;
  }

  // `clears`: isian lain yang tidak lagi berlaku saat isian ini diubah (mis. periode vs tanggal).
  // `default`: nilai bawaan yang sedang dipakai server; hanya ditampilkan, tidak dikirim, supaya tidak tersimpan.
  // `keeps`: pasangan rentang yang masih bawaan ikut dikirim seperti terlihat saat isian ini diubah.
  function change(key, value) {
    const changed = fields.find((field) => field.key === key);
    const cleared = changed?.clears ?? [];
    const kept = changed?.keeps ?? [];
    const next = {};
    for (const field of fields) {
      const stored =
        values[field.key] || (kept.includes(field.key) && field.default) || "";
      next[field.key] = cleared.includes(field.key) ? "" : stored;
    }
    next[key] = value;

    router.get(window.location.pathname, next, {
      preserveState: true,
      preserveScroll: true,
      replace: true,
    });
  }

  return (
    <div className="grid grid-cols-1 gap-3 rounded-lg border bg-card p-4 md:grid-cols-2 xl:grid-cols-4">
      {fields.map((field) => {
        const id = `report-filter-${field.key}`;
        const current = values[field.key] ?? "";

        // `month` = masa pajak (`YYYY-MM`), dikirim apa adanya ke server.
        if (field.type === "date" || field.type === "month") {
          return (
            <div key={field.key} className="flex flex-col gap-1.5">
              <Label htmlFor={id}>{field.label}</Label>
              <Input
                id={id}
                type={field.type}
                value={current || (field.default ?? "")}
                onChange={(event) => change(field.key, event.target.value)}
              />
            </div>
          );
        }

        return (
          <div key={field.key} className="flex flex-col gap-1.5">
            <Label htmlFor={id}>{field.label}</Label>
            <Select
              value={current === "" ? ALL_OPTION : current}
              onValueChange={(value) =>
                change(field.key, value === ALL_OPTION ? "" : value)
              }
            >
              <SelectTrigger id={id}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL_OPTION}>Semua</SelectItem>
                {(field.options ?? []).map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        );
      })}
    </div>
  );
}
