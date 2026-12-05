import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

const row = (id, parentId, kind, level, label, extra = {}) => ({
  id,
  parentId,
  kind,
  level,
  label,
  code: null,
  accountId: null,
  hasChildren: false,
  amount: null,
  ...extra,
});

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: {
      report: { key: "cash_flow", name: "Arus Kas" },
      filterFields: [],
      filterValues: {},
      kpi: [],
      columns: { current: "2026-01-01 s.d. 2026-03-31", comparative: null },
      rows: [
        row("section:cf_operating", null, "section", 0, "Aktivitas Operasi", {
          hasChildren: true,
        }),
        row(
          "section:cf_working_capital",
          "section:cf_operating",
          "section",
          1,
          "Perubahan Modal Kerja",
          { hasChildren: true },
        ),
        row("acc-ar", "section:cf_working_capital", "account", 2, "Piutang", {
          code: "1200",
          accountId: "acc-ar",
          amount: "-200.0000",
        }),
        row(
          "total:cf_working_capital",
          "section:cf_operating",
          "total",
          1,
          "Total Modal Kerja",
          { amount: "-200.0000" },
        ),
        row("total:cf_operating", null, "total", 0, "Kas dari Operasi", {
          amount: "250.0000",
        }),
        row(
          "closing:acc-cash",
          "section:cf_cash_closing",
          "account",
          1,
          "Kas",
          { code: "1100", accountId: "acc-cash", amount: "1450.0000" },
        ),
      ],
      ledgerQuery: { date_from: "2026-01-01" },
      checks: [],
      notices: [
        {
          key: "cash_flow_uncategorized",
          message: "Akun belum berkategori: 1500",
          url: "/accounts",
          linkLabel: "Atur kategori",
        },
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

import CashFlow from "./CashFlow";

describe("Report/CashFlow", () => {
  const renderPage = () => {
    globalThis.route = (name, params) =>
      `${name}?account=${params?.account_id}`;
    window.route = globalThis.route;
    render(<CashFlow />);
  };

  it("menandai versi dasar Arus Kas dan menampilkan peringatan beserta tautannya", () => {
    renderPage();

    expect(
      screen.getByRole("heading", { name: "Arus Kas" }),
    ).toBeInTheDocument();
    expect(
      screen.getByText("report.finance.cash_flow.basic_version"),
    ).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent(
      "Akun belum berkategori: 1500",
    );
    expect(screen.getByRole("link", { name: "Atur kategori" })).toHaveAttribute(
      "href",
      "/accounts",
    );
  });

  it("menautkan akun ke Buku Besar, juga pada rincian saldo kas", () => {
    renderPage();

    expect(
      screen.getByRole("link", { name: "1200 - Piutang" }),
    ).toHaveAttribute("href", "reports.generalLedger?account=acc-ar");
    expect(screen.getByRole("link", { name: "1100 - Kas" })).toHaveAttribute(
      "href",
      "reports.generalLedger?account=acc-cash",
    );
    expect(screen.getByText("1.450,00")).toBeInTheDocument();
  });

  it("menciutkan aktivitas beserta kelompok di bawahnya, totalnya tetap tampil", async () => {
    renderPage();

    await userEvent.click(
      screen.getAllByRole("button", { name: "report.finance.page.toggle" })[0],
    );

    expect(screen.queryByText("Perubahan Modal Kerja")).not.toBeInTheDocument();
    expect(screen.queryByText("1200 - Piutang")).not.toBeInTheDocument();
    expect(screen.getByText("Kas dari Operasi")).toBeInTheDocument();
  });
});
