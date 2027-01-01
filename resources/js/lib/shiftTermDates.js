import { useRef } from "react";

// Selisih hari kalender, bukan selisih jam.
const calendarDay = (value) => {
  const date = new Date(value);
  return Date.UTC(date.getFullYear(), date.getMonth(), date.getDate());
};

/**
 * Ganti tanggal dokumen dan geser semua jatuh tempo termin sebesar selisih harinya (GAPB-11). Jatuh tempo yang kosong
 * tetap kosong.
 * @param {{date?: unknown, payment_schedules?: Array<object>}} data
 * @param {Date|string|null|undefined} date tanggal dokumen baru
 * @param {unknown} [from] tanggal acuan geser; bawaan tanggal dokumen sekarang
 */
export function shiftTermDates(data, date, from = data.date) {
  const next = { ...data, date };
  if (!from || !date || !data.payment_schedules?.length) return next;
  const days = Math.round((calendarDay(date) - calendarDay(from)) / 86400000);
  if (!days) return next;

  const shift = (value) => {
    if (!value) return value;
    const shifted = new Date(value);
    shifted.setDate(shifted.getDate() + days);
    return shifted;
  };
  next.payment_schedules = data.payment_schedules.map((row) => ({
    ...row,
    due_date: shift(row.due_date),
    discount_date: shift(row.discount_date),
  }));
  return next;
}

/**
 * Pengubah tanggal dokumen untuk form. Tanggal yang dikosongkan lalu diisi lagi tetap menggeser termin dari tanggal
 * terakhir yang terisi.
 * @param {(updater: (data: object) => object) => void} setData
 * @param {unknown} date tanggal dokumen saat ini
 * @returns {(date: Date|null) => void}
 */
export function useShiftTermDates(setData, date) {
  const lastDateRef = useRef(date);
  if (date) lastDateRef.current = date;

  return (value) => {
    const from = lastDateRef.current;
    setData((prev) => shiftTermDates(prev, value, from));
  };
}
