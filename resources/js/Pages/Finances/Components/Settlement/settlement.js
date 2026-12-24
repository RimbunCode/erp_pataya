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

const DECIMAL = /^(-?)(\d*)(?:\.(\d*))?$/;

/**
 * Jumlah uang untuk disimpan dan dikirim: string desimal paling banyak 4 angka
 * di belakang koma (dibulatkan half-up), atau null bila kosong. String diolah
 * sebagai angka bulat berskala sehingga tidak ada digit yang hilang lewat float.
 * @param {unknown} value
 * @returns {string|null}
 */
export function toRequestAmount(value) {
  if (isBlank(value)) return null;
  const text =
    typeof value === "number" ? value.toFixed(4) : String(value).trim();
  const match = DECIMAL.exec(text);
  if (!match || !/\d/.test(text)) return null;
  const [, sign, integer, fraction = ""] = match;
  const digits = `${fraction}00000`;
  let scaled = BigInt(`${integer || "0"}${digits.slice(0, 4)}`);
  if (digits[4] >= "5") scaled += BigInt(1);
  const padded = scaled.toString().padStart(5, "0");
  const decimals = padded.slice(-4).replace(/0+$/, "");
  const prefix = scaled === BigInt(0) ? "" : sign;

  return `${prefix}${padded.slice(0, -4)}${decimals ? `.${decimals}` : ""}`;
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
  return (
    (lines ?? [])
      .map((line) => ({
        id: line.id,
        amount: toRequestAmount(line.amount),
        payment_amount: toRequestAmount(line.payment_amount),
      }))
      // Minus ikut dikirim agar server menolaknya dengan pesan, bukan hilang diam-diam (T-ALLOC-4).
      .filter((line) => line.amount !== null && Number(line.amount) !== 0)
  );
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
