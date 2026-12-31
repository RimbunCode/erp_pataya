/**
 * Unit test untuk discountAllocation.js -- replikasi JS dari
 * App\Services\Finances\DocumentDiscountCalculator (PHP). Case sama persis
 * dengan tests/Unit/DocumentDiscountCalculatorTest.php supaya kedua sisi
 * (FE preview vs BE persisted) dibuktikan identik.
 *
 * Feature: dpp-discount-and-tax-compliance
 */

import { describe, it, expect } from "vitest";
import {
  allocateDiscount,
  BASIS_NET_TOTAL,
  BASIS_GRAND_TOTAL,
} from "./discountAllocation";

const fixtureLines = () => [
  { basic_amount: 10 * 100000, tax_rate: 11 },
  { basic_amount: 5 * 200000, tax_rate: 10 },
];

const sumBasic = (result) =>
  Math.round(result.reduce((a, l) => a + l.basic_amount, 0) * 100) / 100;
const sumTax = (result) =>
  Math.round(result.reduce((a, l) => a + l.tax_amount, 0) * 100) / 100;
const sumTotal = (result) =>
  Math.round(result.reduce((a, l) => a + l.amount, 0) * 100) / 100;

function assertInvariants(result) {
  const dpp = sumBasic(result);
  const tax = sumTax(result);
  const total = sumTotal(result);
  expect(total).toBeCloseTo(dpp + tax, 2);
  result.forEach((line) => {
    expect(line.amount).toBeCloseTo(line.basic_amount + line.tax_amount, 2);
  });
}

describe("allocateDiscount - Case A: no discount", () => {
  it("basis tetap penuh, tidak ada perubahan", () => {
    const result = allocateDiscount(fixtureLines(), null, 0, 0);
    expect(sumBasic(result)).toBeCloseTo(2000000, 2);
    expect(sumTax(result)).toBeCloseTo(210000, 2);
    expect(sumTotal(result)).toBeCloseTo(2210000, 2);
    assertInvariants(result);
  });
});

describe("allocateDiscount - tanpa diskon", () => {
  const lines = [{ basic_amount: 0.3333, tax_rate: 0 }];

  it.each([
    [null, 0],
    [BASIS_NET_TOTAL, 0],
  ])("nilai baris apa adanya (basis %s, diskon %s%%)", (basis, rate) => {
    const [line] = allocateDiscount(lines, basis, rate, 0);

    expect(line.basic_amount).toBe(0.3333);
    expect(line.amount).toBe(0.3333);
  });
});

describe("allocateDiscount - Case B: 10% on net_total", () => {
  it("DPP dan pajak turun sesuai proporsi", () => {
    const result = allocateDiscount(
      fixtureLines(),
      BASIS_NET_TOTAL,
      10,
      0,
      "discount_rate",
    );
    expect(sumBasic(result)).toBeCloseTo(1800000, 2);
    expect(sumTax(result)).toBeCloseTo(189000, 2);
    expect(sumTotal(result)).toBeCloseTo(1989000, 2);
    assertInvariants(result);
  });
});

describe("allocateDiscount - Case C: 10% on grand_total", () => {
  it("gross-down menghasilkan DPP/pajak sama dengan Case B", () => {
    const result = allocateDiscount(
      fixtureLines(),
      BASIS_GRAND_TOTAL,
      10,
      0,
      "discount_rate",
    );
    expect(sumBasic(result)).toBeCloseTo(1800000, 2);
    expect(sumTax(result)).toBeCloseTo(189000, 2);
    expect(sumTotal(result)).toBeCloseTo(1989000, 2);
    assertInvariants(result);
  });
});

describe("allocateDiscount - linearity Case B vs C", () => {
  it("Total sama untuk diskon persentase", () => {
    const b = allocateDiscount(
      fixtureLines(),
      BASIS_NET_TOTAL,
      10,
      0,
      "discount_rate",
    );
    const c = allocateDiscount(
      fixtureLines(),
      BASIS_GRAND_TOTAL,
      10,
      0,
      "discount_rate",
    );
    expect(sumTotal(b)).toBeCloseTo(sumTotal(c), 2);
  });
});

describe("allocateDiscount - Case D: fixed 200000 on net_total", () => {
  it("sama dengan Case B", () => {
    const result = allocateDiscount(
      fixtureLines(),
      BASIS_NET_TOTAL,
      0,
      200000,
      "discount_amount",
    );
    expect(sumBasic(result)).toBeCloseTo(1800000, 2);
    expect(sumTax(result)).toBeCloseTo(189000, 2);
    expect(sumTotal(result)).toBeCloseTo(1989000, 2);
  });
});

describe("allocateDiscount - Case E: fixed 221000 on grand_total", () => {
  it("sama dengan Case B/C", () => {
    const result = allocateDiscount(
      fixtureLines(),
      BASIS_GRAND_TOTAL,
      0,
      221000,
      "discount_amount",
    );
    expect(sumBasic(result)).toBeCloseTo(1800000, 2);
    expect(sumTax(result)).toBeCloseTo(189000, 2);
    expect(sumTotal(result)).toBeCloseTo(1989000, 2);
  });
});

describe("allocateDiscount - Case F: 100% discount on net_total", () => {
  it("DPP dan pajak jadi 0, tanpa nilai negatif", () => {
    const result = allocateDiscount(
      fixtureLines(),
      BASIS_NET_TOTAL,
      100,
      0,
      "discount_rate",
    );
    expect(sumBasic(result)).toBeCloseTo(0, 2);
    expect(sumTax(result)).toBeCloseTo(0, 2);
    expect(sumTotal(result)).toBeCloseTo(0, 2);
    result.forEach((line) => {
      expect(line.basic_amount).toBeGreaterThanOrEqual(0);
      expect(line.tax_amount).toBeGreaterThanOrEqual(0);
    });
  });
});

describe("allocateDiscount - discount exceeding basis", () => {
  it("diskon di-clamp ke basis, tidak menghasilkan basis negatif", () => {
    const result = allocateDiscount(
      fixtureLines(),
      BASIS_NET_TOTAL,
      0,
      5000000,
      "discount_amount",
    );
    expect(sumBasic(result)).toBeCloseTo(0, 2);
    result.forEach((line) => {
      expect(line.basic_amount).toBeGreaterThanOrEqual(0);
    });
  });
});

describe("allocateDiscount - rounding residual on uneven split", () => {
  it("33% pada 3 baris tetap menjaga invarian", () => {
    const lines = [
      { basic_amount: 100000, tax_rate: 11 },
      { basic_amount: 100000, tax_rate: 11 },
      { basic_amount: 100000, tax_rate: 11 },
    ];
    const result = allocateDiscount(
      lines,
      BASIS_NET_TOTAL,
      33,
      0,
      "discount_rate",
    );
    expect(sumBasic(result)).toBeCloseTo(201000, 2);
    assertInvariants(result);
  });
});

describe("allocateDiscount - zero basic_amount lines", () => {
  it("tidak divide-by-zero", () => {
    const lines = [
      { basic_amount: 0, tax_rate: 11 },
      { basic_amount: 0, tax_rate: 11 },
    ];
    const result = allocateDiscount(
      lines,
      BASIS_NET_TOTAL,
      10,
      0,
      "discount_rate",
    );
    expect(sumBasic(result)).toBeCloseTo(0, 2);
    expect(sumTax(result)).toBeCloseTo(0, 2);
  });
});

describe("allocateDiscount - discount_on null", () => {
  it("lines dikembalikan tanpa perubahan", () => {
    const result = allocateDiscount(
      fixtureLines(),
      null,
      10,
      500000,
      "discount_rate",
    );
    expect(sumBasic(result)).toBeCloseTo(2000000, 2);
    expect(sumTax(result)).toBeCloseTo(210000, 2);
  });
});

// Pajak majemuk per item (spek finance-multi-tax-per-item): kasus sama dengan
// tests/Unit/DocumentDiscountCalculatorMultiTaxTest.php agar FE dan BE identik.
describe("allocateDiscount -- pajak majemuk per baris (`taxes`)", () => {
  const taxesLine = (basic, ...taxes) => ({
    basic_amount: basic,
    tax_rate: 0,
    taxes,
  });

  it("satu elemen `taxes` identik dengan bentuk satu pajak lama (semua basis diskon)", () => {
    [null, BASIS_NET_TOTAL, BASIS_GRAND_TOTAL].forEach((basis) => {
      const legacy = allocateDiscount(
        [
          { basic_amount: 1_000_000, tax_rate: 12, dpp_factor: 11 / 12 },
          { basic_amount: 500_000, tax_rate: 12, dpp_factor: 11 / 12 },
        ],
        basis,
        0,
        150_000,
        "discount_amount",
      );
      const listed = allocateDiscount(
        [
          taxesLine(1_000_000, { rate: 12, dpp_factor: 11 / 12 }),
          taxesLine(500_000, { rate: 12, dpp_factor: 11 / 12 }),
        ],
        basis,
        0,
        150_000,
        "discount_amount",
      );

      expect(listed).toEqual(legacy);
    });
  });

  it("pajak awal baris = jumlah pajak penambah; pajak potong tidak ikut", () => {
    const [result] = allocateDiscount(
      [
        taxesLine(
          1_000_000,
          { rate: 12, dpp_factor: 11 / 12, additive: true },
          { rate: 10, dpp_factor: 1, additive: true },
          { rate: 2, dpp_factor: 1, additive: false },
        ),
      ],
      null,
      0,
      0,
    );

    // 1.000.000 x 11/12 x 12% = 110.000; 1.000.000 x 10% = 100.000; PPh tidak menambah.
    expect(result.tax_amount).toBeCloseTo(210_000, 2);
    expect(result.amount).toBeCloseTo(1_210_000, 2);
  });

  it("diskon net_total tidak bergantung pada jumlah pajak", () => {
    const one = allocateDiscount(
      [
        taxesLine(1_000_000, { rate: 12, dpp_factor: 1 }),
        taxesLine(500_000, { rate: 12, dpp_factor: 1 }),
      ],
      BASIS_NET_TOTAL,
      0,
      150_000,
      "discount_amount",
    );
    const many = allocateDiscount(
      [
        taxesLine(
          1_000_000,
          { rate: 12, dpp_factor: 1 },
          { rate: 10, dpp_factor: 1 },
          { rate: 2, dpp_factor: 1, additive: false },
        ),
        taxesLine(500_000, { rate: 12, dpp_factor: 1 }),
      ],
      BASIS_NET_TOTAL,
      0,
      150_000,
      "discount_amount",
    );

    expect(many.map((r) => r.basic_amount)).toEqual(
      one.map((r) => r.basic_amount),
    );
  });

  it("reduksi grand_total memakai jumlah tarif penambah (PPh potong tidak ikut)", () => {
    const [result] = allocateDiscount(
      [
        taxesLine(
          1_000_000,
          { rate: 10, dpp_factor: 1 },
          { rate: 5, dpp_factor: 1 },
          { rate: 2, dpp_factor: 1, additive: false },
        ),
      ],
      BASIS_GRAND_TOTAL,
      0,
      115_000,
      "discount_amount",
      1,
    );

    // Gross = 1.000.000 x 1,15; diskon 115.000 seluruhnya pada baris itu; reduksi = 115.000 / 1,15.
    expect(result.basic_amount).toBeCloseTo(900_000, 2);
    expect(result.tax_amount).toBeCloseTo(135_000, 2);
  });

  it("PPN 12% DPP 11/12 + PPh 23 2% potong pada satu baris jasa, diskon grand_total", () => {
    const [result] = allocateDiscount(
      [
        taxesLine(
          1_000_000,
          { rate: 12, dpp_factor: 11 / 12, additive: true },
          { rate: 2, dpp_factor: 1, additive: false },
        ),
      ],
      BASIS_GRAND_TOTAL,
      0,
      111_000,
      "discount_amount",
    );

    // Basis = 1.000.000 + 110.000; reduksi = 111.000 / 1,11 (tarif efektif 12% x 11/12) = 100.000 -> net 900.000; pajak 900.000 x 11/12 x 12%.
    expect(result.basic_amount).toBeCloseTo(900_000, 2);
    expect(result.tax_amount).toBeCloseTo(99_000, 2);
  });

  it("diskon persen pada DPP Nilai Lain: basis net dan grand menghasilkan Total yang sama, dan 100% menjadi 0", () => {
    const lines = [
      { basic_amount: 100_000, tax_rate: 12, dpp_factor: 11 / 12 },
      { basic_amount: 33_333, tax_rate: 11 },
    ];
    const total = (basis, rate) =>
      allocateDiscount(lines, basis, rate, 0).reduce(
        (sum, line) => sum + line.amount,
        0,
      );

    [10, 33.33, 100].forEach((rate) =>
      expect(total(BASIS_GRAND_TOTAL, rate)).toBeCloseTo(
        total(BASIS_NET_TOTAL, rate),
        2,
      ),
    );
    expect(total(BASIS_GRAND_TOTAL, 100)).toBe(0);
  });
});
