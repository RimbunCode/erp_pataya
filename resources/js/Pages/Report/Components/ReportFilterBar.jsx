import { useEffect, useRef, useState } from "react";

import { router } from "@inertiajs/react";
import axios from "axios";
import { useLaravelReactI18n } from "laravel-react-i18n";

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
  const selected = useRef(null);

  // Halaman dimuat ulang (mis. pilihan berubah): hasil pencarian lama tidak berlaku lagi.
  useEffect(() => {
    setFetched(null);
    setStatus("idle");
  }, [field.options]);

  useEffect(
    () => () => {
      clearTimeout(timer.current);
      request.current?.abort();
    },
    [],
  );

  const base = fetched?.options ?? field.options ?? [];
  const truncated = fetched ? fetched.truncated : (field.truncated ?? false);
  const known = [...(field.options ?? []), ...base].find(
    (option) => option.value === current,
  );
  if (known) {
    selected.current = known;
  }
  if (current === "") {
    selected.current = null;
  }
  // Pilihan yang sedang dipakai selalu ikut, agar labelnya tidak hilang saat hasil pencarian berganti.
  const options =
    selected.current && !base.some((o) => o.value === selected.current.value)
      ? [selected.current, ...base]
      : base;

  function search(keyword) {
    clearTimeout(timer.current);
    request.current?.abort();
    setStatus("loading");
    timer.current = setTimeout(async () => {
      const controller = new AbortController();
      request.current = controller;
      try {
        const { data } = await axios.get(field.searchUrl, {
          params: { q: keyword, ...(branch ? { branch_id: branch } : {}) },
          signal: controller.signal,
        });
        setFetched({
          options: data.options ?? [],
          truncated: !!data.truncated,
        });
        setStatus("idle");
      } catch (_error) {
        if (!controller.signal.aborted) {
          setStatus("error");
        }
      }
    }, SEARCH_DEBOUNCE_MS);
  }

  return (
    <>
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
        onSearchChange={search}
        onValueChange={(value) => onChange(value ?? "")}
      />
      {truncated && status === "idle" && (
        <p className="text-xs text-muted-foreground">
          {t("report.filter.party_search_more")}
        </p>
      )}
    </>
  );
}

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
