import { describe, expect, it } from "vitest";
import { parsePastedNumber } from "./parsePastedNumber";

describe("parsePastedNumber (W5A-1)", () => {
  it.each([
    ["150000.50", ",", "150000.50"],
    ["1,234.56", ",", "1234.56"],
    ["1500000.75", ",", "1500000.75"],
    ["1.234,56", ".", "1234.56"],
    ["1500000,75", ".", "1500000.75"],
    ["Rp 1.500.000", ".", "1500000"],
    ["Rp. 1.500", ",", "1500"],
    ["$1,234", ".", "1234"],
    ["1.234", ",", "1234"],
    ["1.234", ".", "1.234"],
    ["0.125", ",", "0.125"],
    ["-500", ".", "-500"],
    ["100 IDR", ".", "100"],
  ])("%s (desimal pengguna %s) -> %s", (text, decimalSeparator, expected) => {
    expect(parsePastedNumber(text, { decimalSeparator })).toBe(expected);
  });

  it.each(["1e5", "abc", "1.2.3,4,5", "12-3", ""])("menolak %j", (text) => {
    expect(parsePastedNumber(text)).toBeNull();
  });
});
