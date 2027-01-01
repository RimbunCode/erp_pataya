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
 */
export function shiftTermDates(data, date) {
  const next = { ...data, date };
  if (!data.date || !date || !data.payment_schedules?.length) return next;
  const days = Math.round(
    (calendarDay(date) - calendarDay(data.date)) / 86400000,
  );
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
