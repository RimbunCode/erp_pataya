import { formatNumber } from "@/Components/NumberInput/formatNumber";

/**
 * Format angka uang untuk tampilan dialog dan panel Faktur Pajak (nilai berasal dari server, tidak dihitung ulang).
 * Mengikuti pola angka perusahaan (`preferences.default_number_format`), sama seperti komponen keuangan lain, bukan locale browser.
 * @param {number|string|null|undefined} value
 * @param {string} [numberFormat] pola seperti `#.###,##`
 * @returns {string}
 */
export function formatAmount(value, numberFormat) {
  const number = Number(value ?? 0);

  return Number.isFinite(number)
    ? formatNumber(number, { numberFormat })
    : String(value);
}
