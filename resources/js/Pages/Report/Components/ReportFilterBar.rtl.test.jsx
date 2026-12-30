import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";

const routerGet = vi.fn();
vi.mock("@inertiajs/react", () => ({
  router: { get: (...args) => routerGet(...args) },
  usePage: () => ({ props: { lang: "en" } }),
}));
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

import { TooltipProvider } from "@/Components/ui/tooltip";

import Bar from "./ReportFilterBar";

const ReportFilterBar = (props) => (
  <TooltipProvider>
    <Bar {...props} />
  </TooltipProvider>
);

// DatetimePicker: mengetik lalu Enter.
function typeDate(label, value) {
  const input = screen.getByLabelText(label);
  fireEvent.change(input, { target: { value } });
  fireEvent.keyDown(input, { key: "Enter" });
}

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

    typeDate("Dari", "2026-02-01");

    expect(routerGet.mock.calls[0][1]).toEqual({
      fiscal_period_id: "",
      date_from: "2026-02-01",
      date_to: "2026-03-31",
    });
  });

  const rangeFields = [
    {
      key: "date_from",
      label: "Dari",
      type: "date",
      default: "2026-01-01",
      keeps: ["date_to"],
    },
    {
      key: "date_to",
      label: "Sampai",
      type: "date",
      default: "2026-02-05",
      keeps: ["date_from"],
    },
    { key: "compare_from", label: "Pembanding", type: "date" },
  ];

  it("isian tanggal yang kosong menampilkan nilai bawaan yang dipakai", () => {
    render(<ReportFilterBar fields={rangeFields} values={{}} />);

    expect(screen.getByLabelText("Dari")).toHaveValue("January 1st, 2026");
    expect(screen.getByLabelText("Sampai")).toHaveValue("February 5th, 2026");
    expect(screen.getByLabelText("Pembanding")).toHaveValue("");
  });

  it("nilai bawaan tidak ikut dikirim saat isian lain diubah, supaya tidak tersimpan", () => {
    render(<ReportFilterBar fields={rangeFields} values={{}} />);

    typeDate("Pembanding", "2025-01-01");

    expect(routerGet.mock.calls[0][1]).toEqual({
      date_from: "",
      date_to: "",
      compare_from: "2025-01-01",
    });
  });

  it("mengubah satu tanggal rentang bawaan membawa tanggal pasangannya seperti yang terlihat", () => {
    render(<ReportFilterBar fields={rangeFields} values={{}} />);

    typeDate("Dari", "2026-02-01");

    expect(routerGet.mock.calls[0][1]).toEqual({
      date_from: "2026-02-01",
      date_to: "2026-02-05",
      compare_from: "",
    });
  });

  it("tanggal yang sudah dipilih pengguna tidak ditimpa nilai bawaan", () => {
    render(
      <ReportFilterBar
        fields={rangeFields}
        values={{ date_to: "2026-03-31" }}
      />,
    );

    typeDate("Dari", "2026-02-01");

    expect(routerGet.mock.calls[0][1].date_to).toBe("2026-03-31");
  });

  it("isian bulan (masa pajak) memakai pemilih bulan, menampilkan nilai bawaan, dan mengirim YYYY-MM", () => {
    const monthFields = [
      { key: "month", label: "Masa pajak", type: "month", default: "2026-12" },
    ];
    render(<ReportFilterBar fields={monthFields} values={{}} />);

    const trigger = screen.getByLabelText("Masa pajak");
    expect(trigger).toHaveTextContent("December 2026");

    fireEvent.click(trigger);
    expect(routerGet).not.toHaveBeenCalled();
    // Daftar tahun berpusat pada tahun terpilih (2021-2030), jadi 2026 ada di urutan ke-6.
    fireEvent.click(screen.getAllByRole("button", { name: "Nov" })[5]);

    expect(routerGet.mock.calls[0][1]).toEqual({ month: "2026-11" });
  });

  it("isian tanpa `clears` mempertahankan nilai lain", () => {
    render(
      <ReportFilterBar fields={fields} values={{ fiscal_period_id: "p1" }} />,
    );

    typeDate("Sampai", "2026-03-31");

    expect(routerGet.mock.calls[0][1]).toEqual({
      fiscal_period_id: "p1",
      date_from: "",
      date_to: "2026-03-31",
    });
  });
});
