import { formatNumber } from "@/lib/numberFormat";

/** Pola cadangan bila perusahaan belum punya pola angka: ribuan koma, 2 desimal. */
const FALLBACK_NUMBER_FORMAT = "#,###.##";

/**
 * Format angka uang untuk tampilan dialog dan panel Faktur Pajak (nilai berasal dari server, tidak dihitung ulang).
 * Mengikuti pola angka perusahaan (`preferences.default_number_format`) lewat helper yang sama dengan komponen keuangan
 * lain (`useAmountFormat`), bukan locale browser.
 * @param {number|string|null|undefined} value
 * @param {string} [numberFormat] pola seperti `#.###,##`; kosong memakai pola cadangan 2 desimal
 * @returns {string}
 */
export function formatAmount(value, numberFormat) {
  const number = Number(value ?? 0);

  return Number.isFinite(number)
    ? formatNumber(number, {
        full: true,
        numberFormat: numberFormat || FALLBACK_NUMBER_FORMAT,
      })
    : String(value);
}
