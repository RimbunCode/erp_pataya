import { Head, usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import AppLayout from "@/Layouts/AppLayout";
import { formatIsoDate } from "@/lib/utils";

import FinanceBanners from "./Components/FinanceBanners";
import { formatAmount } from "./Components/formatAmount";
import ReportFilterBar from "./Components/ReportFilterBar";
import ReportLayout from "./Components/ReportLayout";

const ZERO = /^-?0*(\.0*)?$/;
const isZero = (value) =>
  value === null || value === undefined || ZERO.test(value);

const HEAD = "px-3 py-2 text-right";
const CELL = "whitespace-nowrap px-3 py-1.5 text-right tabular-nums";

// Satu bagian: pajak keluaran (penjualan), masukan (pembelian), atau sumber lain. Kolom DPP, pajak menurut dokumen, dan
// selisih hanya ada bila pengguna boleh membaca dokumen sumbernya; selebihnya tidak dikirim server.
function Section({ section, showDocuments, numberFormat }) {
  const { t } = useLaravelReactI18n();
  const prefix = "report.finance.page.tax_summary";
  const columns = showDocuments ? 6 : 3;

  return (
    <section
      aria-label={section.label}
      className="overflow-x-auto rounded-lg border bg-card"
    >
      <h2 className="border-b bg-muted/50 px-3 py-2 font-semibold">
        {section.label}
      </h2>
      <table className="w-full text-sm">
        <thead className="border-b bg-muted/50">
          <tr>
            <th className="px-3 py-2 text-left">{t(`${prefix}.tax`)}</th>
            <th className="px-3 py-2 text-left">{t(`${prefix}.version`)}</th>
            {showDocuments && <th className={HEAD}>{t(`${prefix}.dpp`)}</th>}
            <th className={HEAD}>{t(`${prefix}.ledger`)}</th>
            {showDocuments && (
              <>
                <th className={HEAD}>{t(`${prefix}.document`)}</th>
                <th className={HEAD}>{t(`${prefix}.difference`)}</th>
              </>
            )}
          </tr>
        </thead>
        {section.rows.map((row) => (
          <tbody key={row.key} className="border-b">
            <tr>
              <th scope="row" className="px-3 py-1.5 text-left font-normal">
                <span className="font-medium">{row.tax}</span>
                <span className="ml-2 text-xs text-muted-foreground">
                  {row.categoryLabel}
                </span>
              </th>
              <td className="px-3 py-1.5">
                {row.version === null
                  ? "-"
                  : t("report.finance.tax_summary.version", {
                      version: row.version,
                      rate: row.rate,
                    })}
              </td>
              {showDocuments && (
                <td className={CELL}>{formatAmount(row.dpp, numberFormat)}</td>
              )}
              <td className={CELL}>{formatAmount(row.ledger, numberFormat)}</td>
              {showDocuments && (
                <>
                  <td className={CELL}>
                    {formatAmount(row.document, numberFormat)}
                  </td>
                  <td className={CELL}>
                    {formatAmount(row.difference, numberFormat)}
                  </td>
                </>
              )}
            </tr>
            {showDocuments && row.explained.length > 0 && (
              <tr>
                <td
                  colSpan={columns}
                  className="px-3 pb-2 text-xs text-muted-foreground"
                >
                  <ul className="list-disc pl-5">
                    {row.explained.map((part) => (
                      <li key={part.key}>
                        {part.label}: {formatAmount(part.amount, numberFormat)}
                      </li>
                    ))}
                  </ul>
                </td>
              </tr>
            )}
          </tbody>
        ))}
        <tfoot className="font-semibold">
          <tr>
            <th
              scope="row"
              colSpan={showDocuments ? 3 : 2}
              className="px-3 py-1.5 text-left"
            >
              {t(`${prefix}.ppn_total`)}
            </th>
            <td className={CELL}>{formatAmount(section.ppn, numberFormat)}</td>
            {showDocuments && <td colSpan={2} />}
          </tr>
        </tfoot>
      </table>
    </section>
  );
}

function AmountRows({ lines, numberFormat }) {
  return lines.map(([key, label, amount, strong]) => (
    <tr key={key} className={strong ? "border-b font-medium" : "border-b"}>
      <th
        scope="row"
        className={`px-3 py-1.5 text-left ${strong ? "" : "pl-8 font-normal"}`}
      >
        {label}
      </th>
      <td className={CELL}>{formatAmount(amount, numberFormat)}</td>
    </tr>
  ));
}

// Rekonsiliasi Faktur Pajak (Requirement 8.2): jumlah sebab selisih sama dengan selisihnya. `scope` memilih kelompok
// teks: "faktur" (Faktur Pajak keluaran, penjualan) atau "faktur_input" (Faktur Pajak Masukan, pembelian; Task 15).
function Faktur({ faktur, numberFormat, scope = "faktur" }) {
  const { t } = useLaravelReactI18n();
  const title = t(`report.finance.tax_summary.${scope}.title`);
  const lines = [
    [
      "faktur",
      t(`report.finance.tax_summary.${scope}.faktur`),
      faktur.faktur,
      true,
    ],
    [
      "ledger",
      t(`report.finance.tax_summary.${scope}.ledger`),
      faktur.ledger,
      true,
    ],
    [
      "difference",
      t(`report.finance.tax_summary.${scope}.difference`),
      faktur.difference,
      true,
    ],
    ...faktur.components.map((part) => [
      part.key,
      part.label,
      part.amount,
      false,
    ]),
  ];

  return (
    <section aria-label={title} className="rounded-lg border bg-card">
      <h2 className="border-b bg-muted/50 px-3 py-2 font-semibold">{title}</h2>
      <table className="w-full text-sm">
        <tbody>
          <AmountRows lines={lines} numberFormat={numberFormat} />
        </tbody>
      </table>
      {/* Petunjuk saja (Requirement 6.6): label sebab dan hitungan tidak berubah, dan Rekap tidak diberi aksi. */}
      {faktur.components.some((part) => part.key === "not_issued") && (
        <p
          role="note"
          data-testid={
            scope === "faktur"
              ? "tax-summary-not-issued-hint"
              : "tax-summary-input-not-issued-hint"
          }
          className="border-t px-3 py-2 text-xs text-muted-foreground"
        >
          {t(`report.finance.tax_summary.${scope}.not_issued_hint`)}
        </p>
      )}
    </section>
  );
}

// Faktur yang punya jurnal aktif tetapi tanpa baris pajak terpisah (Requirement 8.3).
function Unsplit({ unsplit, numberFormat }) {
  const { t, currentLocale } = useLaravelReactI18n();
  const locale = currentLocale?.();
  const title = t("report.finance.tax_summary.unsplit.title");
  const entries = Object.entries(unsplit).filter(
    ([, value]) => value !== null && value.count > 0,
  );

  return (
    <section aria-label={title} className="rounded-lg border bg-card">
      <h2 className="border-b bg-muted/50 px-3 py-2 font-semibold">{title}</h2>
      <table className="w-full text-sm">
        <tbody>
          {entries.map(([side, value]) => (
            <tr key={side} className="border-b">
              <th scope="row" className="px-3 py-1.5 text-left font-normal">
                {t(`report.finance.tax_summary.unsplit.${side}`, {
                  count: value.count,
                  returns: value.returns,
                })}
                <span className="block text-xs text-muted-foreground">
                  {value.cutover
                    ? t("report.finance.page.tax_summary.cutover", {
                        date: formatIsoDate(value.cutover, locale),
                      })
                    : t("report.finance.page.tax_summary.cutover_none")}
                </span>
              </th>
              <td className={CELL}>
                <span className="sr-only">
                  {t("report.finance.page.tax_summary.amount")}
                </span>
                {formatAmount(value.amount, numberFormat)}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </section>
  );
}

export default function TaxSummary() {
  const { t } = useLaravelReactI18n();
  const {
    report,
    kpi,
    sections = [],
    documentAccess = {},
    faktur,
    fakturInput,
    unsplit = {},
    total,
    checks,
    notices,
    filterFields,
    filterValues,
    preferences,
  } = usePage().props;
  const numberFormat = preferences?.default_number_format;

  const hasFaktur = (value) =>
    value &&
    (!isZero(value.faktur) ||
      !isZero(value.ledger) ||
      value.components.length > 0);
  const showFaktur = hasFaktur(faktur);
  const showFakturInput = hasFaktur(fakturInput);
  const showUnsplit = Object.values(unsplit).some(
    (value) => value !== null && value.count > 0,
  );
  const isEmpty =
    sections.length === 0 && !showFaktur && !showFakturInput && !showUnsplit;

  return (
    <AppLayout>
      <Head title={report.name} />
      <div className="flex flex-col gap-4">
        <h1 className="text-2xl font-semibold">{report.name}</h1>
        <FinanceBanners notices={notices} checks={checks} rowCount={total} />
        <ReportLayout
          kpi={kpi}
          filters={
            <ReportFilterBar fields={filterFields} values={filterValues} />
          }
        />
        {isEmpty && (
          <p className="rounded-lg border bg-card p-6 text-center text-muted-foreground">
            {t("report.finance.page.empty")}
          </p>
        )}
        {sections.map((section) => (
          <Section
            key={section.side}
            section={section}
            showDocuments={documentAccess[section.side] === true}
            numberFormat={numberFormat}
          />
        ))}
        {showFaktur && <Faktur faktur={faktur} numberFormat={numberFormat} />}
        {showFakturInput && (
          <Faktur
            faktur={fakturInput}
            numberFormat={numberFormat}
            scope="faktur_input"
          />
        )}
        {showUnsplit && (
          <Unsplit unsplit={unsplit} numberFormat={numberFormat} />
        )}
      </div>
    </AppLayout>
  );
}
