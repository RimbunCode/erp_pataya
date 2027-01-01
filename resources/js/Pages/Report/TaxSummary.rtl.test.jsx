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

import TaxSummary from "./TaxSummary";

const salesRow = {
  key: "sales|t1|v1",
  side: "sales",
  tax: "PPN 12",
  category: "ppn_standard",
  categoryLabel: "PPN",
  behavior: "additive",
  version: 1,
  rate: "12",
  isPpn: true,
  ledger: "132000.0000",
  dpp: "1100000.0000",
  document: "187000.0000",
  difference: "-55000.0000",
  explained: [
    { key: "unsplit", label: "Tidak dipisah di jurnal", amount: "-55000.0000" },
  ],
};

const purchaseRow = {
  ...salesRow,
  key: "purchase|t1|v1",
  side: "purchase",
  ledger: "66000.0000",
  dpp: null,
  document: null,
  difference: null,
  explained: [],
};

const faktur = {
  faktur: "658000.0000",
  ledger: "594000.0000",
  difference: "64000.0000",
  documents: 4,
  components: [
    {
      key: "not_issued",
      label: "Faktur Pajak belum terbit",
      amount: "-264000.0000",
    },
  ],
};

const unsplit = {
  sales: { count: 2, returns: 1, amount: "88000.0000", cutover: "2026-11-01" },
  purchase: { count: 0, returns: 0, amount: "0.0000", cutover: null },
};

const setProps = (props = {}) =>
  usePageMock.mockReturnValue({
    props: {
      report: { key: "tax_summary", name: "Rekap Pajak" },
      preferences: { default_number_format: "#.###,##" },
      filterFields: [],
      filterValues: {},
      kpi: [],
      documentAccess: { sales: true, purchase: false },
      sections: [
        {
          side: "sales",
          label: "Penjualan",
          ppn: "132000.0000",
          rows: [salesRow],
        },
        {
          side: "purchase",
          label: "Pembelian",
          ppn: "66000.0000",
          rows: [purchaseRow],
        },
      ],
      faktur,
      unsplit,
      total: 2,
      checks: [],
      notices: [],
      ...props,
    },
  });

describe("Report/TaxSummary", () => {
  beforeEach(() => {
    window.route = (name) => `/${name}`;
    globalThis.route = window.route;
    setProps();
  });

  it("menampilkan baris per pajak dan versi beserta DPP, pajak dokumen, selisih, dan penjelasannya", () => {
    render(<TaxSummary />);

    const section = screen.getByRole("region", { name: "Penjualan" });
    const row = within(section).getByRole("row", { name: /PPN 12/ });
    expect(row).toHaveTextContent("report.finance.tax_summary.version:1,12");
    expect(row).toHaveTextContent("1.100.000,00");
    expect(row).toHaveTextContent("132.000,00");
    expect(row).toHaveTextContent("187.000,00");
    expect(row).toHaveTextContent("-55.000,00");
    expect(
      within(section).getByText(/Tidak dipisah di jurnal: -55.000,00/),
    ).toBeInTheDocument();
    expect(
      within(section).getByRole("columnheader", {
        name: "report.finance.page.tax_summary.dpp",
      }),
    ).toBeInTheDocument();
  });

  it("menyembunyikan kolom dokumen pada sisi yang dokumennya tidak boleh dibaca", () => {
    render(<TaxSummary />);

    const section = screen.getByRole("region", { name: "Pembelian" });
    expect(
      within(section).queryByRole("columnheader", {
        name: "report.finance.page.tax_summary.dpp",
      }),
    ).not.toBeInTheDocument();
    expect(
      within(section).queryByRole("columnheader", {
        name: "report.finance.page.tax_summary.difference",
      }),
    ).not.toBeInTheDocument();
    expect(
      within(section).getByRole("row", { name: /PPN 12/ }),
    ).toHaveTextContent("66.000,00");
    expect(
      within(section).getByRole("row", {
        name: /report.finance.page.tax_summary.ppn_total/,
      }),
    ).toHaveTextContent("66.000,00");
  });

  it("menampilkan rekonsiliasi Faktur Pajak beserta sebab selisih dan blok faktur tidak terpisah", () => {
    render(<TaxSummary />);

    const block = screen.getByRole("region", {
      name: "report.finance.tax_summary.faktur.title",
    });
    expect(
      within(block).getByRole("row", { name: /faktur\.difference/ }),
    ).toHaveTextContent("64.000,00");
    expect(
      within(block).getByRole("row", { name: /Faktur Pajak belum terbit/ }),
    ).toHaveTextContent("-264.000,00");

    const none = screen.getByRole("region", {
      name: "report.finance.tax_summary.unsplit.title",
    });
    expect(none).toHaveTextContent(
      "report.finance.tax_summary.unsplit.sales:2,1",
    );
    expect(none).toHaveTextContent("88.000,00");
    expect(none).toHaveTextContent(
      "report.finance.page.tax_summary.cutover:Nov 1, 2026",
    );
    // Sisi tanpa faktur tidak ditulis.
    expect(none).not.toHaveTextContent("unsplit.purchase");
  });

  // Spek finance-tax-invoice-issue, Requirement 6.6: petunjuk dekat sebab `not_issued`, tanpa mengubah label sebab.
  it("menampilkan petunjuk pencatatan Faktur Pajak hanya bila ada sebab 'belum diterbitkan', label sebab tidak berubah", () => {
    const { unmount } = render(<TaxSummary />);

    const block = screen.getByRole("region", {
      name: "report.finance.tax_summary.faktur.title",
    });
    expect(
      within(block).getByTestId("tax-summary-not-issued-hint"),
    ).toHaveTextContent("report.finance.tax_summary.faktur.not_issued_hint");
    expect(
      within(block).getByRole("row", { name: /Faktur Pajak belum terbit/ }),
    ).toHaveTextContent("-264.000,00");
    unmount();

    setProps({ faktur: { ...faktur, components: [] } });
    render(<TaxSummary />);
    expect(
      screen.queryByTestId("tax-summary-not-issued-hint"),
    ).not.toBeInTheDocument();
  });

  // Fase 5 Task 15: blok Faktur Pajak Masukan (faktur pembelian) terpisah dari blok penjualan, dengan teksnya sendiri.
  it("menampilkan blok Faktur Pajak Masukan terpisah dengan petunjuk dan teksnya sendiri", () => {
    setProps({
      documentAccess: { sales: true, purchase: true },
      fakturInput: {
        faktur: "33000.0000",
        ledger: "66000.0000",
        difference: "-33000.0000",
        documents: 1,
        components: [
          {
            key: "not_issued",
            label: "Faktur Pajak Masukan belum dicatat",
            amount: "-33000.0000",
          },
        ],
      },
    });
    render(<TaxSummary />);

    const input = screen.getByRole("region", {
      name: "report.finance.tax_summary.faktur_input.title",
    });
    expect(
      within(input).getByRole("row", { name: /faktur_input\.difference/ }),
    ).toHaveTextContent("-33.000,00");
    expect(
      within(input).getByRole("row", {
        name: /Faktur Pajak Masukan belum dicatat/,
      }),
    ).toHaveTextContent("-33.000,00");
    expect(
      within(input).getByTestId("tax-summary-input-not-issued-hint"),
    ).toHaveTextContent(
      "report.finance.tax_summary.faktur_input.not_issued_hint",
    );
    // Blok penjualan tetap ada dengan petunjuknya sendiri.
    const sales = screen.getByRole("region", {
      name: "report.finance.tax_summary.faktur.title",
    });
    expect(
      within(sales).getByTestId("tax-summary-not-issued-hint"),
    ).toBeInTheDocument();
  });

  it("tanpa Faktur Pajak Masukan (tanpa izin faktur pembelian), blok masukan tidak dirender", () => {
    setProps({ fakturInput: null });
    render(<TaxSummary />);

    expect(
      screen.queryByRole("region", {
        name: "report.finance.tax_summary.faktur_input.title",
      }),
    ).not.toBeInTheDocument();
  });

  it("tanpa izin dokumen, blok rekonsiliasi dan faktur tidak terpisah tidak dirender", () => {
    setProps({
      documentAccess: { sales: false, purchase: false },
      faktur: null,
      unsplit: { sales: null, purchase: null },
    });
    render(<TaxSummary />);

    expect(
      screen.queryByRole("region", {
        name: "report.finance.tax_summary.faktur.title",
      }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("region", {
        name: "report.finance.tax_summary.unsplit.title",
      }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("columnheader", {
        name: "report.finance.page.tax_summary.document",
      }),
    ).not.toBeInTheDocument();
  });

  it("menampilkan 'tanpa versi' untuk komponen yang hanya dikenal dari rincian dokumen", () => {
    setProps({
      sections: [
        {
          side: "sales",
          label: "Penjualan",
          ppn: "0.0000",
          rows: [{ ...salesRow, version: null, rate: null, explained: [] }],
        },
      ],
    });
    render(<TaxSummary />);

    expect(
      within(screen.getByRole("region", { name: "Penjualan" })).getByRole(
        "row",
        {
          name: /PPN 12/,
        },
      ),
    ).toHaveTextContent("-");
  });

  it("menampilkan keadaan kosong, peringatan, dan hasil pemeriksaan", () => {
    setProps({
      sections: [],
      total: 0,
      faktur: {
        ...faktur,
        faktur: "0.0000",
        ledger: "0.0000",
        difference: "0.0000",
        components: [],
      },
      unsplit: { sales: { ...unsplit.sales, count: 0 }, purchase: null },
      notices: [{ key: "tax_summary_scope", message: "Rekap internal" }],
      checks: [
        {
          key: "tax_breakdown",
          name: "Cocok dokumen",
          status: "ok",
          expected: null,
          actual: null,
          detail: null,
        },
      ],
    });
    render(<TaxSummary />);

    expect(screen.getByText("report.finance.page.empty")).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent("Rekap internal");
    expect(screen.getByText(/Cocok dokumen/)).toBeInTheDocument();
    expect(
      screen.queryByRole("region", {
        name: "report.finance.tax_summary.faktur.title",
      }),
    ).not.toBeInTheDocument();
  });

  it("dapat dirender di server", () => {
    expect(renderToString(<TaxSummary />)).toContain("PPN 12");
  });
});
