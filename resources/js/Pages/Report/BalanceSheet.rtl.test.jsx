import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: {
      report: { key: "balance_sheet", name: "Neraca" },
      filterFields: [],
      filterValues: {},
      kpi: [],
      columns: { current: "Per 2026-03-31", comparative: null },
      rows: [
        {
          id: "virtual:current_earnings",
          parentId: null,
          kind: "virtual",
          level: 1,
          label: "Laba Berjalan",
          code: null,
          accountId: null,
          hasChildren: false,
          amount: "250.0000",
        },
      ],
      checks: [],
      notices: [
        { key: "no_fiscal_year", message: "Tidak ada tahun fiskal", url: null },
      ],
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

import BalanceSheet from "./BalanceSheet";

describe("Report/BalanceSheet", () => {
  it("menampilkan judul, banner, dan baris laba virtual tanpa tautan", () => {
    window.route = (name) => name;
    render(<BalanceSheet />);

    expect(screen.getByRole("heading", { name: "Neraca" })).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent(
      "Tidak ada tahun fiskal",
    );
    expect(screen.getByText("250,00")).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Laba Berjalan" }),
    ).not.toBeInTheDocument();
  });
});
