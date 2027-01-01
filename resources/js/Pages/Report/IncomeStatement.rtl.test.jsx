import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: {
      report: { key: "income_statement", name: "Laba Rugi" },
      filterFields: [],
      filterValues: {},
      kpi: [
        {
          key: "net_profit",
          label: "Laba Bersih",
          value: "1500.0000",
          type: "amount",
        },
      ],
      columns: { current: "s.d. 2026-03-31", comparative: null },
      rows: [],
      checks: [],
      notices: [],
      preferences: { default_number_format: "#.###,##" },
    },
  }),
  router: { get: vi.fn() },
  Head: () => null,
  Link: ({ href, children }) => <a href={href}>{children}</a>,
}));

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children }) => <div>{children}</div>,
}));

import IncomeStatement from "./IncomeStatement";

describe("Report/IncomeStatement", () => {
  it("menampilkan judul, KPI, dan kolom rentang", () => {
    window.route = (name) => name;
    render(<IncomeStatement />);

    expect(
      screen.getByRole("heading", { name: "Laba Rugi" }),
    ).toBeInTheDocument();
    expect(screen.getByText("1.500,00")).toBeInTheDocument();
    expect(
      screen.getByRole("columnheader", { name: "s.d. Mar 31, 2026" }),
    ).toBeInTheDocument();
  });
});
