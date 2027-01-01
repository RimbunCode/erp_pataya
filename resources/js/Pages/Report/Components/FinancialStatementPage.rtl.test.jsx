import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { renderToString } from "react-dom/server";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

const usePageMock = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
  router: { get: vi.fn() },
  Head: () => null,
  Link: ({ href, children, ...props }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children }) => <div>{children}</div>,
}));

import FinancialStatementPage from "./FinancialStatementPage";

const row = (id, kind, label, extra = {}) => ({
  id,
  parentId: null,
  kind,
  level: 0,
  label,
  code: null,
  accountId: null,
  hasChildren: false,
  amount: null,
  comparative: null,
  difference: null,
  percent: null,
  ...extra,
});

const setProps = (props = {}) =>
  usePageMock.mockReturnValue({
    props: {
      report: { key: "income_statement", name: "Laba Rugi" },
      preferences: { default_number_format: "#.###,##" },
      filterFields: [],
      filterValues: {},
      kpi: [],
      columns: { current: "2026-01-01 s.d. 2026-03-31", comparative: null },
      rows: [
        row("section:revenue", "section", "Pendapatan", { hasChildren: true }),
        row("g", "account", "Penjualan Barang", {
          parentId: "section:revenue",
          level: 1,
          code: "4100",
          accountId: "g",
          hasChildren: true,
          amount: "900.0000",
        }),
        row("a", "account", "Penjualan", {
          parentId: "g",
          level: 2,
          code: "4110",
          accountId: "a",
          amount: "1000.0000",
        }),
        row("r", "account", "Retur Penjualan", {
          parentId: "g",
          level: 2,
          code: "4120",
          accountId: "r",
          amount: "-100.0000",
        }),
        row("total:revenue", "total", "Total Pendapatan", {
          amount: "900.0000",
        }),
        row("result:net_profit", "result", "Laba Bersih", {
          amount: "900.0000",
        }),
      ],
      ledgerQuery: { date_from: "2026-01-01", account_id: "" },
      checks: [],
      notices: [],
      ...props,
    },
  });

describe("Report/Components/FinancialStatementPage", () => {
  beforeEach(() => {
    window.route = (name, params) =>
      `/${name}?${new URLSearchParams(params ?? {}).toString()}`;
    setProps();
  });

  it("menampilkan bagian, akun, subtotal, nilai negatif, dan tombol unduh", () => {
    render(<FinancialStatementPage />);

    expect(
      screen.getByRole("heading", { name: "Laba Rugi" }),
    ).toBeInTheDocument();
    expect(
      screen.getByText("report.finance.statement.basic_version"),
    ).toBeInTheDocument();
    expect(screen.getByText("Total Pendapatan")).toBeInTheDocument();
    expect(screen.getByText("-100,00")).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "report.page.download_pdf" }),
    ).toHaveAttribute("href", expect.stringContaining("reports.export"));
    expect(
      screen.queryByText("report.finance.columns.percent"),
    ).not.toBeInTheDocument();
  });

  it("hanya akun tanpa anak yang menaut ke Buku Besar dengan rentang laporan", () => {
    render(<FinancialStatementPage />);

    expect(
      screen.getByRole("link", { name: "4110 - Penjualan" }),
    ).toHaveAttribute(
      "href",
      "/reports.generalLedger?date_from=2026-01-01&account_id=a",
    );
    expect(
      screen.queryByRole("link", { name: "4100 - Penjualan Barang" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Total Pendapatan" }),
    ).not.toBeInTheDocument();
  });

  it("menciutkan menyembunyikan turunan tetapi subtotal tetap tampil", async () => {
    const user = userEvent.setup();
    render(<FinancialStatementPage />);

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.collapse_all" }),
    );

    expect(
      screen.queryByText("4100 - Penjualan Barang"),
    ).not.toBeInTheDocument();
    expect(screen.queryByText("4110 - Penjualan")).not.toBeInTheDocument();
    expect(screen.getByText("Total Pendapatan")).toBeInTheDocument();
    expect(screen.getByText("Laba Bersih")).toBeInTheDocument();

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.expand_all" }),
    );
    expect(screen.getByText("4110 - Penjualan")).toBeInTheDocument();
  });

  it("dengan pembanding menampilkan kolom pembanding, selisih, dan persen", () => {
    setProps({
      columns: { current: "Per 2026-03-31", comparative: "Per 2025-12-31" },
      rows: [
        row("result:net_profit", "result", "Laba Bersih", {
          amount: "900.0000",
          comparative: "600.0000",
          difference: "300.0000",
          percent: "50.00",
        }),
      ],
    });
    render(<FinancialStatementPage />);

    expect(screen.getByText("Per Dec 31, 2025")).toBeInTheDocument();
    const cells = within(
      screen.getByText("Laba Bersih").closest("tr"),
    ).getAllByRole("cell");
    expect(cells.map((cell) => cell.textContent)).toEqual([
      "Laba Bersih",
      "900,00",
      "600,00",
      "300,00",
      "50,00%",
    ]);
  });

  it("pemeriksaan yang gagal tampil sebagai peringatan tanpa menyembunyikan angka", () => {
    setProps({
      checks: [
        {
          key: "bs_balanced",
          name: "Aset sama dengan Liabilitas ditambah Ekuitas",
          status: "failed",
          expected: "900.0000",
          actual: "800.0000",
          detail: "Jalankan finance:audit-gl",
        },
      ],
    });
    render(<FinancialStatementPage />);

    expect(screen.getByRole("alert")).toHaveTextContent("finance:audit-gl");
    expect(screen.getByText("4110 - Penjualan")).toBeInTheDocument();
  });

  it("dapat dirender di server tanpa window", () => {
    vi.stubGlobal("route", (name, params) =>
      params?.account_id ? `/server/${params.account_id}` : `/server/${name}`,
    );
    vi.stubGlobal("window", undefined);

    const html = renderToString(<FinancialStatementPage />);
    vi.unstubAllGlobals();

    expect(html).toContain('href="/server/a"');
  });
});
