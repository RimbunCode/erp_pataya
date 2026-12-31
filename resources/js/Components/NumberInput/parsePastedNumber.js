/**
 * Membaca angka tempelan yang formatnya bisa berbeda dari bahasa pengguna (W5A-1).
 * Dua jenis pemisah: yang terakhir desimal. Satu jenis berulang: pemisah ribuan. Satu pemisah tunggal yang diikuti tepat
 * tiga digit (mis. `1.234`) memang ambigu, jadi mengikuti format pengguna; selain itu dianggap desimal.
 * @param {string} text teks tempelan
 * @param {object} options
 * @param {string} options.decimalSeparator pemisah desimal pengguna
 * @returns {string|null} angka dengan desimal `.` (boleh diawali `-`), atau null bila tidak terbaca
 */
export function parsePastedNumber(text, { decimalSeparator = "." } = {}) {
  // Simbol mata uang di depan/belakang dibuang ("Rp 1.500.000", "$5", "100 IDR"); huruf di tengah ("1e5") ditolak.
  const trimmed = String(text ?? "")
    .replace(/[\s'\u00a0]/g, "")
    .replace(/^(-?)(?:\p{L}+\.?|\p{Sc})/u, "$1")
    .replace(/(?<=\d)(\p{L}+|\p{Sc})$/u, "");
  const match = /^(-?)(\d[\d.,]*|[.,]\d+)$/.exec(trimmed);
  if (!match) return null;
  const [, sign, body] = match;
  const separators = body.match(/[.,]/g) ?? [];
  if (separators.length === 0) return sign + body;

  const last = separators.at(-1);
  const lastIndex = body.lastIndexOf(last);
  const head = body.slice(0, lastIndex);
  const tail = body.slice(lastIndex + 1);
  const mixed = new Set(separators).size > 1;
  let isDecimal;
  if (mixed) {
    // Pemisah desimal hanya boleh sekali.
    if (head.includes(last)) return null;
    isDecimal = true;
  } else if (separators.length > 1) {
    isDecimal = false;
  } else {
    const ambiguous = tail.length === 3 && /^[1-9]\d{0,2}$/.test(head);
    isDecimal = !ambiguous || last === decimalSeparator;
  }

  const digits = (part) => part.replace(/[.,]/g, "");
  return isDecimal
    ? `${sign}${digits(head) || "0"}.${tail}`
    : `${sign}${digits(body)}`;
}
