import { usePage } from "@inertiajs/react";
import axios from "axios";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { useState } from "react";

import ConsistencyWarning from "./ConsistencyWarning";
import KpiStrip from "./KpiStrip";

// Blok konten seragam semua laporan: peringatan konsistensi, bar filter, tombol unduh, strip KPI,
// dan grafik (opsional). Blok ini dirender lewat prop `beforeTable` milik DataTable2, jadi judul
// laporan (h1 dari translateKey) tampil di atasnya dan tabel data di bawahnya (Req 1.1 dan 1.2).
//
// Kunci laporan dan izin hitung ulang dibaca dari props halaman, jadi halaman laporan cukup
// meneruskan filter, KPI, konsistensi, dan grafik.
export default function ReportLayout({
  kpi = [],
  consistency = null,
  filters = null,
  chart = null,
}) {
  const { t } = useLaravelReactI18n();
  const page = usePage();
  const { report, canRecount = false, errors = {} } = page.props;
  const [recounted, setRecounted] = useState(null);

  // Query string halaman aktif. Saat render di server tidak ada `window`, jadi dibaca dari alamat halaman Inertia.
  const search =
    typeof window === "undefined"
      ? (page.url?.match(/\?[^#]*/)?.[0] ?? "")
      : window.location.search;

  // Hasil hitung ulang menggantikan nilai KPI yang kuncinya sama, dan diberi penanda (Req 5.7).
  const kpiItems = recounted
    ? kpi.map((item) =>
        recounted.values[item.key] !== undefined
          ? { ...item, value: recounted.values[item.key], recounted: true }
          : item,
      )
    : kpi;

  // Filter aktif ikut dibawa lewat query string halaman, supaya export dan hitung ulang
  // memakai filter yang sama dengan tabel (Req 4.1).
  async function recount() {
    const { data } = await axios.get(
      route("reports.recount", { report: report.key }) + search,
      { headers: { Accept: "application/json" } },
    );
    setRecounted(data);
  }

  function exportUrl(format) {
    return route("reports.export", { report: report.key, format }) + search;
  }

  return (
    <div className="flex flex-col gap-4">
      {consistency && (
        <ConsistencyWarning
          {...consistency}
          reportKey={report.key}
          canRecount={canRecount}
          onRecount={recount}
        />
      )}
      {filters}
      {errors.export && (
        <p
          role="alert"
          className="rounded-lg border border-destructive/50 bg-destructive/10 p-3 text-sm"
        >
          {errors.export}
        </p>
      )}
      <div className="flex flex-wrap justify-end gap-2">
        <a
          href={exportUrl("pdf")}
          className="inline-flex items-center rounded-md border px-3 py-1.5 text-sm hover:bg-accent"
        >
          {t("report.page.download_pdf")}
        </a>
        <a
          href={exportUrl("csv")}
          className="inline-flex items-center rounded-md border px-3 py-1.5 text-sm hover:bg-accent"
        >
          {t("report.page.download_csv")}
        </a>
      </div>
      <KpiStrip items={kpiItems} />
      {chart}
    </div>
  );
}
