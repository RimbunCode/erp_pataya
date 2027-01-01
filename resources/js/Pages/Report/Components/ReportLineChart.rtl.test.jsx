import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

const captured = { xAxisProps: null, tooltipProps: null };

vi.mock("recharts", () => ({
  ResponsiveContainer: ({ children }) => <div>{children}</div>,
  LineChart: ({ children }) => <div>{children}</div>,
  CartesianGrid: () => null,
  XAxis: (props) => {
    captured.xAxisProps = props;
    return null;
  },
  YAxis: () => null,
  Tooltip: (props) => {
    captured.tooltipProps = props;
    return null;
  },
  Line: () => null,
}));

const mockLocale = vi.fn(() => "id");
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key) => key,
    currentLocale: mockLocale,
  }),
}));

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: { preferences: { default_number_format: "#.###,##" } },
  }),
}));

import ReportLineChart from "./ReportLineChart";

describe("ReportLineChart", () => {
  it("memformat sumbu X secara pendek dan tooltip secara panjang sesuai bahasa aktif", () => {
    mockLocale.mockReturnValue("id");
    render(
      <ReportLineChart
        title="Tren Penjualan"
        valueLabel="Total"
        series={[
          { date: "2026-12-25", value: 1000 },
          { date: "2026-12-26", value: 2000 },
        ]}
      />,
    );

    expect(screen.getByText("Tren Penjualan")).toBeInTheDocument();
    expect(captured.xAxisProps.tickFormatter("2026-12-25")).toBe("25 Des");
    expect(captured.tooltipProps.labelFormatter("2026-12-25")).toBe(
      "25 Des 2026",
    );
  });

  it("menyertakan tahun pendek di sumbu X bila seri melintasi lebih dari satu tahun", () => {
    mockLocale.mockReturnValue("en");
    render(
      <ReportLineChart
        title="Sales Trend"
        valueLabel="Total"
        series={[
          { date: "2025-12-31", value: 1000 },
          { date: "2026-01-01", value: 2000 },
        ]}
      />,
    );

    expect(captured.xAxisProps.tickFormatter("2025-12-31")).toBe("31 Dec 25");
    expect(captured.tooltipProps.labelFormatter("2026-01-01")).toBe(
      "Jan 1, 2026",
    );
  });
});
