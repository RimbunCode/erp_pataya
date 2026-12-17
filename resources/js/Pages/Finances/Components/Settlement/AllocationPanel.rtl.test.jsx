import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

// Panel alokasi pada halaman detail (Finance Fase 4, Task 10): baris, jurnal,
// selisih kurs, aksi uang muka/kredit, dan pembalikan. jsdom tidak menghitung layout:
// tes lebar hanya memeriksa kelas wadah gulir; bukti visualnya verifikasi browser 17 Desember 2026.

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

let pageProps;
const routerPost = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => ({ props: pageProps }),
  Deferred: ({ children }) => children,
  router: { post: (...args) => routerPost(...args) },
}));

const axiosGet = vi.fn();
vi.mock("axios", () => ({
  default: { get: (...args) => axiosGet(...args), post: vi.fn() },
}));

vi.mock("@/lib/gooeyToast", () => ({ gooeyToast: { error: vi.fn() } }));
vi.mock("@/Pages/Core/FormPage", () => ({
  FormPageContent: ({ title, children }) => (
    <section>
      <h3>{title}</h3>
      {children}
    </section>
  ),
}));
vi.mock("@/Components/Link", () => ({
  default: ({ href, children }) => <a href={href}>{children}</a>,
}));
vi.mock("@/Components/NumberInput", () => ({
  default: ({ value, onValueChange, ...props }) => (
    <input
      aria-label={props["aria-label"]}
      value={value ?? ""}
      onChange={(event) => {
        // Tanda tangan asli: (float, { value: string mentah }).
        const raw = event.target.value;
        onValueChange?.(raw === "" ? null : Number(raw), { value: raw });
      }}
    />
  ),
}));

import AllocationPanel from "./AllocationPanel";

const row = (extra = {}) => ({
  id: "al-1",
  kind: "advance_application",
  status: "active",
  allocated_at: "2026-12-04",
  reversed_at: null,
  payment: { type: "paymentEntry", id: "pe-1", code: "PE-1" },
  source: null,
  target: { type: "salesInvoice", id: "si-1", code: "SI-1" },
  currency_code: "USD",
  payment_currency_code: "USD",
  allocated_amount: "600.0000",
  payment_amount: "600.0000",
  invoice_rate: "15500.00000000",
  payment_rate: "15600.00000000",
  realized_fx: "60000.0000",
  journal: { id: "jv-1", code: "JV-1" },
  can_reverse: true,
  ...extra,
});

const panel = (extra = {}) => ({
  forbidden: false,
  hidden: false,
  base_currency_code: "IDR",
  rows: [row()],
  total_realized_fx: "60000.0000",
  advance: {
    available: "400.0000",
    currency_code: "USD",
    payment_type: "receive",
    party_id: "cust-1",
  },
  journals: [
    {
      id: "jv-2",
      code: "JV-2",
      transaction_date: "2026-12-04",
      status: "posted",
    },
  ],
  ...extra,
});

const renderPanel = (documentType = "paymentEntry", documentId = "pe-1") =>
  render(
    <AllocationPanel documentType={documentType} documentId={documentId} />,
  );

beforeEach(() => {
  vi.clearAllMocks();
  pageProps = {
    preferences: { default_number_format: "#.###,##" },
    allocationPanelVisible: true,
    allocationPanel: panel(),
  };
  window.route = (name, params) =>
    params ? `/${name}/${JSON.stringify(params)}` : `/${name}`;
  axiosGet.mockResolvedValue({
    data: {
      base_currency: "IDR",
      total_outstanding_base: "700.0000",
      balance_base: null,
      truncated: false,
      documents: [
        {
          type: "salesInvoice",
          id: "si-2",
          code: "SI-2",
          date: "2026-12-01",
          currency_code: "USD",
          outstanding: "700.0000",
          outstanding_base: "700.0000",
          supported: true,
          requires_payment_amount: false,
        },
      ],
    },
  });
});

describe("AllocationPanel", () => {
  it("menampilkan alokasi, selisih kurs, dan jurnal", () => {
    renderPanel();

    const table = screen.getByRole("table");
    expect(
      within(table).getByRole("link", { name: "SI-1" }),
    ).toBeInTheDocument();
    expect(
      within(table).getByRole("link", { name: "JV-1" }),
    ).toBeInTheDocument();
    expect(table).toHaveTextContent("15500 / 15600");
    expect(table).toHaveTextContent("IDR 60.000,00");
    expect(screen.getByRole("link", { name: "JV-2" })).toBeInTheDocument();
  });

  it("membungkus tabel dalam wadah gulir mendatar agar pane sempit tidak melebar", () => {
    renderPanel();

    const scroller = screen.getByTestId("allocation-rows-scroll");
    expect(scroller).toHaveClass("overflow-x-auto", "min-w-0", "max-w-full");
    expect(within(scroller).getByRole("table")).toBeInTheDocument();
  });

  it("memakai uang muka ke faktur terbuka dan menampilkan galat barisnya", async () => {
    const user = userEvent.setup();
    routerPost.mockImplementation((_url, _data, options) =>
      options.onError({ "allocations.0.amount": "melebihi sisa uang muka" }),
    );
    renderPanel();

    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.advance.title",
      }),
    );
    await user.type(
      await screen.findByLabelText("finances.paymentAllocation.ui.amount SI-2"),
      "500",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.advance.submit",
      }),
    );

    expect(axiosGet).toHaveBeenCalledWith("/paymentAllocations.openDocuments", {
      params: { payment_type: "receive", party_id: "cust-1", currency: "USD" },
    });
    expect(routerPost).toHaveBeenCalledWith(
      '/paymentAllocations.applyAdvance/"pe-1"',
      { allocations: [{ id: "si-2", amount: "500", payment_amount: null }] },
      expect.any(Object),
    );
    expect(screen.getByText("melebihi sisa uang muka")).toBeInTheDocument();
  });

  const foreignDocuments = () =>
    axiosGet.mockResolvedValue({
      data: {
        base_currency: "IDR",
        total_outstanding_base: "15500000.0000",
        balance_base: null,
        truncated: false,
        documents: [
          {
            type: "salesInvoice",
            id: "si-3",
            code: "SI-3",
            date: "2026-12-01",
            currency_code: "USD",
            outstanding: "1000.0000",
            outstanding_base: "15500000.0000",
            supported: true,
            requires_payment_amount: true,
          },
        ],
      },
    });

  it("pengguna berizin mengisi alasan kurs tersirat dan alasannya dikirim pada baris berjumlah pembayaran", async () => {
    const user = userEvent.setup();
    foreignDocuments();
    pageProps.allocationPanel = panel({
      advance: {
        available: "20000000.0000",
        currency_code: "IDR",
        payment_type: "receive",
        party_id: "cust-1",
        can_override_rate: true,
      },
    });
    renderPanel();

    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.advance.title",
      }),
    );
    expect(
      screen.queryByRole("textbox", {
        name: "finances.paymentAllocation.ui.advance.override_reason",
      }),
    ).not.toBeInTheDocument();
    await user.type(
      await screen.findByLabelText("finances.paymentAllocation.ui.amount SI-3"),
      "1000",
    );
    await user.type(
      screen.getByLabelText(
        "finances.paymentAllocation.ui.payment_amount SI-3",
      ),
      "14000000",
    );
    await user.type(
      await screen.findByRole("textbox", {
        name: "finances.paymentAllocation.ui.advance.override_reason",
      }),
      "Potongan disepakati",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.advance.submit",
      }),
    );

    expect(routerPost).toHaveBeenCalledWith(
      '/paymentAllocations.applyAdvance/"pe-1"',
      {
        allocations: [
          {
            id: "si-3",
            amount: "1000",
            payment_amount: "14000000",
            override_reason: "Potongan disepakati",
          },
        ],
      },
      expect.any(Object),
    );
  });

  it("pengguna tanpa izin mengganti kurs tidak melihat isian alasan", async () => {
    const user = userEvent.setup();
    foreignDocuments();
    pageProps.allocationPanel = panel({
      advance: {
        available: "20000000.0000",
        currency_code: "IDR",
        payment_type: "receive",
        party_id: "cust-1",
        can_override_rate: false,
      },
    });
    renderPanel();

    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.advance.title",
      }),
    );
    await user.type(
      await screen.findByLabelText("finances.paymentAllocation.ui.amount SI-3"),
      "1000",
    );
    await user.type(
      screen.getByLabelText(
        "finances.paymentAllocation.ui.payment_amount SI-3",
      ),
      "14000000",
    );

    expect(
      screen.queryByRole("textbox", {
        name: "finances.paymentAllocation.ui.advance.override_reason",
      }),
    ).not.toBeInTheDocument();
  });
  it("memakai kredit retur lewat endpoint kredit", async () => {
    const user = userEvent.setup();
    pageProps.allocationPanel = panel({
      rows: [],
      advance: undefined,
      journals: undefined,
      credit: { available: "200.0000", currency_code: "USD" },
    });
    renderPanel("salesInvoice", "ret-1");

    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.credit.title",
      }),
    );
    await user.click(
      await screen.findByRole("button", {
        name: "finances.paymentAllocation.ui.fill SI-2",
      }),
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.credit.submit",
      }),
    );

    const target = JSON.stringify({ type: "salesInvoice", document: "ret-1" });
    expect(axiosGet).toHaveBeenCalledWith(
      `/paymentAllocations.openCreditTargets/${target}`,
      { params: {} },
    );
    expect(routerPost.mock.calls[0][0]).toBe(
      `/paymentAllocations.allocateCredit/${target}`,
    );
  });

  it("membalik alokasi hanya sesudah dikonfirmasi", async () => {
    const user = userEvent.setup();
    renderPanel();

    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.panel.reverse SI-1",
      }),
    );
    expect(routerPost).not.toHaveBeenCalled();
    await user.click(
      within(screen.getByRole("alertdialog")).getByRole("button", {
        name: "finances.paymentAllocation.ui.panel.reverse",
      }),
    );

    expect(routerPost.mock.calls[0][0]).toBe(
      '/paymentAllocations.reverse/"al-1"',
    );
  });

  it("tidak menampilkan aksi yang tidak diberikan server", () => {
    pageProps.allocationPanel = panel({
      rows: [row({ can_reverse: false, journal: null })],
      advance: null,
      journals: null,
      hidden: true,
    });
    renderPanel();

    expect(screen.queryByRole("button")).not.toBeInTheDocument();
    expect(
      screen.getByText("finances.paymentAllocation.ui.panel.hidden"),
    ).toBeInTheDocument();
  });

  it("tidak merender apa pun bila server tidak mendaftarkan panel", () => {
    pageProps = { preferences: {}, allocationPanelVisible: false };
    const { container } = renderPanel();

    expect(container).toBeEmptyDOMElement();
  });

  it("menjelaskan bila tidak berizin", () => {
    pageProps.allocationPanel = { forbidden: true };
    renderPanel();

    expect(
      screen.getByText("finances.paymentAllocation.ui.forbidden"),
    ).toBeInTheDocument();
    expect(screen.queryByRole("table")).not.toBeInTheDocument();
  });
});
