import { describe, expect, it } from "vitest";
import { shiftTermDates } from "./shiftTermDates";

const day = (d) => new Date(2027, 0, d, 10);

describe("shiftTermDates", () => {
  it("menggeser jatuh tempo sebesar selisih hari dan membiarkan yang kosong", () => {
    const result = shiftTermDates(
      {
        date: day(1),
        payment_schedules: [
          { due_date: day(10), discount_date: day(5) },
          { due_date: null },
        ],
      },
      new Date(2027, 0, 4, 1),
    );

    expect(result.payment_schedules[0].due_date).toEqual(day(13));
    expect(result.payment_schedules[0].discount_date).toEqual(day(8));
    expect(result.payment_schedules[1].due_date).toBeNull();
  });

  it("hanya mengganti tanggal bila tanggal lama kosong", () => {
    const schedules = [{ due_date: day(10) }];
    const result = shiftTermDates({ payment_schedules: schedules }, day(4));

    expect(result.payment_schedules).toBe(schedules);
    expect(result.date).toEqual(day(4));
  });

  it("memakai tanggal acuan bila tanggal dokumen sempat dikosongkan", () => {
    const result = shiftTermDates(
      { date: null, payment_schedules: [{ due_date: day(10) }] },
      day(4),
      day(1),
    );

    expect(result.payment_schedules[0].due_date).toEqual(day(13));
  });
});
