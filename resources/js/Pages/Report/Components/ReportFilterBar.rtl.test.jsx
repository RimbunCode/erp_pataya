import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";

const routerGet = vi.fn();
vi.mock("@inertiajs/react", () => ({
  router: { get: (...args) => routerGet(...args) },
}));

import ReportFilterBar from "./ReportFilterBar";

const fields = [
  { key: "fiscal_period_id", label: "Periode", type: "select", options: [] },
  {
    key: "date_from",
    label: "Dari",
    type: "date",
    clears: ["fiscal_period_id"],
  },
  { key: "date_to", label: "Sampai", type: "date" },
];

describe("ReportFilterBar", () => {
  beforeEach(() => routerGet.mockReset());

  it("mengirim semua isian dan mengosongkan isian yang tidak berlaku lagi", () => {
    render(
      <ReportFilterBar
        fields={fields}
        values={{ fiscal_period_id: "p1", date_to: "2026-03-31" }}
      />,
    );

    fireEvent.change(screen.getByLabelText("Dari"), {
      target: { value: "2026-02-01" },
    });

    expect(routerGet.mock.calls[0][1]).toEqual({
      fiscal_period_id: "",
      date_from: "2026-02-01",
      date_to: "2026-03-31",
    });
  });

  it("isian tanpa `clears` mempertahankan nilai lain", () => {
    render(
      <ReportFilterBar fields={fields} values={{ fiscal_period_id: "p1" }} />,
    );

    fireEvent.change(screen.getByLabelText("Sampai"), {
      target: { value: "2026-03-31" },
    });

    expect(routerGet.mock.calls[0][1]).toEqual({
      fiscal_period_id: "p1",
      date_from: "",
      date_to: "2026-03-31",
    });
  });
});
