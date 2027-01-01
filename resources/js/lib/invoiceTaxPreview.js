/**
 * Pratinjau pajak baris invoice di form Sales/Purchase Invoice (pajak majemuk per item, spek
 * finance-multi-tax-per-item, Requirement 10.2). Angka yang disimpan dihitung `TaxEngine` di server; ini hanya
 * pratinjau sebelum simpan, memakai rumus yang sama dengan `DocumentDiscountCalculator::allocate` (lihat
 * `discountAllocation.js`) dan `InvoiceItemTaxCalculator` (agregat item).
 */
import { BASIS_GRAND_TOTAL, allocateDiscount } from "./discountAllocation";
import { dppSourceOf } from "./taxRules";

// Setengah ke atas menjauhi nol, sama dengan `TaxEngine`; 1e-6 menutup sisa pecahan biner (mis. 5,4999999 = 5,5).
const roundTo = (value, digits) =>
  (Math.sign(value) * Math.round(Math.abs(value) * 10 ** digits + 1e-6)) /
  10 ** digits;
const round2 = (value) => roundTo(value, 2);

/** Sama dengan `DocumentTaxSnapshot::DEFAULT_MINOR_UNIT` (dokumen tanpa mata uang). */
const DEFAULT_MINOR_UNIT = 2;

/**
 * Membulatkan nominal ke satuan terkecil mata uang seperti di server; tanpa `minorUnit` ke 2 desimal.
 * @param {number} value
 * @param {number|null} [minorUnit]
 */
export const roundAmount = (value, minorUnit) =>
  roundTo(value, minorUnit ?? DEFAULT_MINOR_UNIT);

/**
 * Pajak satu baris. Versi `per_document` dibulatkan server sekali untuk seluruh dokumen, jadi di sini tidak dibulatkan.
 * @param net
 * @param rule
 * @param rate
 * @param minorUnit jumlah desimal mata uang dokumen
 */
const lineTax = (net, rule, rate, minorUnit) => {
  const tax = (roundTo(net, minorUnit) * rule.dppFactor * rate) / 100;
  return rule.roundsPerDocument ? tax : roundTo(tax, minorUnit);
};

/**
 * Nominal diskon dokumen. Diskon persen dibulatkan dulu lalu dibagi ke baris, sama dengan
 * `DocumentDiscountCalculator::syncDiscount` di server.
 * @param lines
 * @param discount
 */
const documentDiscount = (lines, discount) => {
  if ((discount?.latestKey ?? "discount_rate") === "discount_amount") {
    return discount?.amount ?? 0;
  }
  const column = discount?.on === BASIS_GRAND_TOTAL ? "amount" : "basic_amount";
  const basis = allocateDiscount(lines, null, 0, 0).reduce(
    (sum, line) => sum + line[column],
    0,
  );
  return round2((basis * (discount?.rate ?? 0)) / 100);
};

/**
 * Baris masukan `allocateDiscount`. Baris dengan 0 atau 1 pajak memakai bentuk satu pajak lama persis (hasil
 * identik dengan sebelum pajak majemuk); baris dengan 2 pajak atau lebih membawa `taxes`.
 * @param {number} basicAmount nilai kotor baris (jumlah x harga)
 * @param {ReturnType<import("./taxRules").rulesOf>} entries
 * @returns {object}
 */
export function allocationLine(basicAmount, entries) {
  const rateOf = (entry) => entry.rule?.rate ?? entry.tax?.rate ?? 0;

  if (entries.length <= 1) {
    const entry = entries[0];

    return {
      basic_amount: basicAmount,
      tax_rate: entry ? rateOf(entry) : 0,
      dpp_factor: entry?.rule?.dppFactor ?? 1,
      additive: entry?.rule?.additive ?? true,
    };
  }

  return {
    basic_amount: basicAmount,
    tax_rate: 0,
    taxes: entries.map((entry) => ({
      rate: rateOf(entry),
      dpp_factor: entry.rule?.dppFactor ?? 1,
      additive: entry.rule?.additive ?? true,
    })),
  };
}

/**
 * Isian diskon yang menentukan, sama dengan server: `discount_type` dokumen; bila kosong, persen bila terisi.
 * @param {{discount_type?: string|null, discount_rate?: number}} data
 * @returns {"discount_rate"|"discount_amount"}
 */
export function discountKeyOf(data) {
  if (data?.discount_type === "percentage") return "discount_rate";
  if (data?.discount_type === "amount") return "discount_amount";
  return data?.discount_rate > 0 ? "discount_rate" : "discount_amount";
}

/**
 * @param data
 * @returns {"percentage"|"amount"}
 */
export function discountTypeOf(data) {
  return discountKeyOf(data) === "discount_rate" ? "percentage" : "amount";
}

/**
 * Jenis diskon faktur yang disalin dari pesanan atau faktur sumber: persen sumber, supaya nominal sumber terbagi
 * proporsional.
 * @param source
 */
export function copiedDiscountType(source) {
  return source?.discount_on
    ? discountTypeOf({ discount_rate: source.discount_rate })
    : undefined;
}

/**
 * Pratinjau SEMUA baris setelah alokasi diskon dokumen (satu kali alokasi). `tax_amount` dibulatkan per pajak per baris
 * seperti `TaxEngine`; `allocated_tax_amount` adalah pajak versi alokasi diskon, dasar diskon `grand_total`.
 * @param {object} params
 * @param {number[]} params.grossAmounts nilai kotor semua baris tabel
 * @param {Array<ReturnType<import("./taxRules").rulesOf>>} params.entriesList pajak berversi tiap baris
 * @param {{on?: string|null, rate?: number, amount?: number, latestKey?: string}} params.discount diskon dokumen
 * @param {number|null} [params.minorUnit] jumlah desimal mata uang dokumen (`currencies.minor_unit`)
 * @returns {Array<{discount_amount: number, dpp_amount: number, tax_amount: number, allocated_tax_amount: number, withholding_amount: number, net_amount: number, tax_lines: Array<{id: string, name: string, rate: number, additive: boolean, tax_amount: number}>}>}
 */
export function previewInvoiceLines({
  grossAmounts,
  entriesList,
  discount,
  minorUnit,
}) {
  const digits = minorUnit ?? DEFAULT_MINOR_UNIT;
  const lines = grossAmounts.map((gross, i) =>
    allocationLine(gross, entriesList[i] ?? []),
  );
  const allocated = allocateDiscount(
    lines,
    discount?.on,
    0,
    discount?.on ? documentDiscount(lines, discount) : 0,
    "discount_amount",
  );

  return lines.map((line, index) => {
    const result = allocated[index];
    const discountAmount = round2(
      (grossAmounts[index] ?? 0) - (result?.basic_amount ?? 0),
    );
    const net = (grossAmounts[index] ?? 0) - discountAmount;
    const entries = entriesList[index] ?? [];

    const taxLines = entries.map((entry, i) => {
      const additive = entry.rule?.additive ?? true;
      const rate = line.taxes?.[i]?.rate ?? line.tax_rate ?? 0;

      return {
        id: entry.taxId,
        name: entry.tax?.name,
        rate,
        additive,
        tax_amount: entry.rule ? lineTax(net, entry.rule, rate, digits) : 0,
      };
    });
    const sumTax = (additive) =>
      taxLines
        .filter((taxLine) => taxLine.additive === additive)
        .reduce((sum, taxLine) => sum + taxLine.tax_amount, 0);
    const allocatedTax = result?.tax_amount ?? 0;
    const dppSource = dppSourceOf(entries);

    return {
      discount_amount: discountAmount,
      dpp_amount: dppSource
        ? roundTo(roundTo(net, digits) * dppSource.rule.dppFactor, digits)
        : 0,
      tax_amount: entries.every((entry) => entry.rule)
        ? sumTax(true)
        : allocatedTax,
      allocated_tax_amount: allocatedTax,
      withholding_amount: sumTax(false),
      net_amount: net,
      tax_lines: taxLines,
    };
  });
}

/**
 * Pratinjau satu baris (indeks `index`) setelah alokasi diskon dokumen; lihat `previewInvoiceLines`.
 * @param {object} params
 * @param {number[]} params.grossAmounts
 * @param {Array<ReturnType<import("./taxRules").rulesOf>>} params.entriesList
 * @param {number} params.index
 * @param {object} params.discount
 * @param {number|null} [params.minorUnit]
 * @returns {ReturnType<typeof previewInvoiceLines>[number]}
 */
export function previewInvoiceLine({
  grossAmounts,
  entriesList,
  index,
  discount,
  minorUnit,
}) {
  const previews = previewInvoiceLines({
    grossAmounts,
    entriesList,
    discount,
    minorUnit,
  });

  return previews[index] ?? previews[0];
}

/**
 * Ringkasan per pajak dari `tax_lines` seluruh baris (nama, tarif, jumlah).
 * @param {Array<{tax_lines?: Array<{id: string, name: string, rate: number, additive: boolean, tax_amount: number}>}>} items
 * @returns {Array<{id: string, name: string, rate: number, additive: boolean, tax_amount: number}>}
 */
export function summarizeTaxLines(items) {
  const byTax = new Map();
  (items ?? []).forEach((item) => {
    (item?.tax_lines ?? []).forEach((line) => {
      const key = `${line.id}|${line.rate}|${line.additive}`;
      const current = byTax.get(key);
      byTax.set(
        key,
        current
          ? { ...current, tax_amount: current.tax_amount + line.tax_amount }
          : { ...line },
      );
    });
  });

  return [...byTax.values()];
}
