import { describe, expect, it } from "vitest";

import { replacementSerialWarnings } from "./replacementSerialWarnings";

describe("replacementSerialWarnings", () => {
  it("tanpa peringatan bila seri sama dan status naik", () => {
    expect(
      replacementSerialWarnings("04.01-26.00000012345", "04.00-26.00000012345"),
    ).toEqual([]);
    expect(
      replacementSerialWarnings("04010000012345678", "04000000012345678"),
    ).toEqual([]);
  });

  it("memperingatkan bila 13 digit terakhir berbeda", () => {
    expect(
      replacementSerialWarnings("04.01-26.00000099999", "04.00-26.00000012345"),
    ).toEqual(["serial_differs"]);
  });

  it("memperingatkan bila kode status tidak lebih besar", () => {
    expect(
      replacementSerialWarnings("04.00-26.00000012345", "04.00-26.00000012345"),
    ).toEqual(["status_not_higher"]);
    expect(
      replacementSerialWarnings("04.00-26.00000012345", "04.01-26.00000012345"),
    ).toEqual(["status_not_higher"]);
  });

  it("memberi dua peringatan bila keduanya berlaku", () => {
    expect(
      replacementSerialWarnings("04.00-26.00000099999", "04.01-26.00000012345"),
    ).toEqual(["serial_differs", "status_not_higher"]);
  });

  it("kode transaksi (digit 1-2) boleh berbeda tanpa peringatan", () => {
    expect(
      replacementSerialWarnings("01.01-26.00000012345", "04.00-26.00000012345"),
    ).toEqual([]);
  });

  it("tanpa peringatan bila salah satu bukan 17 digit atau kosong", () => {
    expect(replacementSerialWarnings("123", "04.00-26.00000012345")).toEqual(
      [],
    );
    expect(replacementSerialWarnings("04.01-26.00000012345", "999")).toEqual(
      [],
    );
    expect(replacementSerialWarnings("", "")).toEqual([]);
    expect(replacementSerialWarnings(undefined, null)).toEqual([]);
  });
});
