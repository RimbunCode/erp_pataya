import { parseNumberFormat } from "@/Components/NumberInput/parseNumberFormat";

/**
 * Memformat uang laporan keuangan dari string desimal server tanpa mengubahnya ke Number, supaya nilai besar tidak
 * berubah. Jumlah desimal minimal mengikuti pola format perusahaan; angka di belakangnya hanya tampil bila tidak nol.
 * @param {string|null|undefined} value string desimal, mis. "-1234567.5000"
 * @param {string} [numberFormat] pola seperti `#.###,##`
 * @returns {string}
 */
export function formatAmount(value, numberFormat) {
  if (value === null || value === undefined || value === "") {
    return "";
  }

  const { groupSeparator, decimalSeparator, decimalScale } =
    parseNumberFormat(numberFormat);
  const text = String(value);
  const negative = text.startsWith("-");
  const [integer, fraction = ""] = (negative ? text.slice(1) : text).split(".");
  const decimals = fraction.replace(/0+$/, "").padEnd(decimalScale, "0");
  const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, groupSeparator);

  return `${negative ? "-" : ""}${grouped}${decimals ? decimalSeparator + decimals : ""}`;
}
