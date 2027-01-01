import { useState } from "react";
import { describe, expect, it } from "vitest";
import { act, renderHook } from "@testing-library/react";
import { useShiftTermDates } from "./shiftTermDates";

const day = (d) => new Date(2027, 0, d, 10);

describe("useShiftTermDates", () => {
  it("menggeser termin dari tanggal terakhir yang terisi sesudah tanggal dikosongkan", () => {
    const { result } = renderHook(() => {
      const [data, setData] = useState({
        date: day(1),
        payment_schedules: [{ due_date: day(10) }],
      });
      return { data, changeDate: useShiftTermDates(setData, data.date) };
    });

    act(() => result.current.changeDate(null));
    expect(result.current.data.date).toBeNull();
    expect(result.current.data.payment_schedules[0].due_date).toEqual(day(10));

    act(() => result.current.changeDate(day(4)));
    expect(result.current.data.payment_schedules[0].due_date).toEqual(day(13));
  });
});
