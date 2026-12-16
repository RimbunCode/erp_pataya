const SERIAL_DIGITS = 17;
const STATUS_START = 2;
const STATUS_END = 4;
const NUMBER_START = 4;

/**
 * Peringatan nomor Faktur Pajak pengganti (U-FP-18, 14 Desember 2026; PER-11/PJ/2025: pengganti memakai 13 digit nomor
 * seri yang sama, hanya kode status 00/01/02/03 yang naik). Hanya berlaku bila kedua nomor 17 digit setelah tanda baca
 * dibuang; selain itu tidak ada peringatan (format resmi tidak dikodekan). Hanya peringatan, tidak menolak simpan.
 * @param {string} newSerial nomor pengganti yang diketik
 * @param {string} oldSerial nomor yang diganti
 * @returns {Array<"serial_differs"|"status_not_higher">} kode peringatan (kosong bila tidak ada)
 */
export function replacementSerialWarnings(newSerial, oldSerial) {
  const next = String(newSerial ?? "").replace(/\D/g, "");
  const previous = String(oldSerial ?? "").replace(/\D/g, "");
  if (next.length !== SERIAL_DIGITS || previous.length !== SERIAL_DIGITS) {
    return [];
  }

  const warnings = [];
  if (next.slice(NUMBER_START) !== previous.slice(NUMBER_START)) {
    warnings.push("serial_differs");
  }
  if (
    Number(next.slice(STATUS_START, STATUS_END)) <=
    Number(previous.slice(STATUS_START, STATUS_END))
  ) {
    warnings.push("status_not_higher");
  }

  return warnings;
}
