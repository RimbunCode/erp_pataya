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

import Aging from "./Aging";

const columns = [
  { key: "not_due", label: "Belum Jatuh Tempo" },
  { key: "bucket_1", label: "1–30 Hari" },
  { key: "total", label: "Neto" },
];
const amounts = (notDue, first, net) => ({
  not_due: notDue,
  bucket_1: first,
  total: net,
});

const row = {
  partyId: "c1",
  name: "Andalas",
  url: "/reports/customer-statement?party_id=c1",
  amounts: amounts("1500000.0000", "0.0000", "1500000.0000"),
  currencies: [
    {
      code: "USD",
      original: amounts("100.0000", "0.0000", "100.0000"),
      base: amounts("1500000.0000", "0.0000", "1500000.0000"),
    },
  ],
};

const setProps = (props = {}) =>
  usePageMock.mockReturnValue({
    props: {
      report: { key: "receivable_aging", name: "Umur Piutang" },
      side: "receivable",
      preferences: { default_number_format: "#.###,##" },
      filterFields: [],
      filterValues: {},
      kpi: [],
      bucketColumns: columns,
      rows: [row],
      totals: amounts("1500000.0000", "0.0000", "1500000.0000"),
      currencyTotals: [],
      reconciliation: {
        gl: "1500020.0000",
        aging: "1500000.0000",
        difference: "20.0000",
        components: [
          { key: "unassigned", label: "Tanpa pihak", amount: "20.0000" },
        ],
      },
      page: 1,
      perPage: 50,
      total: 1,
      checks: [],
      notices: [],
      ...props,
    },
  });

describe("Report/Aging", () => {
  beforeEach(() => {
    window.route = (name) => `/${name}`;
    globalThis.route = window.route;
    setProps();
  });

  it("menampilkan pihak dengan tautan buku besar, kolom umur, dan mata uang asing", () => {
    render(<Aging />);

    expect(screen.getByRole("link", { name: "Andalas" })).toHaveAttribute(
      "href",
      row.url,
    );
    expect(
      screen.getByRole("columnheader", { name: "1–30 Hari" }),
    ).toBeInTheDocument();
    const original = screen.getByRole("row", {
      name: /report\.finance\.page\.aging\.original:USD/,
    });
    expect(within(original).getAllByRole("cell")[0]).toHaveTextContent(
      "100,00",
    );
    expect(
      screen.getByRole("row", {
        name: /report\.finance\.page\.aging\.base:USD/,
      }),
    ).toHaveTextContent("1.500.000,00");
  });

  it("menampilkan selisih terhadap akun kontrol beserta rinciannya", () => {
    render(<Aging />);

    const section = screen.getByRole("region", {
      name: "report.finance.page.aging.reconciliation",
    });
    expect(
      within(section).getByRole("row", { name: /aging\.difference/ }),
    ).toHaveTextContent("20,00");
    expect(
      within(section).getByRole("row", { name: /Tanpa pihak/ }),
    ).toHaveTextContent("20,00");
  });

  it("tidak menampilkan pencocokan pada laporan per cabang", () => {
    setProps({ reconciliation: null });
    render(<Aging />);

    expect(
      screen.queryByRole("region", {
        name: "report.finance.page.aging.reconciliation",
      }),
    ).not.toBeInTheDocument();
  });

  it("memakai sebutan pengganti bila nama pihak tidak diberikan", () => {
    setProps({ rows: [{ ...row, name: null }], side: "payable" });
    render(<Aging />);

    expect(
      screen.getByRole("link", {
        name: "report.finance.page.aging.unnamed_payable:c1",
      }),
    ).toBeInTheDocument();
  });

  it("menampilkan keadaan kosong dan peringatan", () => {
    setProps({
      rows: [],
      total: 0,
      notices: [{ key: "aging_branch", message: "Laporan per cabang" }],
    });
    render(<Aging />);

    expect(screen.getByText("report.finance.page.empty")).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent("Laporan per cabang");
    expect(
      screen.queryByRole("columnheader", { name: "1–30 Hari" }),
    ).not.toBeInTheDocument();
  });

  it("dapat dirender di server", () => {
    expect(renderToString(<Aging />)).toContain("Andalas");
  });
});
