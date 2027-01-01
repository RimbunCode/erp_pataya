import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { renderToString } from "react-dom/server";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

const usePageMock = vi.fn();
const routerGet = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
  router: { get: (...args) => routerGet(...args) },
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

import GeneralLedgerDetail from "./GeneralLedgerDetail";

const account = {
  id: "kas",
  number: "1100",
  name: "Kas",
  balanceType: "debit",
  opening: "100.0000",
  carried: "700.0000",
  debit: "900.0000",
  credit: "0.0000",
  closing: "1000.0000",
  continuesBefore: false,
  continuesAfter: false,
};

const line = {
  id: "l1",
  accountId: "kas",
  date: "2026-02-05 12:00",
  journalCode: "JV-1/26",
  journalUrl: "/journals/j1",
  description: "Penjualan tunai",
  debit: "900.0000",
  credit: "0.0000",
  balance: "1000.0000",
  legacy: false,
  party: { type: "App\\Customer", id: "c1", typeLabel: "Customer", name: null },
  source: {
    type: "App\\StockEntry",
    id: "s1",
    typeLabel: "Stock Entry",
    code: "SE-1",
    url: "/stockEntries/s1",
  },
};

const setProps = (props = {}) =>
  usePageMock.mockReturnValue({
    props: {
      report: { key: "general_ledger", name: "Buku Besar" },
      preferences: { default_number_format: "#.###,##" },
      filterFields: [],
      filterValues: { date_from: "2026-02-01", account_id: null },
      kpi: [],
      rows: [line],
      accounts: [account],
      page: 1,
      perPage: 50,
      total: 1,
      checks: [],
      notices: [],
      ...props,
    },
  });

describe("Report/GeneralLedgerDetail", () => {
  beforeEach(() => {
    window.route = (name) => `/${name}`;
    routerGet.mockReset();
    setProps();
  });

  it("menampilkan akun dengan saldo awal, baris, tautan, dan total", () => {
    render(<GeneralLedgerDetail />);

    const section = screen.getByRole("region", { name: "1100 - Kas" });
    expect(
      within(section).getByText("report.finance.page.opening"),
    ).toBeInTheDocument();
    expect(within(section).getByText("100,00")).toBeInTheDocument();
    expect(
      within(section).getByRole("link", { name: "JV-1/26" }),
    ).toHaveAttribute("href", "/journals/j1");
    expect(
      within(section).getByRole("link", { name: "Stock Entry SE-1" }),
    ).toHaveAttribute("href", "/stockEntries/s1");
    expect(within(section).getByText("Customer")).toBeInTheDocument();
    expect(
      within(section).getByText("report.finance.page.total_account"),
    ).toBeInTheDocument();
  });

  it("tanpa tautan bila server tidak memberinya", () => {
    setProps({
      rows: [
        { ...line, journalUrl: null, source: { ...line.source, url: null } },
      ],
    });
    render(<GeneralLedgerDetail />);

    expect(
      screen.queryByRole("link", { name: "JV-1/26" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Stock Entry SE-1" }),
    ).not.toBeInTheDocument();
    expect(screen.getByText("JV-1/26")).toBeInTheDocument();
  });

  it("memakai saldo pindahan pada halaman lanjutan dan menandai akun yang berlanjut", () => {
    setProps({
      accounts: [{ ...account, continuesBefore: true, continuesAfter: true }],
      page: 2,
      total: 140,
    });
    render(<GeneralLedgerDetail />);

    expect(screen.getByText("report.finance.page.carried")).toBeInTheDocument();
    expect(screen.getByText("700,00")).toBeInTheDocument();
    expect(
      screen.getByText("report.finance.page.continues"),
    ).toBeInTheDocument();
  });

  it("pindah halaman dan menyaring dokumen membawa seluruh filter", async () => {
    const user = userEvent.setup();
    setProps({ total: 140 });
    render(<GeneralLedgerDetail />);

    await user.click(
      screen.getByRole("button", { name: "report.finance.page.filter_source" }),
    );
    expect(routerGet.mock.calls[0][1]).toEqual({
      date_from: "2026-02-01",
      account_id: "",
      source_type: "App\\StockEntry",
      source_id: "s1",
    });

    await user.click(screen.getByLabelText("core.datatable.next_page"));
    expect(routerGet.mock.calls[1][1]).toEqual({
      date_from: "2026-02-01",
      account_id: "",
      page: 2,
    });
  });

  it("dapat dirender di server tanpa window", () => {
    vi.stubGlobal("route", (name) => `/server/${name}`);
    vi.stubGlobal("window", undefined);

    const html = renderToString(<GeneralLedgerDetail />);
    vi.unstubAllGlobals();

    expect(html).toContain('href="/server/reports.export"');
    expect(html).toContain("JV-1/26");
  });

  it("menampilkan keadaan kosong dan galat ekspor", () => {
    setProps({
      rows: [],
      accounts: [],
      total: 0,
      errors: { export: "PDF dibatasi" },
    });
    render(<GeneralLedgerDetail />);

    expect(screen.getByText("report.finance.page.empty")).toBeInTheDocument();
    expect(screen.getByRole("alert")).toHaveTextContent("PDF dibatasi");
  });
});
