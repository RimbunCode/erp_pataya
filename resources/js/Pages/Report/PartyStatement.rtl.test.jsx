import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import { renderToString } from "react-dom/server";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key, values) =>
      values ? `${key}:${Object.values(values).join(",")}` : key,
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

import PartyStatement from "./PartyStatement";

const line = {
  id: "l1",
  date: "2026-11-01 08:00",
  journalCode: "JV-1/26",
  journalUrl: "/journals/j1",
  source: { typeLabel: "Sales Invoice", code: "SI-1", url: null },
  accountNumber: "1200",
  accountName: "Piutang Usaha",
  description: "Faktur November",
  debit: "500.0000",
  credit: "0.0000",
  balance: "1500.0000",
};

const setProps = (props = {}) =>
  usePageMock.mockReturnValue({
    props: {
      report: { key: "customer_statement", name: "Buku Besar Pelanggan" },
      side: "receivable",
      preferences: { default_number_format: "#.###,##" },
      filterFields: [],
      filterValues: {},
      kpi: [],
      party: { id: "c1", name: "Andalas" },
      ledgerDetail: true,
      rows: [line],
      carried: "1000.0000",
      closing: "1500.0000",
      debit: "500.0000",
      credit: "0.0000",
      page: 1,
      perPage: 50,
      total: 1,
      checks: [],
      notices: [],
      ...props,
    },
  });

describe("Report/PartyStatement", () => {
  beforeEach(() => {
    window.route = (name) => `/${name}`;
    globalThis.route = window.route;
    setProps();
  });

  it("menampilkan saldo awal, baris dengan saldo berjalan, dan total", () => {
    render(<PartyStatement />);

    const section = screen.getByRole("region", { name: "Andalas" });
    expect(
      within(section).getByRole("row", {
        name: /report\.finance\.page\.opening/,
      }),
    ).toHaveTextContent("1.000,00");
    const row = within(section).getByRole("row", { name: /Faktur November/ });
    expect(row).toHaveTextContent("1200 - Piutang Usaha");
    expect(row).toHaveTextContent("Sales Invoice SI-1");
    expect(row).toHaveTextContent("1.500,00");
    expect(screen.getByRole("link", { name: "JV-1/26" })).toHaveAttribute(
      "href",
      "/journals/j1",
    );
    expect(
      within(section).getByRole("row", { name: /statement\.total/ }),
    ).toHaveTextContent("500,00");
  });

  it("tanpa izin Buku Besar tidak menampilkan kolom jurnal, akun, dan deskripsi", () => {
    // Server tidak mengirim kuncinya sama sekali.
    const {
      journalCode: _journalCode,
      journalUrl: _journalUrl,
      accountNumber: _accountNumber,
      accountName: _accountName,
      description: _description,
      ...bare
    } = line;
    setProps({ ledgerDetail: false, rows: [bare] });
    render(<PartyStatement />);

    expect(
      screen.getAllByRole("columnheader").map((header) => header.textContent),
    ).toEqual([
      "report.finance.columns.date",
      "report.finance.columns.source",
      "report.finance.columns.debit",
      "report.finance.columns.credit",
      "report.finance.columns.balance",
    ]);
    const row = screen.getByRole("row", { name: /Sales Invoice SI-1/ });
    expect(within(row).getAllByRole("cell")).toHaveLength(5);
    expect(row).toHaveTextContent("1.500,00");
    expect(screen.queryByText(/undefined/)).not.toBeInTheDocument();
    expect(
      within(screen.getByRole("region", { name: "Andalas" })).queryByRole(
        "link",
      ),
    ).not.toBeInTheDocument();
    expect(
      screen.getByRole("row", { name: /report\.finance\.page\.opening/ }),
    ).toHaveTextContent("1.000,00");
    expect(
      screen.getByRole("row", { name: /statement\.total/ }),
    ).toHaveTextContent("500,00");
  });

  it("memakai saldo pindahan pada halaman berikutnya", () => {
    setProps({ page: 2, total: 60 });
    render(<PartyStatement />);

    expect(
      screen.getByRole("row", { name: /report\.finance\.page\.carried/ }),
    ).toHaveTextContent("1.000,00");
  });

  it("meminta pihak dipilih dan memakai sebutan pengganti tanpa nama", () => {
    setProps({ party: null, rows: [], total: 0 });
    const { unmount } = render(<PartyStatement />);
    expect(
      screen.getByText("report.finance.page.statement.choose"),
    ).toBeInTheDocument();
    expect(screen.queryByRole("table")).not.toBeInTheDocument();
    unmount();

    setProps({ party: { id: "c9", name: null } });
    render(<PartyStatement />);
    expect(
      screen.getByRole("region", {
        name: "report.finance.page.aging.unnamed_receivable:c9",
      }),
    ).toBeInTheDocument();
  });

  it("dapat dirender di server", () => {
    expect(renderToString(<PartyStatement />)).toContain("Andalas");
  });
});
