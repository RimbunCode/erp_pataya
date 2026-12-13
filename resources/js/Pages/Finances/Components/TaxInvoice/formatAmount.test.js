import { describe, expect, it } from "vitest";

import { formatAmount } from "./formatAmount";

describe("formatAmount (Faktur Pajak)", () => {
  it("mengikuti pola angka perusahaan, bukan locale browser", () => {
    expect(formatAmount(10000, "#.###,##")).toBe("10.000,00");
    expect(formatAmount("1500000.5", "#,###.##")).toBe("1,500,000.50");
  });

  it("nilai kosong dihitung nol dan nilai bukan angka dikembalikan apa adanya", () => {
    expect(formatAmount(null, "#.###,##")).toBe("0,00");
    expect(formatAmount("abc", "#.###,##")).toBe("abc");
  });
});
