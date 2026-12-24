import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { renderToString } from "react-dom/server";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key, replace) =>
      replace && (key.includes(".own_") || key.includes("own_balance"))
        ? `${key} ${Object.values(replace).join(" ")}`
        : key,
  }),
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

import TrialBalance from "./TrialBalance";

const row = (id, parentId, level, number, name, hasChildren, closing) => ({
  id,
  parentId,
  level,
  number,
  name,
  hasChildren,
  balanceType: "debit",
  opening: "0.0000",
  debit: closing,
  credit: "0.0000",
  closing,
});

const setProps = (props = {}) =>
  usePageMock.mockReturnValue({
    props: {
      report: { key: "trial_balance", name: "Neraca Saldo" },
      preferences: { default_number_format: "#.###,##" },
      filterFields: [],
      filterValues: {},
      kpi: [
        {
          key: "debit",
          label: "Mutasi Debit",
          value: "1500.0000",
          type: "amount",
        },
      ],
      rows: [
        row("a", null, 0, "1000", "Aset", true, "1500.0000"),
        row("b", "a", 1, "1200", "Aset Tetap", true, "500.0000"),
        row("c", "b", 2, "1251.1", "Peralatan", false, "500.0000"),
        row("d", "a", 1, "1100", "Kas", false, "1000.0000"),
      ],
      totals: { debit: "1500.0000", credit: "1500.0000" },
      checks: [],
      notices: [],
      ledgerQuery: { date_from: "2026-02-01", account_id: "" },
      ...props,
    },
  });

describe("Report/TrialBalance", () => {
  beforeEach(() => {
    window.route = (name, params) =>
      `/${name}?${new URLSearchParams(params ?? {}).toString()}`;
    setProps();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it("menampilkan pohon akun, total, KPI, dan tombol unduh", () => {
    render(<TrialBalance />);

    expect(
      screen.getByRole("heading", { name: "Neraca Saldo" }),
    ).toBeInTheDocument();
    expect(screen.getByText("1000 - Aset")).toBeInTheDocument();
    expect(screen.getByText("1251.1 - Peralatan")).toBeInTheDocument();
    expect(screen.getByText("Mutasi Debit")).toBeInTheDocument();
    expect(screen.getAllByText("1.500,00").length).toBeGreaterThan(2);
    expect(
      screen.getByRole("link", { name: "report.page.download_csv" }),
    ).toHaveAttribute("href", expect.stringContaining("reports.export"));
  });

  it("akun tanpa anak menaut ke Buku Besar dengan rentang yang sama", () => {
    render(<TrialBalance />);

    expect(screen.getByRole("link", { name: "1100 - Kas" })).toHaveAttribute(
      "href",
      "/reports.generalLedger?date_from=2026-02-01&account_id=d",
    );
    expect(
      screen.queryByRole("link", { name: "1000 - Aset" }),
    ).not.toBeInTheDocument();
  });

  it("menciutkan induk menyembunyikan seluruh turunannya", async () => {
    const user = userEvent.setup();
    render(<TrialBalance />);
    const toggle = screen.getAllByRole("button", {
      name: "report.finance.page.toggle",
    })[0];

    await user.click(toggle);

    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByText("1200 - Aset Tetap")).not.toBeInTheDocument();
    expect(screen.queryByText("1251.1 - Peralatan")).not.toBeInTheDocument();
    expect(screen.queryByText("1100 - Kas")).not.toBeInTheDocument();

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.expand_all" }),
    );
    expect(screen.getByText("1251.1 - Peralatan")).toBeInTheDocument();

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.collapse_all" }),
    );
    expect(screen.getByText("1000 - Aset")).toBeInTheDocument();
    expect(screen.queryByText("1100 - Kas")).not.toBeInTheDocument();
  });

  it("menampilkan banner posting lag beserta tautan monitoring", () => {
    setProps({
      notices: [
        {
          key: "posting_lag",
          message: "Ada 2 posting",
          url: "/gl-posting-statuses",
          linkLabel: "Buka monitoring",
        },
      ],
    });
    render(<TrialBalance />);

    const banner = screen.getByRole("status");
    expect(banner).toHaveTextContent("Ada 2 posting");
    expect(
      within(banner).getByRole("link", { name: "Buka monitoring" }),
    ).toHaveAttribute("href", "/gl-posting-statuses");
  });

  it("akun induk yang punya saldo sendiri menampilkan angkanya dan menaut ke Buku Besar", () => {
    setProps({
      rows: [
        {
          ...row("a", null, 0, "1000", "Aset", true, "1500.0000"),
          own: {
            opening: "7.0000",
            debit: "5.0000",
            credit: "0.0000",
            closing: "12.0000",
          },
        },
        row("b", "a", 1, "1100", "Kas", false, "1488.0000"),
      ],
    });
    render(<TrialBalance />);

    expect(
      screen.getByText("report.finance.page.own_balance 7,00 5,00 0,00 12,00", {
        exact: false,
      }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", {
        name: "report.finance.page.own_ledger 1000 - Aset",
      }),
    ).toHaveAttribute(
      "href",
      "/reports.generalLedger?date_from=2026-02-01&account_id=a",
    );
  });

  it("saldo akun induk sendiri memuat jurnal penutup bila rentang memuatnya, agar aritmetikanya cocok", () => {
    setProps({
      hasClosingEntries: true,
      rows: [
        {
          ...row("a", null, 0, "4000", "Pendapatan", true, "0.0000"),
          balanceType: "credit",
          closing_entry_debit: "500.0000",
          closing_entry_credit: "0.0000",
          own: {
            opening: "0.0000",
            debit: "0.0000",
            credit: "100.0000",
            closing_entry_debit: "100.0000",
            closing_entry_credit: "0.0000",
            closing: "0.0000",
          },
        },
        row("b", "a", 1, "4100", "Penjualan", false, "0.0000"),
      ],
      totals: {
        debit: "0.0000",
        credit: "0.0000",
        closing_entry_debit: "500.0000",
        closing_entry_credit: "500.0000",
      },
    });
    render(<TrialBalance />);

    expect(
      screen.getByText(
        "report.finance.page.own_balance_with_closing 0,00 0,00 100,00 100,00 0,00 0,00",
        { exact: false },
      ),
    ).toBeInTheDocument();
  });

  it("akun induk tanpa saldo sendiri tidak diberi tautan", () => {
    render(<TrialBalance />);

    expect(
      screen.queryByText("report.finance.page.own_balance", { exact: false }),
    ).not.toBeInTheDocument();
  });

  it("tanpa jurnal penutup pada rentang, kolom jurnal penutup tidak tampil", () => {
    render(<TrialBalance />);

    expect(
      screen.queryByText("report.finance.columns.closing_entry_debit"),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByText("report.finance.columns.closing_entry_credit"),
    ).not.toBeInTheDocument();
  });

  it("dengan jurnal penutup pada rentang, kolom dan totalnya tampil di antara mutasi dan saldo akhir", () => {
    setProps({
      hasClosingEntries: true,
      rows: [
        {
          ...row("d", null, 0, "4100", "Penjualan", false, "0.0000"),
          balanceType: "credit",
          debit: "0.0000",
          credit: "500.0000",
          closing_entry_debit: "500.0000",
          closing_entry_credit: "0.0000",
        },
        {
          ...row("e", null, 0, "3100", "Laba Ditahan", false, "350.0000"),
          balanceType: "credit",
          debit: "0.0000",
          closing_entry_debit: "0.0000",
          closing_entry_credit: "350.0000",
        },
      ],
      totals: {
        debit: "0.0000",
        credit: "500.0000",
        closing_entry_debit: "500.0000",
        closing_entry_credit: "350.0000",
      },
    });
    render(<TrialBalance />);

    const headers = screen
      .getAllByRole("columnheader")
      .map((cell) => cell.textContent);
    expect(headers).toEqual([
      "report.finance.columns.account_name",
      "report.finance.columns.balance_type",
      "report.finance.columns.opening",
      "report.finance.columns.debit",
      "report.finance.columns.credit",
      "report.finance.columns.closing_entry_debit",
      "report.finance.columns.closing_entry_credit",
      "report.finance.columns.closing",
    ]);
    const penjualan = screen.getByText("4100 - Penjualan").closest("tr");
    const cells = within(penjualan)
      .getAllByRole("cell")
      .map((cell) => cell.textContent);
    expect(cells.slice(2)).toEqual([
      "0,00",
      "0,00",
      "500,00",
      "500,00",
      "0,00",
      "0,00",
    ]);
    const footer = screen.getAllByRole("row").at(-1);
    expect(
      within(footer)
        .getAllByRole("cell")
        .map((cell) => cell.textContent),
    ).toEqual([
      "report.finance.total",
      "0,00",
      "500,00",
      "500,00",
      "350,00",
      "",
    ]);
  });

  it("dapat dirender di server tanpa window", () => {
    vi.stubGlobal("route", (name, params) =>
      params?.account_id ? `/server/${params.account_id}` : `/server/${name}`,
    );
    vi.stubGlobal("window", undefined);

    const html = renderToString(<TrialBalance />);

    expect(html).toContain('href="/server/c"');
  });

  it("menampilkan keadaan kosong", () => {
    setProps({ rows: [] });
    render(<TrialBalance />);

    expect(screen.getByText("report.finance.page.empty")).toBeInTheDocument();
  });
});
