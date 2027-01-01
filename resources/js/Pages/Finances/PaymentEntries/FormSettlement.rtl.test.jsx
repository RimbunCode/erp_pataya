import { beforeEach, describe, expect, it, vi } from "vitest";
import { render as rtlRender, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

// Isian alokasi Payment Entry selagi sakelar pelunasan nyala (Finance Fase 4,
// Task 10): banyak baris, uang muka, galat sisa dari server, override kurs, dan
// kurs tidak ditemukan. Jalur sakelar mati ada di Form.rtl.test.jsx.

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

let pageProps;
vi.mock("@inertiajs/react", () => ({
  usePage: () => ({ props: pageProps }),
}));

const axiosGet = vi.fn();
const axiosPost = vi.fn();
vi.mock("axios", () => ({
  default: {
    get: (...args) => axiosGet(...args),
    post: (...args) => axiosPost(...args),
  },
}));

vi.mock("@/lib/gooeyToast", () => ({ gooeyToast: { success: vi.fn() } }));

// Isian form disimpan di state sungguhan agar alur ketik -> setData -> render
// dapat diuji tanpa FormPage asli.
const form = vi.hoisted(() => ({ initial: {}, current: null, errors: {} }));
vi.mock("@/Pages/Core/formPageContext", async (importOriginal) => ({
  ...(await importOriginal()),
  useFormPageMeta: () => ({ errors: form.errors }),
}));
vi.mock("@/Pages/Core/FormPage", async () => {
  const React = await import("react");
  return {
    FormPageContent: ({ title, children }) => (
      <section>
        {title && <h3>{title}</h3>}
        {children}
      </section>
    ),
    FormPageContentTitle: ({ children }) => <h3>{children}</h3>,
    useFormPage: () => {
      const [data, set] = React.useState(form.initial);
      const setData = React.useCallback((key, value) => {
        set((previous) =>
          typeof key === "function"
            ? key(previous)
            : { ...previous, [key]: value },
        );
      }, []);
      form.current = data;
      return { data, setData, defaultData: {} };
    },
    useFormPageMeta: () => ({ errors: form.errors }),
    FormPageContext: React.createContext(),
  };
});

const stub = vi.hoisted(() => (name) => ({
  default: ({ value, readOnly, disabled }) => (
    <button type="button" data-testid={name} disabled={readOnly || disabled}>
      {value?.id ?? value?.code ?? "none"}
    </button>
  ),
}));
vi.mock("@/Pages/Core/CurrencyLinkModel", () => stub("currency-link"));
vi.mock("@/Pages/Finances/Accounts/AccountLinkModel", () =>
  stub("account-link"),
);
vi.mock("@/Pages/Sales/Customers/CustomerLinkModel", () =>
  stub("customer-link"),
);
vi.mock("@/Pages/Purchase/Suppliers/SupplierLinkModel", () =>
  stub("supplier-link"),
);
vi.mock("../PaymentMethods/PaymentMethodLinkModel", () =>
  stub("payment-method-link"),
);
vi.mock("@/Components/LinkModel", () => stub("paymentable-link"));
vi.mock("@/Components/DatetimePicker", () => ({ default: () => null }));
vi.mock("@/Components/FormTable", () => ({ default: () => null }));
vi.mock("@/Components/Link", () => ({
  default: ({ href, children }) => <a href={href}>{children}</a>,
}));
vi.mock("@/Components/NumberInput", () => ({
  default: ({ value, onValueChange, readOnly, disabled, ...props }) => (
    <input
      aria-label={props["aria-label"] ?? "number"}
      readOnly={readOnly}
      disabled={disabled}
      value={value ?? ""}
      onChange={(event) => {
        // Tanda tangan asli: (float, { value: string mentah }).
        const raw = event.target.value;
        onValueChange?.(raw === "" ? null : Number(raw), { value: raw });
      }}
    />
  ),
}));

import { TooltipProvider } from "@/Components/ui/tooltip";
import Form from "./Form";

// Di aplikasi provider ini datang dari MasterLayout.
const render = (ui) => rtlRender(<TooltipProvider>{ui}</TooltipProvider>);

const document = (id, extra = {}) => ({
  type: "salesInvoice",
  id,
  code: id.toUpperCase(),
  date: "2026-12-01",
  currency_code: "IDR",
  outstanding: "700.0000",
  outstanding_base: "700.0000",
  supported: true,
  requires_payment_amount: false,
  ...extra,
});

const openDocuments = {
  base_currency: "IDR",
  documents: [document("si-1"), document("si-2")],
  total_outstanding_base: "1400.0000",
  balance_base: "900.0000",
  truncated: false,
};

const preview = (extra = {}) => ({
  enabled: true,
  rate: { error: null, exchange_rate: "1", exchange_rate_source: null },
  rows: [],
  summary: null,
  errors: {},
  ...extra,
});

const payment = (extra = {}) => ({
  payment_type: "receive",
  party_type: "customer",
  partyable: { id: "cust-1" },
  currency: { code: "IDR" },
  paid_amount: 1000,
  ...extra,
});

beforeEach(() => {
  vi.clearAllMocks();
  form.errors = {};
  form.initial = payment();
  pageProps = {
    preferences: {
      default_currency_id: "IDR",
      default_number_format: "#.###,##",
    },
    paymentSettings: {
      allocationEnabled: true,
      canAllocate: true,
      canPreview: true,
      canOverrideRate: true,
      canManageRates: true,
    },
  };
  window.route = (name) => `/${name}`;
  axiosGet.mockResolvedValue({ data: openDocuments });
  axiosPost.mockResolvedValue({ data: preview() });
});

// Catatan: `Checkbox` proyek memakai role "forminput", bukan "checkbox".
const lastPreviewPayload = () => axiosPost.mock.calls.at(-1)?.[1];

describe("Form (PaymentEntries) dengan sakelar pelunasan nyala", () => {
  it("mengisi beberapa faktur dan mengirimnya untuk pratinjau", async () => {
    const user = userEvent.setup();
    render(<Form />);

    await user.type(
      await screen.findByLabelText("finances.paymentAllocation.ui.amount SI-1"),
      "300",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.paymentAllocation.ui.fill SI-2",
      }),
    );

    expect(
      form.current.allocations.map((line) => [line.id, line.amount]),
    ).toEqual([
      ["si-1", "300"],
      ["si-2", "700"],
    ]);
    expect(axiosGet).toHaveBeenCalledWith("/paymentAllocations.openDocuments", {
      params: {
        payment_type: "receive",
        party_id: "cust-1",
        currency: "IDR",
        across_branches: 1,
      },
    });
    await waitFor(
      () =>
        expect(lastPreviewPayload()?.allocations).toEqual([
          { id: "si-1", amount: "300", payment_amount: null },
          { id: "si-2", amount: "700", payment_amount: null },
        ]),
      { timeout: 3000 },
    );
    expect(screen.getByText("IDR 1.400,00")).toBeInTheDocument();
  });

  it("menampilkan sisa yang menjadi uang muka dari ringkasan server", async () => {
    axiosPost.mockResolvedValue({
      data: preview({
        summary: {
          paid: "1000.0000",
          allocated: "0.0000",
          unallocated: "1000.0000",
          unallocated_base: "1000.00",
          treatment: "advance",
          total_realized_fx: "0.0000",
        },
      }),
    });
    render(<Form />);

    expect(
      await screen.findByText(
        "finances.paymentAllocation.ui.summary.treatment.advance",
        {},
        { timeout: 3000 },
      ),
    ).toBeInTheDocument();
  });

  it("menampilkan galat sisa dari server pada barisnya", async () => {
    form.initial = payment({
      allocations: [{ id: "si-2", code: "SI-2", amount: 800 }],
    });
    axiosPost.mockResolvedValue({
      data: preview({
        errors: { "allocations.0.amount": "melebihi sisa tagihan" },
      }),
    });
    render(<Form />);

    const message = await screen.findByText(
      "melebihi sisa tagihan",
      {},
      { timeout: 3000 },
    );
    expect(message.closest("tr")).toHaveTextContent("SI-2");
    expect(screen.getAllByText("melebihi sisa tagihan")).toHaveLength(1);
  });

  it("kurs tersirat di luar toleransi pada pembayaran mata uang dasar meminta alasan dan mengisinya ke form", async () => {
    const user = userEvent.setup();
    form.initial = payment({
      allocations: [{ id: "si-1", code: "SI-1", amount: 700 }],
    });
    axiosPost.mockResolvedValue({
      data: preview({ implied_rate: { deviates: true, tolerance: "2" } }),
    });
    render(<Form />);

    expect(
      await screen.findByText(
        "finances.paymentAllocation.ui.rate.implied_notice",
        {},
        { timeout: 3000 },
      ),
    ).toBeInTheDocument();
    await user.type(
      screen.getByRole("textbox", {
        name: "finances.paymentEntry.columns.exchange_rate_override_reason",
      }),
      "Potongan disepakati",
    );

    expect(form.current.exchange_rate_override_reason).toBe(
      "Potongan disepakati",
    );
  });

  it("pemberitahuan penyimpangan hilang saat jumlah dibetulkan walau alasan masih terisi", async () => {
    form.initial = payment({
      allocations: [{ id: "si-1", code: "SI-1", amount: 700 }],
      exchange_rate_override_reason: "Potongan disepakati",
    });
    render(<Form />);

    await screen.findByLabelText("finances.paymentAllocation.ui.amount SI-1");
    expect(
      screen.queryByText("finances.paymentAllocation.ui.rate.implied_notice"),
    ).not.toBeInTheDocument();
    expect(
      screen.getByRole("textbox", {
        name: "finances.paymentEntry.columns.exchange_rate_override_reason",
      }),
    ).toBeInTheDocument();
  });
  it("tanpa penyimpangan kurs tersirat isian alasan tidak ditampilkan pada pembayaran mata uang dasar", async () => {
    form.initial = payment({
      allocations: [{ id: "si-1", code: "SI-1", amount: 700 }],
    });
    render(<Form />);

    await screen.findByLabelText("finances.paymentAllocation.ui.amount SI-1");
    expect(
      screen.queryByRole("textbox", {
        name: "finances.paymentEntry.columns.exchange_rate_override_reason",
      }),
    ).not.toBeInTheDocument();
  });
  it("override kurs mengirim kurs ketikan beserta alasan, dan melepasnya kembali ke master", async () => {
    const user = userEvent.setup();
    form.initial = payment({ currency: { code: "USD" } });
    axiosPost.mockResolvedValue({
      data: preview({
        rate: {
          error: null,
          exchange_rate: "15600.00000000",
          exchange_rate_type: "transaction",
          exchange_rate_date: "2026-12-04",
          exchange_rate_source: "manual",
        },
      }),
    });
    render(<Form />);
    await screen.findByText("15600", {}, { timeout: 3000 });

    await user.click(
      screen.getByRole("checkbox", {
        name: "finances.paymentAllocation.ui.rate.override",
      }),
    );
    await user.type(
      screen.getByRole("textbox", {
        name: "finances.paymentEntry.columns.exchange_rate_override_reason",
      }),
      "Kurs bank",
    );

    expect(form.current.exchange_rate).toBe("15600.00000000");
    expect(form.current.exchange_rate_override_reason).toBe("Kurs bank");

    await user.click(
      screen.getByRole("checkbox", {
        name: "finances.paymentAllocation.ui.rate.override",
      }),
    );
    expect(form.current.exchange_rate).toBeNull();
    expect(form.current.exchange_rate_override_reason).toBeNull();
  });

  it("draft berkurs ketikan membuka isian alasan bagi pengguna berizin", () => {
    // Draft lama tanpa alasan harus disimpan ulang pengguna berizin, jadi isian
    // alasannya tidak boleh tersembunyi.
    form.initial = payment({
      currency: { code: "USD" },
      exchange_rate: 9000,
      exchange_rate_source: "manual_input",
    });
    render(<Form />);

    expect(
      screen.getByRole("textbox", {
        name: "finances.paymentEntry.columns.exchange_rate_override_reason",
      }),
    ).toBeInTheDocument();
    expect(form.current.exchange_rate).toBe(9000);
  });

  it("menjelaskan kurs yang tidak ditemukan dan menautkan ke halaman Kurs", async () => {
    form.initial = payment({ currency: { code: "EUR" } });
    pageProps.paymentSettings.canOverrideRate = false;
    axiosPost.mockResolvedValue({
      data: preview({
        rate: { error: "Kurs EUR tidak ditemukan" },
        errors: { exchange_rate: "Kurs EUR tidak ditemukan" },
      }),
    });
    render(<Form />);

    expect(
      await screen.findByText(
        "Kurs EUR tidak ditemukan",
        {},
        { timeout: 3000 },
      ),
    ).toBeInTheDocument();
    expect(screen.getAllByText("Kurs EUR tidak ditemukan")).toHaveLength(1);
    expect(
      screen.getByRole("link", {
        name: "finances.paymentAllocation.ui.rate.manage",
      }),
    ).toHaveAttribute("href", "/exchangeRates.index");
    expect(
      screen.queryByText("finances.paymentAllocation.ui.rate.override"),
    ).not.toBeInTheDocument();
  });

  it("menampilkan galat cabang pembayaran pada transfer internal", () => {
    form.initial = payment({ payment_type: "internal_transfer" });
    form.errors = { payment_type: "Cabang pembayaran tidak boleh diakses" };
    render(<Form />);

    expect(
      screen.getByText("Cabang pembayaran tidak boleh diakses"),
    ).toBeInTheDocument();
    expect(screen.queryByTestId("paymentable-link")).not.toBeInTheDocument();
    // Transfer internal memilih akun asal dan tujuan, bukan dokumen yang dibayar.
    expect(screen.getAllByTestId("account-link")).toHaveLength(2);
  });

  it("pihak dan mata uang dapat dipilih tanpa dokumen", () => {
    render(<Form />);

    expect(screen.getByTestId("customer-link")).toBeEnabled();
    expect(screen.getByTestId("currency-link")).toBeEnabled();
  });

  it("tanpa izin alokasi tidak meminta tagihan terbuka", () => {
    pageProps.paymentSettings.canAllocate = false;
    pageProps.paymentSettings.canPreview = false;
    render(<Form />);

    expect(
      screen.getByText("finances.paymentAllocation.ui.forbidden"),
    ).toBeInTheDocument();
    expect(axiosGet).not.toHaveBeenCalled();
    expect(axiosPost).not.toHaveBeenCalled();
  });

  it("sakelar mati tidak menampilkan isian alokasi", () => {
    pageProps.paymentSettings = { allocationEnabled: false };
    render(<Form />);

    expect(
      screen.queryByText("finances.paymentAllocation.ui.title"),
    ).not.toBeInTheDocument();
    expect(screen.getByTestId("customer-link")).toBeDisabled();
    expect(screen.getByTestId("currency-link")).toBeDisabled();
    expect(axiosGet).not.toHaveBeenCalled();
    expect(axiosPost).not.toHaveBeenCalled();
  });
});
