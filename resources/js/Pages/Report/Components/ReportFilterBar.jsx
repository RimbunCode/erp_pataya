import { useEffect, useMemo, useRef, useState } from "react";

import { router } from "@inertiajs/react";
import axios from "axios";
import { useLaravelReactI18n } from "laravel-react-i18n";

import DatetimePicker from "@/Components/DatetimePicker";
import SearchSelect from "@/Components/Select";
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

const SEARCH_DEBOUNCE_MS = 300;
// Identitas tetap untuk isian tanpa `options`, agar daftar turunan tidak berganti tiap render.
const NO_OPTIONS = [];

// Isian bertipe `search` (mis. pihak pada buku besar pihak): pilihan dicari di server lewat `field.searchUrl`
// sehingga tidak ada daftar besar di klien. `field.options` hanya memuat beberapa pilihan pertama dan pilihan yang
// sedang dipilih (labelnya sudah dari server, juga bila id datang dari URL). Kata kunci yang diketik tidak mengubah
// filter; hanya memilih (atau mengosongkan) yang memuat ulang halaman.
function SearchField({ field, id, current, branch, onChange }) {
  const { t } = useLaravelReactI18n();
  const [fetched, setFetched] = useState(null);
  const [status, setStatus] = useState("idle");
  const timer = useRef(null);
  const request = useRef(null);
  const skipNext = useRef(false);

  function cancel() {
    clearTimeout(timer.current);
    request.current?.abort();
    request.current = null;
  }

  // Halaman dimuat ulang (pilihan atau cabang berubah): hasil lama tidak berlaku lagi, dan pencarian yang masih
  // berjalan dibatalkan supaya responsnya tidak menimpa keadaan baru.
  useEffect(() => {
    cancel();
    setFetched(null);
    setStatus("idle");
  }, [field.options, branch]);

  useEffect(() => cancel, []);

  const base = fetched?.options ?? field.options ?? NO_OPTIONS;
  const truncated = fetched ? fetched.truncated : (field.truncated ?? false);
  // Server selalu menyertakan pihak terpilih pada `field.options` (labelnya juga bila id datang dari URL).
  const selected =
    current === ""
      ? undefined
      : (field.options ?? NO_OPTIONS).find(
          (option) => option.value === current,
        );
  // Daftar awal memuat pihak terpilih agar labelnya tampil. Sesudah ada hasil pencarian, daftar hanya berisi hasil itu
  // (supaya "tidak ditemukan" benar); labelnya kembali saat daftar ditutup dan hasil dibersihkan. Daftar harus stabil
  // antar render: `Select` mengembalikan teks isian ke label pilihan setiap kali daftarnya berganti identitas.
  const options = useMemo(
    () =>
      !fetched && selected && !base.some((o) => o.value === selected.value)
        ? [...base, selected]
        : base,
    [base, fetched, selected],
  );

  function search(keyword) {
    cancel();
    // Tombol hapus mengosongkan isian dan memuat ulang halaman; pencarian "" sesudahnya tidak diperlukan.
    if (skipNext.current) {
      skipNext.current = false;
      return;
    }
    setStatus("loading");
    timer.current = setTimeout(async () => {
      const controller = new AbortController();
      request.current = controller;
      try {
        const { data } = await axios.get(field.searchUrl, {
          params: { q: keyword, ...(branch ? { branch_id: branch } : {}) },
          signal: controller.signal,
        });
        // Respons basi (sudah ada pencarian lebih baru atau halaman dimuat ulang) diabaikan.
        if (request.current !== controller) {
          return;
        }
        setFetched({
          options: data.options ?? [],
          truncated: !!data.truncated,
        });
        setStatus("idle");
      } catch {
        if (request.current === controller && !controller.signal.aborted) {
          setStatus("error");
        }
      }
    }, SEARCH_DEBOUNCE_MS);
  }

  return (
    <SearchSelect
      id={id}
      remote
      value={current}
      options={options}
      placeholder={t("report.filter.party_search_placeholder")}
      loading={status === "loading"}
      error={status === "error"}
      loadingText={t("report.filter.party_search_loading")}
      errorText={t("report.filter.party_search_error")}
      emptyText={t("report.filter.party_search_empty")}
      hint={truncated ? t("report.filter.party_search_more") : undefined}
      onSearchChange={search}
      onOpenChange={(open) => {
        // Daftar ditutup: kembali ke daftar awal, bukan hasil pencarian terakhir.
        if (!open) {
          cancel();
          setFetched(null);
          setStatus("idle");
        }
      }}
      onValueChange={(value) => {
        if (!value) {
          // Tidak ada pihak terpilih: tidak ada yang perlu dimuat ulang.
          if (current === "") {
            return;
          }
          cancel();
          skipNext.current = true;
        }
        onChange(value ?? "");
      }}
    />
  );
}
// Bar filter dasar laporan (spec Req 2). Setiap perubahan langsung memuat ulang
// halaman lewat Inertia. Semua kunci dikirim, termasuk yang kosong, supaya
// ReportFilterStore memperlakukannya sebagai filter eksplisit dan menimpa nilai
// lama di session.
export default function ReportFilterBar({ fields = [], values = {} }) {
  const { t } = useLaravelReactI18n();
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

        if (field.type === "date") {
          const shown = current || (field.default ?? "");
          return (
            <div key={field.key} className="flex flex-col gap-1.5">
              <Label htmlFor={id}>{field.label}</Label>
              <DatetimePicker
                id={id}
                type="date"
                value={shown}
                onValueChange={(value) => {
                  // Picker juga melapor saat blur tanpa perubahan; jangan muat ulang atau simpan nilai bawaan.
                  if ((value ?? "") !== shown) {
                    change(field.key, value ?? "");
                  }
                }}
              />
            </div>
          );
        }

        // Masa pajak (`YYYY-MM`), dikirim apa adanya ke server. DatetimePicker belum punya mode bulan.
        if (field.type === "month") {
          return (
            <div key={field.key} className="flex flex-col gap-1.5">
              <Label htmlFor={id}>{field.label}</Label>
              <Input
                id={id}
                type="month"
                value={current || (field.default ?? "")}
                onChange={(event) => change(field.key, event.target.value)}
              />
            </div>
          );
        }

        if (field.type === "search") {
          return (
            <div key={field.key} className="flex flex-col gap-1.5">
              <Label htmlFor={id}>{field.label}</Label>
              <SearchField
                field={field}
                id={id}
                current={current}
                branch={values.branch_id ?? ""}
                onChange={(value) => change(field.key, value)}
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
                <SelectItem value={ALL_OPTION}>
                  {t("report.filter.all")}
                </SelectItem>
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
