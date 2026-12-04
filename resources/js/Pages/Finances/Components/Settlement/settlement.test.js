import { describe, expect, it } from "vitest";

import {
  previewPayload,
  requestLines,
  setAllocationLine,
  splitAllocationErrors,
  toRequestAmount,
  trimRate,
} from "./settlement";

const invoice = { id: "inv-1", code: "SI-1", currency_code: "IDR" };

describe("toRequestAmount", () => {
  it("membulatkan ke 4 desimal dan mengosongkan isian kosong", () => {
    expect(toRequestAmount(100.1 + 200.2)).toBe(300.3);
    expect(toRequestAmount("")).toBeNull();
    expect(toRequestAmount(undefined)).toBeNull();
    expect(toRequestAmount(Number.NaN)).toBeNull();
  });
});

describe("setAllocationLine", () => {
  it("menambah, mengubah, dan menghapus baris", () => {
    const added = setAllocationLine([], invoice, { amount: 100 });
    expect(added).toEqual([{ ...invoice, amount: 100, payment_amount: null }]);

    const changed = setAllocationLine(added, invoice, { amount: 40 });
    expect(changed[0].amount).toBe(40);

    expect(setAllocationLine(changed, invoice, { amount: undefined })).toEqual(
      [],
    );
  });

  it("mempertahankan isian nol yang sedang diketik", () => {
    expect(setAllocationLine([], invoice, { amount: 0 })).toHaveLength(1);
  });
});

describe("requestLines", () => {
  it("hanya mengirim baris berjumlah lebih dari nol", () => {
    expect(
      requestLines([
        { id: "a", amount: 10, code: "A" },
        { id: "b", amount: 0 },
        { id: "c", amount: null, payment_amount: 5 },
      ]),
    ).toEqual([{ id: "a", amount: 10, payment_amount: null }]);
  });
});

describe("splitAllocationErrors", () => {
  it("memetakan galat baris ke id dokumen dan sisanya ke galat umum", () => {
    expect(
      splitAllocationErrors(
        {
          "allocations.1.amount": "terlalu besar",
          "allocations.9.amount": "tanpa baris",
          paid_amount: "kurang",
        },
        ["a", "b"],
      ),
    ).toEqual({
      rows: { b: ["terlalu besar"] },
      general: ["tanpa baris", "kurang"],
    });
  });
});

describe("previewPayload", () => {
  it("mengabaikan transfer internal", () => {
    expect(previewPayload({ payment_type: "internal_transfer" })).toBeNull();
    expect(previewPayload({})).toBeNull();
  });

  it("tidak mengirim baris alokasi bila ada dokumen yang dibayar", () => {
    const payload = previewPayload({
      payment_type: "receive",
      paymentable: { id: "inv-1", code: "SI-1" },
      allocations: [{ id: "inv-2", amount: 5 }],
      paid_amount: 5,
    });

    expect(payload.paymentable).toEqual({ id: "inv-1" });
    expect(payload.allocations).toEqual([]);
  });
});

describe("trimRate", () => {
  it("membuang nol di belakang koma saja", () => {
    expect(trimRate("15000.00000000")).toBe("15000");
    expect(trimRate("0.00006700")).toBe("0.000067");
    expect(trimRate(15000)).toBe("15000");
    expect(trimRate(null)).toBe("");
  });
});
