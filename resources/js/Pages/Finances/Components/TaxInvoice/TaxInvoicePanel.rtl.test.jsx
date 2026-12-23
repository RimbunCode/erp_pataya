import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key, values) =>
      values ? `${key}|${Object.values(values).join(",")}` : key,
  }),
}));

const page = vi.hoisted(() => ({ props: {} }));
vi.mock("@inertiajs/react", () => ({ usePage: () => page }));

// FormPageContent butuh konteks FormPage penuh (tab). Test ini hanya menguji isi panel.
vi.mock("@/Pages/Core/FormPage", () => ({
  FormPageContent: ({ title, children }) => (
    <section aria-label={title}>{children}</section>
  ),
}));

import TaxInvoicePanel from "./TaxInvoicePanel";

const row = (overrides = {}) => ({
  id: "1",
  serial_number: "010.000-26.00000001",
  transaction_code: "01",
  kind: "normal",
  status: "active",
  tax_invoice_date: "2026-12-05",
  dpp_amount: 10000,
  ppn_amount: 1100,
  reason: null,
  replaces_serial: null,
  replaced_by_serial: null,
  invoice_code: null,
  ...overrides,
});

describe("TaxInvoicePanel", () => {
  beforeEach(() => {
    page.props = {};
  });

  it("tidak merender apa pun pada dokumen baru atau tanpa prop", () => {
    const { container, rerender } = render(<TaxInvoicePanel isNew />);
    expect(container).toBeEmptyDOMElement();

    page.props = { taxInvoice: { active: null, history: [] } };
    rerender(<TaxInvoicePanel isNew />);
    expect(container).toBeEmptyDOMElement();

    page.props = {};
    rerender(<TaxInvoicePanel />);
    expect(container).toBeEmptyDOMElement();
  });

  it("belum ada Faktur Pajak: tampil keterangan kosong", () => {
    page.props = { taxInvoice: { active: null, history: [] } };
    render(<TaxInvoicePanel />);

    expect(
      screen.getByText("finances.taxInvoice.panel.none"),
    ).toBeInTheDocument();
    expect(screen.queryByTestId("tax-invoice-history")).not.toBeInTheDocument();
  });

  it("menampilkan Faktur Pajak aktif dan riwayat lengkap (jenis, status, tautan pengganti, faktur asal)", () => {
    page.props = {
      taxInvoice: {
        active: row({ id: "2", serial_number: "010.000-26.00000002" }),
        history: [
          row({
            status: "replaced",
            replaced_by_serial: "010.000-26.00000002",
          }),
          row({
            id: "2",
            serial_number: "010.000-26.00000002",
            kind: "replacement",
            replaces_serial: "010.000-26.00000001",
            reason: "Koreksi alamat",
            invoice_code: "SI-0001",
          }),
        ],
      },
    };
    render(<TaxInvoicePanel />);

    const active = screen.getByTestId("tax-invoice-active");
    expect(active).toHaveTextContent("010.000-26.00000002");
    const rows = screen.getAllByTestId("tax-invoice-history-row");
    expect(rows).toHaveLength(2);
    expect(
      within(rows[0]).getByText("finances.taxInvoice.status.replaced"),
    ).toBeInTheDocument();
    expect(rows[0]).toHaveTextContent(
      "finances.taxInvoice.panel.replaced_by|010.000-26.00000002",
    );
    expect(
      within(rows[1]).getByText("finances.taxInvoice.kind.replacement"),
    ).toBeInTheDocument();
    expect(rows[1]).toHaveTextContent(
      "finances.taxInvoice.panel.replaces|010.000-26.00000001",
    );
    expect(rows[1]).toHaveTextContent(
      "finances.taxInvoice.panel.other_invoice|SI-0001",
    );
    expect(rows[1]).toHaveTextContent("Koreksi alamat");
  });

  it("data lama (nomor di faktur tanpa riwayat): keterangan data lama, bukan 'belum dicatat'", () => {
    page.props = {
      taxInvoice: {
        active: null,
        history: [],
        legacy_serial: "040.0000000000001",
      },
    };
    render(<TaxInvoicePanel />);

    expect(
      screen.getByText("finances.taxInvoice.panel.legacy|040.0000000000001"),
    ).toBeInTheDocument();
    expect(
      screen.queryByText("finances.taxInvoice.panel.none"),
    ).not.toBeInTheDocument();
  });

  it("faktur pembelian (tanpa riwayat): hanya data masukan", () => {
    page.props = {
      taxInvoice: {
        active: {
          serial_number: "010.000-26.00000101",
          transaction_code: "01",
          tax_invoice_date: "2026-11-20",
          dpp_amount: 10000,
          ppn_amount: 1100,
        },
      },
    };
    render(<TaxInvoicePanel />);

    expect(screen.getByTestId("tax-invoice-active")).toHaveTextContent(
      "Nov 20, 2026",
    );
    expect(screen.queryByTestId("tax-invoice-history")).not.toBeInTheDocument();
  });
});
