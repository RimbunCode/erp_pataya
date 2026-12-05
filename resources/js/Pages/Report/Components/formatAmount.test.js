import { describe, expect, it } from "vitest";

import { formatAmount } from "./formatAmount";

describe("formatAmount", () => {
  it("memakai pemisah dan jumlah desimal dari pola perusahaan", () => {
    expect(formatAmount("1234567.5000", "#.###,##")).toBe("1.234.567,50");
    expect(formatAmount("-1000.0000", "#,###.##")).toBe("-1,000.00");
    expect(formatAmount("2500000.0000", "#.###")).toBe("2.500.000");
  });

  it("tidak membuang angka desimal yang bukan nol", () => {
    expect(formatAmount("10.1234", "#.###,##")).toBe("10,1234");
    expect(formatAmount("10.5000", "#.###")).toBe("10.5");
  });

  it("tidak kehilangan presisi pada angka besar", () => {
    expect(formatAmount("1234567890123456.7891", "#,###.##")).toBe(
      "1,234,567,890,123,456.7891",
    );
  });

  it("mengembalikan string kosong untuk nilai kosong", () => {
    expect(formatAmount(null)).toBe("");
    expect(formatAmount("")).toBe("");
    expect(formatAmount("0.0000")).toBe("0.00");
  });
});
