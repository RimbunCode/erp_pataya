import { describe, expect, it, vi, beforeEach } from "vitest";
import { render as rtlRender, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

// ============================================================================
// Form.jsx (PaymentEntries, 539 baris) adalah halaman form transaksi Payment
// Entry (pembayaran/pelunasan invoice, alokasi ke satu/banyak payment
// schedule invoice). Dibungkus <FormPageContent>/useFormPage dari @/Pages/
// Core/FormPage (sudah ada test granular sendiri) dan meng-compose banyak
// child LinkModel berat (910+ baris) yang bukan concern file ini.
//
// Strategi: stub semua LinkModel/DatetimePicker/NumberInput/FormTable
// (generik atau sudah punya test sendiri). Select (payment_type/party_type/
// discount_type) TIDAK distub -- itu jalur satu-satunya untuk memicu logic
// UNIK Form.jsx ini via interaksi user nyata. Fokus test:
//   - getAmountPayment: total outstanding_amount payment_schedules yang
//     "due" (index 0 selalu ikut, index>0 hanya jika due_date <= now, baris
//     outstanding_amount<=0 tidak ikut).
//   - selectPayment: klik tombol "select" pada baris payment schedule ->
//     mengisi paid_amount (kumulatif s.d. index) dan payment_method. Akun
//     (account_paid_from/account_paid_to) TIDAK diisi: ditentukan engine
//     (Q-P2-23).
//   - Transform payment_type -> party_type (receive->customer, pay->
//     supplier, internal_transfer->null) + reset payment_method saat
//     payment_type berubah.
//   - Transform memilih paymentable (invoice) -> currency, exchange_rate,
//     partyable, paid_amount (dari getAmountPayment), payment_method; akun
//     tidak diisi dari invoice/payment method (Q-P2-23).
//   - Visibilitas conditional: field payment_method/party detail/FormTable
//     payment schedules/exchange_rate hanya muncul sesuai payment_type &
//     currency vs default_currency_id.
// ============================================================================

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

const usePageMock = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
}));

const toastSuccess = vi.fn();
vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: { success: (...a) => toastSuccess(...a) },
}));

// useFormPage dikendalikan lewat state module-level `formPageState` supaya
// tiap test bisa menyuntik data/setData berbeda tanpa render FormPage asli
// (orchestrator context/useForm/route yang bukan concern file ini).
// FormPageContent disederhanakan jadi <div> passthrough. FormPageContext
// dibiarkan context React sungguhan (dipakai FormInput internal via
// useCanUpdate & useFormPageMeta) supaya tidak error walau tanpa provider.
let formPageState;
vi.mock("@/Pages/Core/FormPage", async () => {
  const React = await import("react");
  return {
    FormPageContent: ({ title, children }) => (
      <div>
        {title && <h3>{title}</h3>}
        {children}
      </div>
    ),
    FormPageContentTitle: ({ children, ...props }) => (
      <div {...props}>{children}</div>
    ),
    useFormPage: () => formPageState,
    useFormPageMeta: () => undefined,
    FormPageContext: React.createContext(),
  };
});

// Semua LinkModel (dialog CRUD berat, Popover) di-stub jadi tombol sederhana
// yang memanggil onValueChange dengan payload tetap dari
// globalThis.__linkModelPayloads -- cukup untuk menguji Form.jsx meneruskan
// transform yang benar, tanpa merender internal LinkModel (bukan concern
// file ini, AccountLinkModel/CurrencyLinkModel/dst semuanya wrapper tipis
// dari Components/LinkModel.jsx 910 baris).
function makeLinkModelStub(testId) {
  return function LinkModelStub({ value, onValueChange, disabled, filters }) {
    return (
      <button
        type="button"
        data-testid={testId}
        data-filters={filters ? JSON.stringify(filters) : undefined}
        disabled={disabled}
        onClick={() =>
          onValueChange?.(globalThis.__linkModelPayloads?.[testId])
        }
      >
        {testId}:{value?.id ?? value?.name ?? "none"}
      </button>
    );
  };
}

vi.mock("../Accounts/AccountLinkModel", () => ({
  default: makeLinkModelStub("account-link"),
}));
vi.mock("@/Pages/Core/CurrencyLinkModel", () => ({
  default: makeLinkModelStub("currency-link"),
}));
vi.mock("@/Pages/Sales/Customers/CustomerLinkModel", () => ({
  default: makeLinkModelStub("customer-link"),
}));
vi.mock("@/Pages/Purchase/Suppliers/SupplierLinkModel", () => ({
  default: makeLinkModelStub("supplier-link"),
}));
vi.mock("../PaymentMethods/PaymentMethodLinkModel", () => ({
  default: makeLinkModelStub("payment-method-link"),
}));
const paymentablePropsSpy = vi.fn();
vi.mock("@/Components/LinkModel", () => {
  const Stub = makeLinkModelStub("paymentable-link");
  return {
    default: (props) => {
      paymentablePropsSpy(props);
      return <Stub {...props} />;
    },
  };
});

vi.mock("@/Components/DatetimePicker", () => ({
  default: ({ value, onValueChange, name }) => (
    <input
      aria-label={name ?? "datetime"}
      type="text"
      value={value ? new Date(value).toISOString() : ""}
      onChange={(e) => {
        const v = e.target.value;
        onValueChange?.(v ? new Date(v) : null);
      }}
    />
  ),
}));

// NumberInput sudah punya test sendiri (Components/NumberInput/index.rtl.
// test.jsx) -- distub jadi input number polos, cukup teruskan value &
// onValueChange apa adanya.
vi.mock("@/Components/NumberInput", () => ({
  default: ({ value, onValueChange, currencyCode, disabled, ...props }) => (
    <input
      type="text"
      data-currency={currencyCode}
      disabled={disabled}
      value={value ?? ""}
      onChange={(e) => onValueChange?.(Number(e.target.value))}
      {...props}
    />
  ),
}));

vi.mock("@/Components/ui/textarea", () => ({
  Textarea: ({ value, onChange, ...props }) => (
    <textarea value={value ?? ""} onChange={onChange} {...props} />
  ),
}));

// FormTable (2074+ baris, generik reusable, punya test sendiri) -- distub
// sebagai capture-props sederhana yang tetap merender tombol actions() per
// baris `value` supaya selectPayment() (logic UNIK Form.jsx ini) bisa diuji
// end-to-end tanpa merender mekanisme tabel FormTable sungguhan.
const formTablePropsSpy = vi.fn();
vi.mock("@/Components/FormTable", () => ({
  default: (props) => {
    formTablePropsSpy(props);
    const rows = props.value ?? [];
    return (
      <div data-testid="form-table-stub">
        {rows.map((row, index) => (
          <div key={row.id ?? index} data-testid={`row-${index}`}>
            {props.actions?.({ row, index })}
          </div>
        ))}
      </div>
    );
  },
}));

import Form from "./Form";
import { TooltipProvider } from "@/Components/ui/tooltip";

// Select (payment_type/party_type/discount_type) & FormInput bawa <Tooltip>
// internal tanpa provider sendiri.
const render = (ui) => rtlRender(<TooltipProvider>{ui}</TooltipProvider>);

function makeFormPageState(overrides = {}) {
  return {
    data: { ...overrides.data },
    defaultData: overrides.defaultData ?? {},
    setData: overrides.setData ?? vi.fn(),
  };
}

describe("PaymentEntries Form", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    globalThis.__linkModelPayloads = {};
    usePageMock.mockReturnValue({
      props: { preferences: { default_currency_id: "idr" } },
    });
    formPageState = makeFormPageState();
  });

  it("merender tanpa error saat data kosong (mode create)", () => {
    expect(() => render(<Form />)).not.toThrow();
  });

  describe("isian sisa pada transfer internal (draft lama atau draft lokal)", () => {
    it("draft internal_transfer yang masih berisi pihak/dokumen dibersihkan saat dimuat", () => {
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: {
          payment_type: "internal_transfer",
          party_type: "customer",
          partyable: { id: "c1" },
          paymentable: { id: "i1" },
        },
      });
      render(<Form />);

      expect(setData).toHaveBeenCalledTimes(1);
      const updater = setData.mock.calls[0][0];
      expect(
        updater({ payment_type: "internal_transfer", notes: "x" }),
      ).toEqual({
        payment_type: "internal_transfer",
        notes: "x",
        party_type: null,
        partyable: null,
        paymentable: null,
      });
    });

    it.each([
      ["transfer internal bersih", { payment_type: "internal_transfer" }, {}],
      [
        "receive berisi pihak",
        {
          payment_type: "receive",
          party_type: "customer",
          partyable: { id: "c1" },
          paymentable: { id: "i1" },
        },
        {},
      ],
      [
        "dokumen yang sudah diajukan (hanya baca)",
        { payment_type: "internal_transfer", partyable: { id: "c1" } },
        { submitted_at: "2026-12-03" },
      ],
    ])("%s: tidak ada pembersihan", (_name, data, defaultData) => {
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData, data, defaultData });
      render(<Form />);

      expect(setData).not.toHaveBeenCalled();
    });
  });

  describe("pemberitahuan pembersihan draft transfer internal lama", () => {
    const notice = "finances.paymentEntry.transfer_leftover_cleared";
    const leftover = {
      payment_type: "internal_transfer",
      party_type: "customer",
      partyable: { id: "c1" },
      paymentable: { id: "i1" },
    };
    const cleared = {
      payment_type: "internal_transfer",
      party_type: null,
      partyable: null,
      paymentable: null,
    };

    it.each([
      ["sebelum dibersihkan", leftover],
      ["sesudah dibersihkan, belum disimpan", cleared],
    ])("draft tersimpan yang berisi sisa, %s: tampil", (_name, data) => {
      formPageState = makeFormPageState({ data, defaultData: leftover });
      render(<Form />);

      expect(screen.getByText(notice)).toBeInTheDocument();
    });

    it.each([
      ["draft transfer bersih (juga sesudah disimpan)", cleared, cleared],
      ["mode create", { payment_type: "internal_transfer" }, {}],
      [
        "draft receive yang diganti pengguna menjadi transfer",
        cleared,
        { ...leftover, payment_type: "receive" },
      ],
      [
        "draft lama yang diganti pengguna menjadi receive",
        { payment_type: "receive" },
        leftover,
      ],
      [
        "dokumen yang sudah diajukan",
        leftover,
        { ...leftover, submitted_at: "2026-12-03" },
      ],
    ])("%s: tidak tampil", (_name, data, defaultData) => {
      formPageState = makeFormPageState({ data, defaultData });
      render(<Form />);

      expect(screen.queryByText(notice)).not.toBeInTheDocument();
    });
  });

  describe("memilih payment_type (Select asli)", () => {
    it("memilih 'Receive' mengisi party_type='customer' via setData functional updater", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData });
      render(<Form />);

      // Select.jsx menampilkan nilai terpilih di dalam <input readOnly
      // value="..."> (bukan text node polos) -- ambil trigger lewat id
      // FormInput ("_r_19_" dst tidak stabil, jadi query by role combobox-
      // like/textbox pada urutan render: payment_type adalah Select kedua
      // setelah date). Opsi dropdown berupa text node sungguhan (CommandItem).
      const triggers = document.querySelectorAll("[cmdk-root] input");
      const trigger = triggers[0];
      await user.click(trigger);
      await user.click(
        await screen.findByText(
          "finances.paymentEntry.columns.payment_type.options.receive",
        ),
      );

      expect(setData).toHaveBeenCalled();
      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ payment_type: undefined, payment_method: null });
      expect(result.payment_type).toBe("receive");
      expect(result.party_type).toBe("customer");
    });

    it("memilih 'Pay' mengisi party_type='supplier'", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData });
      render(<Form />);

      const trigger = document.querySelectorAll("[cmdk-root] input")[0];
      await user.click(trigger);
      await user.click(
        await screen.findByText(
          "finances.paymentEntry.columns.payment_type.options.pay",
        ),
      );

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ payment_type: undefined, payment_method: null });
      expect(result.party_type).toBe("supplier");
    });

    it("memilih 'internal_transfer' mengosongkan party_type (null)", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData });
      render(<Form />);

      const trigger = document.querySelectorAll("[cmdk-root] input")[0];
      await user.click(trigger);
      await user.click(
        await screen.findByText(
          "finances.paymentEntry.columns.payment_type.options.internal_transfer",
        ),
      );

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ payment_type: undefined, payment_method: null });
      expect(result.party_type).toBeNull();
    });

    it("memilih 'internal_transfer' juga membuang pihak dan dokumen sisa dari jenis sebelumnya", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData });
      render(<Form />);

      const trigger = document.querySelectorAll("[cmdk-root] input")[0];
      await user.click(trigger);
      await user.click(
        await screen.findByText(
          "finances.paymentEntry.columns.payment_type.options.internal_transfer",
        ),
      );

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        payment_type: "receive",
        party_type: "customer",
        partyable: { id: "c1" },
        paymentable: { id: "i1" },
      });
      expect(result.payment_type).toBe("internal_transfer");
      expect(result.party_type).toBeNull();
      expect(result.partyable).toBeNull();
      expect(result.paymentable).toBeNull();
    });

    it("memilih 'receive' atau 'pay' tidak menyentuh partyable dan paymentable", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData });
      render(<Form />);

      const trigger = document.querySelectorAll("[cmdk-root] input")[0];
      await user.click(trigger);
      await user.click(
        await screen.findByText(
          "finances.paymentEntry.columns.payment_type.options.pay",
        ),
      );

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        partyable: { id: "s1" },
        paymentable: { id: "i1" },
      });
      expect(result.partyable).toEqual({ id: "s1" });
      expect(result.paymentable).toEqual({ id: "i1" });
    });

    it("mengganti payment_type yang sudah berbeda dari sebelumnya mereset payment_method ke null", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "pay" },
      });
      render(<Form />);

      const trigger = document.querySelectorAll("[cmdk-root] input")[0];
      await user.click(trigger);
      await user.click(
        await screen.findByText(
          "finances.paymentEntry.columns.payment_type.options.receive",
        ),
      );

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        payment_type: "pay",
        payment_method: { id: 1 },
      });
      expect(result.payment_method).toBeNull();
    });
  });

  describe("rincian jadwal faktur yang dibayar", () => {
    // Retur mengisi sebagian faktur tanpa uang, jadi nilai nota kredit ikut
    // ditampilkan agar jumlah, dibayar, kredit, dan sisa konsisten.
    const amountColumns = [
      "payment_amount",
      "paid_amount",
      "credited_amount",
      "outstanding_amount",
    ];

    const renderSchedules = () => {
      formPageState = makeFormPageState({
        data: {
          payment_type: "receive",
          party_type: "customer",
          currency: { code: "idr" },
          paymentable: {
            id: "i1",
            payment_schedules: [
              {
                id: "s1",
                payment_amount: 1000,
                paid_amount: 200,
                credited_amount: 300,
                outstanding_amount: 500,
              },
            ],
          },
        },
      });
      render(<Form />);

      return formTablePropsSpy.mock.calls.at(-1)[0].columns;
    };

    it("pencarian faktur meminta nilai nota kredit tiap jadwal", () => {
      renderSchedules();

      expect(paymentablePropsSpy.mock.calls.at(-1)[0].fields).toEqual(
        expect.arrayContaining(
          amountColumns.map((name) => `payment_schedules.${name}`),
        ),
      );
    });

    it("kotak faktur mencari di semua cabang yang dapat dijangkau (opt-in lookup)", () => {
      renderSchedules();

      expect(paymentablePropsSpy.mock.calls.at(-1)[0].includeGlobalBranch).toBe(
        true,
      );
    });

    it("tabel jadwal memuat jumlah, dibayar, nota kredit, dan sisa secara hanya baca", () => {
      const columns = renderSchedules().filter((column) =>
        amountColumns.includes(column.name),
      );

      expect(columns.map((column) => column.name)).toEqual(amountColumns);
      columns.forEach((column) => {
        expect(column.readOnly).toBe(true);
        expect(column.titleTrans).toBe(
          `finances.paymentSchedule.columns.${column.name}`,
        );
      });
    });

    it("sel nota kredit menampilkan nilainya dalam mata uang dokumen", () => {
      const column = renderSchedules().find(
        (item) => item.name === "credited_amount",
      );
      const { container } = rtlRender(
        column.cell({ data: 300, dataRow: {}, attributes: {} }),
      );

      expect(container.querySelector("input")).toHaveValue("300");
      expect(container.querySelector("input")).toHaveAttribute(
        "data-currency",
        "idr",
      );
    });
  });

  describe("getAmountPayment (via memilih paymentable)", () => {
    it("index 0 selalu ikut dijumlahkan walau due_date di masa depan", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      const futureDate = new Date(Date.now() + 1000 * 60 * 60 * 24 * 30);
      globalThis.__linkModelPayloads["paymentable-link"] = {
        id: 1,
        currency: { id: 1, code: "idr" },
        exchange_rate: 1,
        customer: { id: 5, name: "PT Sejahtera" },
        payment_schedules: [
          {
            outstanding_amount: 1000,
            due_date: futureDate,
            payment_method: {
              id: 1,
              name: "Transfer",
              default_account: { id: 10 },
            },
          },
        ],
      };

      render(<Form />);
      await user.click(screen.getByTestId("paymentable-link"));

      expect(setData).toHaveBeenCalled();
      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ party_type: "customer" });

      expect(result.paid_amount).toBe(1000);
      expect(result.payment_method).toEqual(
        expect.objectContaining({ id: 1, name: "Transfer" }),
      );
      // Akun ditentukan engine: tidak diisi dari default_account (Q-P2-23).
      expect(result).not.toHaveProperty("account_paid_to");
    });

    it("index > 0 hanya ikut dijumlahkan jika due_date sudah lewat (<= now)", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      const pastDate = new Date(Date.now() - 1000 * 60 * 60 * 24);
      const futureDate = new Date(Date.now() + 1000 * 60 * 60 * 24 * 30);
      globalThis.__linkModelPayloads["paymentable-link"] = {
        id: 2,
        currency: { id: 1, code: "idr" },
        exchange_rate: 1,
        customer: { id: 5 },
        payment_schedules: [
          { outstanding_amount: 500, due_date: pastDate, payment_method: null },
          { outstanding_amount: 300, due_date: pastDate, payment_method: null },
          {
            outstanding_amount: 200,
            due_date: futureDate,
            payment_method: null,
          },
        ],
      };

      render(<Form />);
      await user.click(screen.getByTestId("paymentable-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ party_type: "customer" });

      // Hanya index 0 (500) dan index 1 (300, due_date lewat) yang ikut;
      // index 2 (200, due_date di masa depan) TIDAK ikut -> total 800.
      expect(result.paid_amount).toBe(800);
    });

    it("outstanding_amount <= 0 pada suatu baris tidak ikut dijumlahkan", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      const pastDate = new Date(Date.now() - 1000 * 60 * 60 * 24);
      globalThis.__linkModelPayloads["paymentable-link"] = {
        id: 3,
        currency: { id: 1, code: "idr" },
        exchange_rate: 1,
        customer: { id: 5 },
        payment_schedules: [
          { outstanding_amount: 0, due_date: pastDate, payment_method: null },
          { outstanding_amount: 400, due_date: pastDate, payment_method: null },
        ],
      };

      render(<Form />);
      await user.click(screen.getByTestId("paymentable-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ party_type: "customer" });

      expect(result.paid_amount).toBe(400);
    });
  });

  describe("transform data saat memilih paymentable (invoice)", () => {
    it("party_type=customer: mengisi currency, exchange_rate, partyable dari customer, tanpa mengisi account_paid_from dari debit_account", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      globalThis.__linkModelPayloads["paymentable-link"] = {
        id: 10,
        currency: { id: 2, code: "usd" },
        exchange_rate: 15000,
        customer: { id: 7, name: "PT ABC" },
        debit_account: { id: 55 },
        payment_schedules: [],
      };

      render(<Form />);
      await user.click(screen.getByTestId("paymentable-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ party_type: "customer" });

      expect(result.currency).toEqual({ id: 2, code: "usd" });
      expect(result.exchange_rate).toBe(15000);
      expect(result.partyable).toEqual({ id: 7, name: "PT ABC" });
      expect(result).not.toHaveProperty("account_paid_from");
    });

    it("party_type=supplier: partyable dari supplier, tanpa mengisi account_paid_to dari credit_account", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "pay", party_type: "supplier" },
      });
      globalThis.__linkModelPayloads["paymentable-link"] = {
        id: 11,
        currency: { id: 1, code: "idr" },
        exchange_rate: 1,
        supplier: { id: 9, name: "Supplier X" },
        credit_account: { id: 66 },
        payment_schedules: [],
      };

      render(<Form />);
      await user.click(screen.getByTestId("paymentable-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ party_type: "supplier" });

      expect(result.partyable).toEqual({ id: 9, name: "Supplier X" });
      expect(result).not.toHaveProperty("account_paid_to");
    });

    it("exchange_rate kosong bila paymentable tidak membawa kurs, supaya server memakai tabel kurs", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      globalThis.__linkModelPayloads["paymentable-link"] = {
        id: 12,
        currency: { id: 1, code: "idr" },
        customer: { id: 1 },
        payment_schedules: [],
      };

      render(<Form />);
      await user.click(screen.getByTestId("paymentable-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ party_type: "customer" });
      expect(result.exchange_rate).toBeNull();
    });
  });

  describe("selectPayment (tombol select pada baris payment schedule)", () => {
    it("klik select pada index 0 mengisi paid_amount dari outstanding_amount baris itu saja", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: {
          payment_type: "receive",
          party_type: "customer",
          paymentable: {
            id: 1,
            payment_schedules: [
              {
                outstanding_amount: 700,
                payment_method: {
                  id: 3,
                  name: "Cash",
                  default_account: { id: 20 },
                },
              },
              { outstanding_amount: 300, payment_method: null },
            ],
          },
        },
      });

      render(<Form />);
      const row0 = screen.getByTestId("row-0");
      await user.click(row0.querySelector("button"));

      expect(setData).toHaveBeenCalled();
      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        party_type: "customer",
        paymentable: formPageState.data.paymentable,
      });

      expect(result.paid_amount).toBe(700);
      expect(result.payment_method).toEqual(
        expect.objectContaining({ id: 3, name: "Cash" }),
      );
      expect(result).not.toHaveProperty("account_paid_to");
      expect(toastSuccess).toHaveBeenCalledWith(
        "finances.paymentTermTemplate.alert.success",
      );
    });

    it("klik select pada index 1 mengakumulasi outstanding_amount index 0..1", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: {
          payment_type: "pay",
          party_type: "supplier",
          paymentable: {
            id: 1,
            payment_schedules: [
              { outstanding_amount: 700, payment_method: null },
              { outstanding_amount: 300, payment_method: null },
            ],
          },
        },
      });

      render(<Form />);
      const row1 = screen.getByTestId("row-1");
      await user.click(row1.querySelector("button"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        party_type: "supplier",
        paymentable: formPageState.data.paymentable,
      });

      expect(result.paid_amount).toBe(1000);
    });

    it("party_type=supplier: account_paid_from tidak diisi dari default_account payment_method terpilih", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: {
          payment_type: "pay",
          party_type: "supplier",
          paymentable: {
            id: 1,
            payment_schedules: [
              {
                outstanding_amount: 500,
                payment_method: {
                  id: 4,
                  name: "Transfer",
                  default_account: { id: 88 },
                },
              },
            ],
          },
        },
      });

      render(<Form />);
      const row0 = screen.getByTestId("row-0");
      await user.click(row0.querySelector("button"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        party_type: "supplier",
        paymentable: formPageState.data.paymentable,
      });

      expect(result).not.toHaveProperty("account_paid_from");
    });

    it("tombol select disabled saat baris outstanding_amount <= 0", () => {
      formPageState = makeFormPageState({
        data: {
          payment_type: "receive",
          party_type: "customer",
          paymentable: {
            id: 1,
            payment_schedules: [
              { outstanding_amount: 0, payment_method: null },
            ],
          },
        },
      });

      render(<Form />);
      const row0 = screen.getByTestId("row-0");
      expect(row0.querySelector("button")).toBeDisabled();
    });

    it("tombol select tidak dirender (actions null) saat dokumen sudah submitted (defaultData.submitted_at terisi)", () => {
      formPageState = makeFormPageState({
        defaultData: { submitted_at: "2026-01-01T00:00:00.000Z" },
        data: {
          payment_type: "receive",
          party_type: "customer",
          paymentable: {
            id: 1,
            payment_schedules: [
              { outstanding_amount: 500, payment_method: null },
            ],
          },
        },
      });

      render(<Form />);
      const row0 = screen.getByTestId("row-0");
      expect(row0.querySelector("button")).toBeNull();
    });
  });

  describe("visibilitas FormTable payment schedules & exchange_rate", () => {
    it("FormTable payment schedules tidak dirender bila paymentable belum dipilih", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "receive", party_type: "customer" },
      });
      render(<Form />);
      expect(screen.queryByTestId("form-table-stub")).not.toBeInTheDocument();
    });

    it("FormTable payment schedules dirender & menerima value=paymentable.payment_schedules bila paymentable sudah dipilih", () => {
      const schedules = [
        { id: 1, outstanding_amount: 100, payment_method: null },
      ];
      formPageState = makeFormPageState({
        data: {
          payment_type: "receive",
          party_type: "customer",
          paymentable: { id: 1, payment_schedules: schedules },
        },
      });
      render(<Form />);

      expect(screen.getByTestId("form-table-stub")).toBeInTheDocument();
      const props = formTablePropsSpy.mock.calls[0][0];
      expect(props.value).toBe(schedules);
      expect(props.readOnly).toBe(true);
      expect(props.name).toBe("paymentEntrySchedules");
    });

    it("exchange_rate FormInput tidak muncul bila currency.code sama dengan default_currency_id", () => {
      formPageState = makeFormPageState({
        data: {
          payment_type: "receive",
          party_type: "customer",
          paymentable: { id: 1, payment_schedules: [] },
          currency: { id: 1, code: "idr" },
        },
      });
      render(<Form />);
      expect(
        screen.queryByText("finances.paymentEntry.columns.exchange_rate"),
      ).not.toBeInTheDocument();
    });

    it("exchange_rate FormInput muncul bila currency.code berbeda dari default_currency_id", () => {
      formPageState = makeFormPageState({
        data: {
          payment_type: "receive",
          party_type: "customer",
          paymentable: { id: 1, payment_schedules: [] },
          currency: { id: 2, code: "usd" },
          exchange_rate: 15000,
        },
      });
      render(<Form />);
      expect(
        screen.getByText("finances.paymentEntry.columns.exchange_rate"),
      ).toBeInTheDocument();
    });

    it("field party_type/paymentable tidak dirender saat payment_type='internal_transfer'", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "internal_transfer" },
      });
      render(<Form />);
      expect(
        screen.queryByText("finances.paymentEntry.columns.party_type"),
      ).not.toBeInTheDocument();
      expect(screen.queryByTestId("paymentable-link")).not.toBeInTheDocument();
    });

    it("field payment_method (header) tidak dirender saat payment_type='internal_transfer'", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "internal_transfer" },
      });
      render(<Form />);
      expect(
        screen.queryByTestId("payment-method-link"),
      ).not.toBeInTheDocument();
    });

    it("akun asal dan tujuan dirender hanya saat payment_type='internal_transfer'", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "internal_transfer" },
      });
      const { unmount } = render(<Form />);
      expect(screen.getAllByTestId("account-link")).toHaveLength(2);
      expect(
        screen.getByText("finances.paymentEntry.transfer_account_from"),
      ).toBeInTheDocument();
      expect(
        screen.getByText("finances.paymentEntry.transfer_account_to"),
      ).toBeInTheDocument();
      unmount();

      formPageState = makeFormPageState({
        data: { payment_type: "receive", party_type: "customer" },
      });
      render(<Form />);
      expect(screen.queryByTestId("account-link")).not.toBeInTheDocument();
    });

    it("akun transfer tidak disaring menurut mata uang (tujuan boleh bermata uang lain, T-4a)", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "internal_transfer", currency: { code: "usd" } },
      });
      render(<Form />);
      for (const link of screen.getAllByTestId("account-link")) {
        expect(JSON.parse(link.dataset.filters)).not.toHaveProperty(
          "currency_code",
        );
      }
    });

    it("mengganti akun tujuan ke mata uang lain atau akun asal mengosongkan jumlah diterima", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      globalThis.__linkModelPayloads = {
        "account-link": { id: "x", currency_code: "eur" },
      };
      formPageState = makeFormPageState({
        setData,
        data: {
          payment_type: "internal_transfer",
          currency: { code: "idr" },
          account_paid_to: { id: "b", currency_code: "usd" },
          transfer_received_amount: 1000,
        },
      });
      render(<Form />);

      const [from, to] = screen.getAllByTestId("account-link");
      await user.click(to);
      await user.click(from);
      const [toUpdater, fromUpdater] = setData.mock.calls
        .map(([u]) => u)
        .filter((u) => typeof u === "function")
        .slice(-2);
      const prev = {
        account_paid_to: { id: "b", currency_code: "usd" },
        transfer_received_amount: 1000,
      };
      // Tujuan berganti ke EUR: dikosongkan. Tujuan berganti ke akun USD lain: dipertahankan.
      expect(toUpdater(prev).transfer_received_amount).toBeNull();
      globalThis.__linkModelPayloads = {
        "account-link": { id: "y", currency_code: "usd" },
      };
      await user.click(screen.getAllByTestId("account-link")[1]);
      const sameUpdater = setData.mock.calls.at(-1)[0];
      expect(sameUpdater(prev).transfer_received_amount).toBe(1000);
      // Akun asal berganti: selalu dikosongkan.
      expect(fromUpdater(prev).transfer_received_amount).toBeNull();
      delete globalThis.__linkModelPayloads;
    });

    it("memilih akun asal bermata uang USD mengisi mata uang pembayaran dan mengosongkan kurs", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      globalThis.__linkModelPayloads = {
        "account-link": { id: "a1", currency_code: "usd" },
      };
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "internal_transfer", exchange_rate: 15000 },
      });
      render(<Form />);

      await user.click(screen.getAllByTestId("account-link")[0]);
      const updater = setData.mock.calls
        .map(([u]) => u)
        .filter((u) => typeof u === "function")
        .at(-1);
      const result = updater({ payment_type: "internal_transfer" });
      expect(result.currency).toEqual({ code: "usd" });
      expect(result.exchange_rate).toBeNull();
      delete globalThis.__linkModelPayloads;
    });

    it("jumlah diterima muncul hanya bila mata uang akun tujuan berbeda dari mata uang pembayaran", () => {
      formPageState = makeFormPageState({
        data: {
          payment_type: "internal_transfer",
          currency: { code: "usd" },
          account_paid_to: { id: "b", currency_code: "idr" },
        },
      });
      const { unmount } = render(<Form />);
      expect(
        screen.getByText(
          "finances.paymentEntry.columns.transfer_received_amount",
        ),
      ).toBeInTheDocument();
      unmount();

      // Akun tujuan tanpa mata uang = dasar (idr) ; pembayaran idr: tanpa isian.
      formPageState = makeFormPageState({
        data: {
          payment_type: "internal_transfer",
          account_paid_to: { id: "b", currency_code: null },
        },
      });
      render(<Form />);
      expect(
        screen.queryByText(
          "finances.paymentEntry.columns.transfer_received_amount",
        ),
      ).not.toBeInTheDocument();
    });

    it("memilih akun asal dan tujuan mengisi account_paid_from dan account_paid_to", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      globalThis.__linkModelPayloads = { "account-link": { id: "a1" } };
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "internal_transfer" },
      });
      render(<Form />);

      const [from, to] = screen.getAllByTestId("account-link");
      await user.click(from);
      await user.click(to);

      const [fromUpdater, toUpdater] = setData.mock.calls
        .map(([updater]) => updater)
        .filter((updater) => typeof updater === "function")
        .slice(-2);
      expect(fromUpdater({}).account_paid_from).toEqual({ id: "a1" });
      expect(toUpdater({}).account_paid_to).toEqual({ id: "a1" });
      delete globalThis.__linkModelPayloads;
    });

    it("mengganti jenis dari internal_transfer membuang akun asal dan tujuan", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData });
      render(<Form />);

      const trigger = document.querySelectorAll("[cmdk-root] input")[0];
      await user.click(trigger);
      await user.click(
        await screen.findByText(
          "finances.paymentEntry.columns.payment_type.options.receive",
        ),
      );

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        payment_type: "internal_transfer",
        account_paid_from: { id: "a1" },
        account_paid_to: { id: "a2" },
      });
      expect(result.account_paid_from).toBeNull();
      expect(result.account_paid_to).toBeNull();
    });

    it("field payment_method (header) dirender saat payment_type='receive'", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "receive", party_type: "customer" },
      });
      render(<Form />);
      expect(screen.getByTestId("payment-method-link")).toBeInTheDocument();
    });
  });

  describe("memilih payment_method (header) via PaymentMethodLinkModel", () => {
    it("party_type=receive: account_paid_to tidak diisi dari default_account payment method", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      globalThis.__linkModelPayloads["payment-method-link"] = {
        id: 5,
        name: "QRIS",
        default_account: { id: 33 },
      };

      render(<Form />);
      await user.click(screen.getByTestId("payment-method-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ payment_type: "receive" });

      expect(result.payment_method).toEqual(
        expect.objectContaining({ id: 5, name: "QRIS" }),
      );
      expect(result).not.toHaveProperty("account_paid_to");
    });
  });

  describe("akun dikelola engine (Q-P2-23, Task 12.3)", () => {
    it("selalu menyembunyikan seksi akun", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "receive", party_type: "customer" },
      });
      render(<Form />);

      expect(screen.queryByTestId("account-link")).not.toBeInTheDocument();
      expect(
        screen.queryByText("finances.paymentEntry.columns.account_paid_from"),
      ).not.toBeInTheDocument();
      expect(
        screen.queryByText("finances.paymentEntry.columns.account_paid_to"),
      ).not.toBeInTheDocument();
    });

    it("tidak terpengaruh prop accountsManagedByEngine yang sudah dihapus", () => {
      usePageMock.mockReturnValue({
        props: {
          preferences: { default_currency_id: "idr" },
          accountsManagedByEngine: false,
        },
      });
      formPageState = makeFormPageState({
        data: { payment_type: "receive", party_type: "customer" },
      });
      render(<Form />);

      expect(screen.queryByTestId("account-link")).not.toBeInTheDocument();
    });

    it("memilih payment_method tidak mengisi akun ", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      globalThis.__linkModelPayloads["payment-method-link"] = {
        id: 5,
        name: "QRIS",
        default_account: { id: 33 },
      };

      render(<Form />);
      await user.click(screen.getByTestId("payment-method-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ payment_type: "receive" });

      expect(result.payment_method).toEqual(
        expect.objectContaining({ id: 5, name: "QRIS" }),
      );
      expect(result).not.toHaveProperty("account_paid_to");
      expect(result).not.toHaveProperty("account_paid_from");
    });

    it("memilih paymentable tidak mengisi akun ", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { payment_type: "receive", party_type: "customer" },
      });
      globalThis.__linkModelPayloads["paymentable-link"] = {
        id: 10,
        currency: { id: 2, code: "usd" },
        exchange_rate: 15000,
        customer: { id: 7, name: "PT ABC" },
        debit_account: { id: 55 },
        payment_schedules: [
          {
            outstanding_amount: 1000,
            payment_method: {
              id: 1,
              name: "Transfer",
              default_account: { id: 10 },
            },
          },
        ],
      };

      render(<Form />);
      await user.click(screen.getByTestId("paymentable-link"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ party_type: "customer" });

      expect(result.partyable).toEqual({ id: 7, name: "PT ABC" });
      expect(result.paid_amount).toBe(1000);
      expect(result.payment_method).toEqual(
        expect.objectContaining({ id: 1, name: "Transfer" }),
      );
      expect(result).not.toHaveProperty("account_paid_to");
      expect(result).not.toHaveProperty("account_paid_from");
    });

    it("tombol select pada baris payment schedule tidak mengisi akun ", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: {
          payment_type: "receive",
          party_type: "customer",
          paymentable: {
            id: 1,
            payment_schedules: [
              {
                outstanding_amount: 700,
                payment_method: {
                  id: 3,
                  name: "Cash",
                  default_account: { id: 20 },
                },
              },
            ],
          },
        },
      });

      render(<Form />);
      await user.click(screen.getByTestId("row-0").querySelector("button"));

      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        party_type: "customer",
        paymentable: formPageState.data.paymentable,
      });

      expect(result.paid_amount).toBe(700);
      expect(result.payment_method).toEqual(
        expect.objectContaining({ id: 3, name: "Cash" }),
      );
      expect(result).not.toHaveProperty("account_paid_to");
      expect(result).not.toHaveProperty("account_paid_from");
    });
  });

  describe("field lain", () => {
    it("merender tanpa error saat payment_type='pay'", () => {
      formPageState = makeFormPageState({
        data: { payment_type: "pay", party_type: "supplier" },
      });
      expect(() => render(<Form />)).not.toThrow();
    });

    it("mengubah notes memanggil setData('notes', value)", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData });
      render(<Form />);

      const textarea = document.querySelector("textarea");
      await user.type(textarea, "a");

      expect(setData).toHaveBeenCalledWith("notes", "a");
    });
  });
});
