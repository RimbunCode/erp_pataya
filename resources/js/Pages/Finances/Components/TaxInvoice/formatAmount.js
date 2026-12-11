/**
 * Format angka uang untuk tampilan dialog dan panel Faktur Pajak (nilai berasal dari server, tidak dihitung ulang).
 * @param {number|string|null|undefined} value
 * @returns {string}
 */
export function formatAmount(value) {
  const number = Number(value ?? 0);

  return Number.isFinite(number)
    ? number.toLocaleString(undefined, { maximumFractionDigits: 2 })
    : String(value);
}
