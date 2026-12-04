/**
 * Fungsi murni untuk antarmuka alokasi pembayaran (Finance Fase 4, Task 10).
 * Tidak ada keputusan uang di sini: sisa, selisih kurs, dan penolakan dihitung
 * server. Perbandingan angka hanya untuk memutuskan baris mana yang dikirim.
 */

export const SHOW_ROUTES = {
  salesInvoice: "salesInvoices.show",
  purchaseInvoice: "purchaseInvoices.show",
  paymentEntry: "paymentEntries.show",
};

const isBlank = (value) =>
  value === null ||
  value === undefined ||
  value === "" ||
  Number.isNaN(Number(value));

// Angka untuk dikirim: paling banyak 4 desimal, atau null bila kosong.
export function toRequestAmount(value) {
  return isBlank(value) ? null : Number(Number(value).toFixed(4));
}

/**
 * Mengubah satu baris alokasi. Baris dihapus hanya bila kedua jumlahnya kosong,
 * sehingga isian "0" yang sedang diketik tidak hilang.
 * @param {Array<object>} lines
 * @param {{id: string, code?: string, currency_code?: string}} document
 * @param {{amount?: unknown, payment_amount?: unknown}} patch
 * @returns {Array<object>}
 */
export function setAllocationLine(lines, document, patch) {
  const current = lines ?? [];
  const index = current.findIndex((line) => line.id === document.id);
  const base =
    index >= 0
      ? current[index]
      : {
          id: document.id,
          code: document.code,
          currency_code: document.currency_code,
          amount: null,
          payment_amount: null,
        };
  const next = { ...base, ...patch };
  if (isBlank(next.amount) && isBlank(next.payment_amount)) {
    return current.filter((line) => line.id !== document.id);
  }
  if (index < 0) return [...current, next];

  return current.map((line, position) => (position === index ? next : line));
}

// Baris yang punya jumlah, dalam bentuk yang diterima server.
export function requestLines(lines) {
  return (lines ?? [])
    .filter((line) => Number(line.amount) > 0)
    .map((line) => ({
      id: line.id,
      amount: toRequestAmount(line.amount),
      payment_amount: toRequestAmount(line.payment_amount),
    }));
}

/**
 * Memisahkan galat server `allocations.{indeks}.{field}` menjadi galat per
 * dokumen (indeks mengacu pada `ids` yang dikirim); selebihnya galat umum.
 * @param {Record<string, string>} errors
 * @param {string[]} ids
 * @returns {{rows: Record<string, string[]>, general: string[]}}
 */
export function splitAllocationErrors(errors, ids) {
  const rows = {};
  const general = [];
  Object.entries(errors ?? {}).forEach(([key, message]) => {
    const match = /^allocations\.(\d+)(\.|$)/.exec(key);
    const id = match ? ids[Number(match[1])] : undefined;
    if (id) {
      rows[id] = [...(rows[id] ?? []), message];
    } else {
      general.push(message);
    }
  });

  return { rows, general };
}

// Isian form Payment Entry menjadi muatan pratinjau.
export function previewPayload(data) {
  if (!["receive", "pay"].includes(data?.payment_type)) return null;
  const hasDocument = Boolean(data.paymentable?.id);

  return {
    payment_type: data.payment_type,
    party_type: data.party_type ?? null,
    partyable: data.partyable?.id ? { id: data.partyable.id } : null,
    paymentable: hasDocument ? { id: data.paymentable.id } : null,
    currency: data.currency?.code ? { code: data.currency.code } : null,
    date: data.date ?? null,
    exchange_rate: isBlank(data.exchange_rate) ? null : data.exchange_rate,
    paid_amount: toRequestAmount(data.paid_amount),
    allocations: hasDocument ? [] : requestLines(data.allocations),
  };
}

// "15000.00000000" -> "15000"; nilai lain dikembalikan apa adanya.
export function trimRate(rate) {
  if (isBlank(rate)) return "";
  const text = String(rate);

  return text.includes(".") ? text.replace(/\.?0+$/, "") : text;
}
