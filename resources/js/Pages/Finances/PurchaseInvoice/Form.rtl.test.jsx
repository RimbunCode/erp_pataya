import { describe, expect, it, vi, beforeEach, afterEach } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import axios from "axios";

vi.mock("axios", () => ({ default: { post: vi.fn() } }));

// ============================================================================
// Form.jsx (PurchaseInvoice) adalah halaman form transaksi tagihan dari
// supplier (730 baris) -- dibungkus <FormPageContent>/useFormPage dari
// @/Pages/Core/FormPage (sudah ada test granular sendiri) dan meng-compose
// banyak child besar yang SUDAH punya test sendiri (PaymentSchedule,
// AdditionalDiscount) atau generik reusable yang belum ditest di sini
// (FormTable, LinkModel-LinkModel).
//
// Strategi (paralel dgn SalesInvoice/Form.rtl.test.jsx): stub SEMUA child
// berat/sudah-ditest, fokus HANYA ke logic UNIK Form.jsx sendiri:
//   - defaultValue() -- hanya mengisi tanggal; akun (expense_head_account,
//     credit_account) ditentukan engine sehingga tidak ada lookup getDataModel
//     (Q-P2-23).
//   - Memo kalkulasi net_amount/dpp_amount/tax_amount/amount dihitung dari
//     quantity*rate + tax.rate MENTAH per baris (rawLines) lalu dialokasikan
//     ulang via allocateDiscount dgn faktor DPP 11/12 dari versi aturan fixture (allocatedLines) --
//     BUKAN dibaca dari kolom basic_amount/dpp_amount/tax_amount milik
//     data.items (yang hanya di-refresh oleh mapItem FormTable saat referensi
//     array items berubah, bukan saat discount_on/discount_rate/discount_amount
//     berubah sendirian -- ini akar bug "total tidak reaktif saat diskon
//     diubah" yang diperbaiki). rawNetAmount/rawTaxAmount (basis sebelum
//     diskon) diteruskan ke AdditionalDiscount terpisah dari netAmount/
//     taxAmount (basis setelah diskon).
//   - Transform data saat memilih purchase_order (checkout PO -> item invoice,
//     quantity dari unbilled_quantity, amount = basic_amount+tax_amount).
//   - Transform reset saat toggle is_return checkbox (SEMUA field terkait dan
//     is_return sendiri, TANPA panggilan getDataModel).
//   - Transform data saat memilih return_against (retur invoice lama) --
//     akun (credit_account/expense_head_account) tidak disalin dari invoice
//     yang diretur (Q-P2-23).
//   - mapItem callback yang diteruskan ke FormTable (alokasi diskon per-baris
//     via allocateDiscount dgn faktor DPP 11/12 dari versi aturan fixture, port dari
//     InvoiceItemTaxCalculator).
//   - additionalData callback yang diteruskan ke PaymentSchedule (payment/
//     outstanding amount per invoice_portion, dihitung dari `amount`).
//   - Kolom item: PurchaseOrderItemLinkModel filter & carry-over field
//     (unit/conversion_factor/quantity/rate/tax/description), disabled saat
//     data.purchase_order belum dipilih.
//
// Tidak ada fungsi mergeItems di file ini -- item dari purchase_order/
// return_against di-assign langsung via `.map()` dengan
// `id: generateRandom(8)` per baris baru (bukan merge ke array existing),
// jadi bug ganda mergeItems (id ditimpa tanpa syarat + itemMap.delete diikuti
// itemMap.has yang selalu false) di SalesOrders/Form.jsx TIDAK berlaku/tidak
// ada padanannya di Form.jsx PurchaseInvoice ini.
// ============================================================================

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

const usePageMock = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
}));

// getDataModel adalah satu-satunya bagian dari @/lib/utils yang butuh mock
// (network call via axios) -- fungsi kalkulasi murni lain (calculateArray,
// generateRandom, getDataModel-independent) dipakai APA ADANYA (implementasi
// asli) supaya logic Form.jsx yang menggunakannya benar-benar diuji.
const getDataModelMock = vi.fn();
vi.mock("@/lib/utils", async () => {
  const actual = await vi.importActual("@/lib/utils");
  return {
    ...actual,
    getDataModel: (...args) => getDataModelMock(...args),
  };
});

// useFormPage dikendalikan lewat state module-level `formPageState` supaya
// tiap test bisa menyuntik data/dataBefore/disabled berbeda tanpa perlu
// render FormPage asli. FormPageContent & FormPageContentTitle disederhanakan
// jadi <div>/<h3> passthrough.
let formPageState;
let lastDefaultValueArg;
let statefulDefaultsHarness = false;
let deferTableUpdate;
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
    useFormPage: (defaultValue) => {
      const [data, setDataState] = React.useState(formPageState.data);
      const setData = React.useCallback((keyOrPatch, value) => {
        setDataState((previous) => {
          if (typeof keyOrPatch === "function") return keyOrPatch(previous);
          if (typeof keyOrPatch === "string")
            return { ...previous, [keyOrPatch]: value };
          return { ...previous, ...keyOrPatch };
        });
      }, []);
      if (typeof defaultValue === "undefined") {
        return { registerBeforeSubmit: () => () => {} };
      }
      lastDefaultValueArg = defaultValue;
      if (statefulDefaultsHarness) return { ...formPageState, data, setData };
      return formPageState;
    },
    useFormPageMeta: () => undefined,
    FormPageContext: React.createContext(),
  };
});

// Semua LinkModel/komponen link berat (dialog CRUD, navigasi, Popover) di-
// stub jadi tombol sederhana yang memanggil onValueChange dengan payload
// tetap -- cukup untuk menguji bahwa Form.jsx meneruskan transform yang
// benar, tanpa mem-render internal LinkModel (bukan concern file ini).
function makeLinkModelStub(testId) {
  return function LinkModelStub({ value, onValueChange, disabled }) {
    return (
      <button
        type="button"
        data-testid={testId}
        disabled={disabled}
        onClick={() =>
          onValueChange?.(globalThis.__linkModelPayloads?.[testId])
        }
      >
        {testId}:
        {(Array.isArray(value) ? value[0] : value)?.id ??
          (Array.isArray(value) ? undefined : value?.code) ??
          "none"}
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
vi.mock("@/Pages/Inventory/Items/ItemUnitLinkModel", () => ({
  default: ({ filters }) => (
    <div
      data-testid="item-unit-link"
      data-filters={JSON.stringify(filters ?? {})}
    />
  ),
}));
// Stub kolom item menangkap props (mainLabel/subModels/filters) dan meneruskan
// payload tetap ke onValueChange -- untuk menguji LinkModel multi-model tiga sumber.
const itemLinkPropsSpy = vi.fn();
vi.mock("@/Pages/Purchase/PurchaseOrders/PurchaseOrderItemLinkModel", () => ({
  default: (props) => {
    itemLinkPropsSpy(props);
    return (
      <button
        type="button"
        data-testid="purchase-order-item-link"
        disabled={props.disabled}
        onClick={() =>
          props.onValueChange?.(
            globalThis.__linkModelPayloads?.["purchase-order-item-link"],
          )
        }
      >
        purchase-order-item-link:{props.value?.id ?? "none"}
      </button>
    );
  },
}));
vi.mock("../PurchaseInvoice/PurchaseInvoiceLinkModel", () => ({
  default: makeLinkModelStub("purchase-invoice-link"),
}));
vi.mock("@/Pages/Purchase/PurchaseOrders/PurchaseOrderLinkModel", () => ({
  default: makeLinkModelStub("purchase-order-link"),
}));
vi.mock("@/Pages/Purchase/Suppliers/SupplierLinkModel", () => ({
  default: makeLinkModelStub("supplier-link"),
}));
vi.mock("@/Pages/Finances/Taxes/TaxLinkModel", () => ({
  default: makeLinkModelStub("tax-link"),
}));
vi.mock("./ItemForm", () => ({ default: () => <div>item-form</div> }));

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

vi.mock("@/Components/ui/checkbox", () => ({
  FormCheckbox: ({ label, checked, onCheckedChange }) => (
    <label>
      {label}
      <input
        type="checkbox"
        role="forminput"
        checked={!!checked}
        onChange={(e) => onCheckedChange?.(e.target.checked)}
      />
    </label>
  ),
}));

vi.mock("@/Components/ui/textarea", () => ({
  Textarea: ({ value, onChange, ...props }) => (
    <textarea value={value ?? ""} onChange={onChange} {...props} />
  ),
}));

// NumberInput distub jadi input polos -- bukan concern Form.jsx, cukup
// teruskan value & onValueChange apa adanya supaya assertion bisa membaca
// angka hasil memo net_amount/dpp_amount/tax_amount/amount.
vi.mock("@/Components/NumberInput", () => ({
  default: ({ value, onValueChange, currencyCode, ...props }) => (
    <input
      type="text"
      data-currency={currencyCode}
      value={value ?? ""}
      onChange={(e) => onValueChange?.(Number(e.target.value))}
      {...props}
    />
  ),
}));

// FormTable adalah komponen besar generik reusable yang BELUM ditest di sesi
// ini -- distub sebagai capture props sederhana karena fokus test di sini
// hanya memverifikasi Form.jsx meneruskan columns/value/mapItem yang benar,
// bukan rendering tabel itu sendiri.
const formTablePropsSpy = vi.fn();
vi.mock("@/Components/FormTable", () => ({
  default: (props) => {
    formTablePropsSpy(props);
    if (statefulDefaultsHarness && props.name === "PurchaseInvoiceItems") {
      return (
        <div data-testid="form-table-stub">
          {(props.value ?? []).map((row, index) => (
            <div key={row.id} data-testid={`invoice-row-${index}`}>
              {props.columns
                .filter((column) =>
                  ["purchase_order_item", "taxes"].includes(column.name),
                )
                .map((column) => (
                  <div key={column.name}>
                    {column.cell({
                      dataRow: row,
                      data: row[column.name],
                      attributes: {},
                      setData: (keyOrPatch, value) => {
                        const publish = () =>
                          props.onValueChange(
                            props.value.map((current) =>
                              current.id !== row.id
                                ? current
                                : {
                                    ...current,
                                    ...(typeof keyOrPatch === "string"
                                      ? { [keyOrPatch]: value }
                                      : keyOrPatch),
                                  },
                            ),
                          );
                        if (deferTableUpdate) deferTableUpdate(publish);
                        else publish();
                      },
                    })}
                  </div>
                ))}
              <output data-testid={`invoice-row-state-${index}`}>
                {JSON.stringify(row)}
              </output>
            </div>
          ))}
        </div>
      );
    }
    return <div data-testid="form-table-stub">{props.name}</div>;
  },
}));

// PaymentSchedule & AdditionalDiscount SUDAH punya test granular sendiri --
// distub jadi capture-props sederhana di sini supaya hanya wiring props dari
// Form.jsx (bukan perilaku internal mereka) yang diuji.
const paymentSchedulePropsSpy = vi.fn();
vi.mock("../Components/PaymentSchedule", () => ({
  default: (props) => {
    paymentSchedulePropsSpy(props);
    return <div data-testid="payment-schedule-stub" />;
  },
}));

const additionalDiscountPropsSpy = vi.fn();
vi.mock("../Components/AdditionalDiscount", () => ({
  default: (props) => {
    additionalDiscountPropsSpy(props);
    return <div data-testid="additional-discount-stub" />;
  },
}));

import Form from "./Form";

function makeFormPageState(overrides = {}) {
  const state = {
    data: { items: [], ...overrides.data },
    setData: overrides.setData ?? vi.fn(),
    disabled: overrides.disabled ?? false,
    dataBefore: overrides.dataBefore,
    isCreate: overrides.isCreate ?? false,
    errors: overrides.errors,
  };
  return state;
}

// Versi aturan pajak yang dikirim server (Requirement 12.8): faktor DPP dan tarif TIDAK lagi konstanta klien.
// `tax-ppn` memakai DPP Nilai Lain 11/12; `tax-flat` berfaktor 1/1 (DPP tidak ditampilkan); `tax-half` berfaktor 1/2
// (membuktikan faktor datang dari data); `tax-pph` adalah pajak potong (withholding).
const TAX_RULE_VERSIONS = [
  {
    id: "ver-ppn",
    tax_id: "tax-ppn",
    status: "active",
    effective_from: "2000-01-01",
    effective_to: null,
    rate: 11,
    dpp_numerator: 11,
    dpp_denominator: 12,
    behavior: "additive",
  },
  {
    id: "ver-flat",
    tax_id: "tax-flat",
    status: "active",
    effective_from: "2000-01-01",
    effective_to: null,
    rate: 10,
    dpp_numerator: 1,
    dpp_denominator: 1,
    behavior: "additive",
  },
  {
    id: "ver-half",
    tax_id: "tax-half",
    status: "active",
    effective_from: "2000-01-01",
    effective_to: null,
    rate: 10,
    dpp_numerator: 1,
    dpp_denominator: 2,
    behavior: "additive",
  },
  {
    id: "ver-pph",
    tax_id: "tax-pph",
    status: "active",
    effective_from: "2000-01-01",
    effective_to: null,
    rate: 2,
    dpp_numerator: 1,
    dpp_denominator: 1,
    behavior: "withholding",
  },
];

describe("PurchaseInvoice Form", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    globalThis.__linkModelPayloads = {};
    usePageMock.mockReturnValue({
      props: {
        preferences: { default_currency_id: "idr" },
        taxRuleVersions: TAX_RULE_VERSIONS,
      },
    });
    getDataModelMock.mockResolvedValue([]);
    formPageState = makeFormPageState();
    lastDefaultValueArg = undefined;
  });

  describe("tanpa mata uang dasar perusahaan", () => {
    it("tidak melempar galat dan menampilkan peringatan", () => {
      usePageMock.mockReturnValue({
        props: { preferences: {}, taxRuleVersions: TAX_RULE_VERSIONS },
      });

      expect(() => render(<Form />)).not.toThrow();
      expect(
        screen.getByText("core.form.base_currency_missing"),
      ).toBeInTheDocument();
    });

    it("tidak menampilkan peringatan bila mata uang dasar ada", () => {
      render(<Form />);

      expect(
        screen.queryByText("core.form.base_currency_missing"),
      ).not.toBeInTheDocument();
    });
  });

  describe("akun dikelola engine (Q-P2-23, Task 12.3)", () => {
    it("tidak mengambil default akun dan menyembunyikan seksi akun", async () => {
      render(<Form />);

      const result = await lastDefaultValueArg();

      expect(getDataModelMock).not.toHaveBeenCalled();
      expect(result).toEqual({ date: expect.any(Date) });
      expect(
        screen.queryByText("finances.purchaseInvoice.columns.accounts"),
      ).not.toBeInTheDocument();
      expect(screen.queryByTestId("account-link")).not.toBeInTheDocument();
    });

    it("tidak terpengaruh prop accountsManagedByEngine yang sudah dihapus", () => {
      usePageMock.mockReturnValue({
        props: {
          preferences: { default_currency_id: "idr" },
          accountsManagedByEngine: false,
        },
      });
      render(<Form />);

      expect(
        screen.queryByText("finances.purchaseInvoice.columns.accounts"),
      ).not.toBeInTheDocument();
    });
  });

  describe("kalkulasi total (net_amount/dpp_amount/tax_amount/amount)", () => {
    // Item acuan dipakai berulang: quantity 12 x rate 100 = basic_amount 1200
    // (kelipatan 12 supaya basic_amount * faktor DPP (11/12) hasilnya bilangan
    // bulat bersih -- 1100, bukan desimal berulang -- jadi assertion display
    // value bisa exact-match tanpa masalah presisi floating point).
    // Tanpa diskon: net_amount=1200, dpp_amount=1200*11/12=1100,
    // tax_amount=1100*11/100=121, amount=1200+121=1321 (diverifikasi via
    // allocateDiscount asli, bukan angka karangan).
    const referenceItem = {
      purchase_order_item: { id: 1 },
      quantity: 12,
      rate: 100,
      tax: { id: "tax-ppn", rate: 11 },
    };

    it("dihitung dari quantity x rate + tax.rate per baris, BUKAN dari kolom basic_amount/dpp_amount/tax_amount milik item", () => {
      formPageState = makeFormPageState({
        data: {
          items: [
            {
              ...referenceItem,
              // Kolom-kolom ini SENGAJA diisi angka ngaco -- kalau memo masih
              // membaca kolom per-item (perilaku lama), hasil di bawah akan
              // ikut 99999, bukan 1200/1100/121/1321 yang benar dari quantity*rate.
              basic_amount: 99999,
              dpp_amount: 99999,
              tax_amount: 99999,
              amount: 99999,
            },
          ],
        },
      });
      render(<Form />);

      expect(screen.getAllByDisplayValue("1200").length).toBeGreaterThan(0); // Jumlah Dasar
      expect(screen.getAllByDisplayValue("1100").length).toBeGreaterThan(0); // DPP
      expect(screen.getAllByDisplayValue("121").length).toBeGreaterThan(0); // Pajak
      expect(screen.getAllByDisplayValue("1321").length).toBeGreaterThan(0); // Total
    });

    it("REAKTIVITAS: mengubah discount_rate header saja (referensi data.items TIDAK berubah) tetap memperbarui semua total -- bug utama yang diperbaiki", () => {
      // items dipertahankan sebagai SATU referensi array yang sama di kedua
      // render -- mensimulasikan persis skenario bug: user mengetik diskon
      // tanpa menyentuh tabel item sama sekali, jadi mapItem (yang hanya
      // jalan saat referensi items berubah) TIDAK akan pernah ter-trigger.
      const items = [referenceItem];
      formPageState = makeFormPageState({
        data: { items, discount_on: "net_total" },
      });
      const { rerender } = render(<Form />);

      expect(screen.getAllByDisplayValue("1200").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("1100").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("121").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("1321").length).toBeGreaterThan(0);

      formPageState = makeFormPageState({
        data: { items, discount_on: "net_total", discount_rate: 10 },
      });
      rerender(<Form />);

      // Diskon 10% dari net_total (1200) = 120 -> basic_amount 1080, dpp
      // 1080*11/12=990, tax dihitung ulang dari basis DPP baru = 108.9,
      // total 1080+108.9=1188.9. SEMUA field ikut berubah walau `items`
      // (referensi array) sama sekali tidak disentuh.
      expect(screen.getAllByDisplayValue("1080").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("990").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("108.9").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("1188.9").length).toBeGreaterThan(0);
      // Nilai lama (sebelum diskon) tidak boleh tersisa di layar -- inilah
      // yang gagal sebelum perbaikan (baru berubah setelah dokumen disimpan).
      expect(screen.queryAllByDisplayValue("1200").length).toBe(0);
    });

    it("diskon header nominal tanpa persen ikut memotong total (sama dengan server)", () => {
      formPageState = makeFormPageState({
        data: {
          items: [referenceItem],
          discount_on: "net_total",
          discount_rate: 0,
          discount_amount: 120,
        },
      });
      render(<Form />);

      expect(screen.getAllByDisplayValue("1188.9").length).toBeGreaterThan(0);
      expect(screen.queryAllByDisplayValue("1321").length).toBe(0);
    });

    it("baris kosong di akhir tabel (tanpa purchase_order_item) tidak ikut dihitung", () => {
      formPageState = makeFormPageState({
        data: {
          items: [
            referenceItem,
            // Baris kosong yang selalu disisakan FormTable di akhir tabel --
            // angka besar sengaja dipasang supaya kalau filter gagal, total
            // akan meleset jauh dan test ini gagal dengan jelas.
            { quantity: 999, rate: 999, tax: { rate: 999 } },
          ],
        },
      });
      render(<Form />);

      expect(screen.getAllByDisplayValue("1200").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("1100").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("121").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("1321").length).toBeGreaterThan(0);
    });

    it("data.items undefined tidak crash -- net_amount/dpp_amount/tax_amount/amount & rawNetAmount/rawTaxAmount default ke 0", () => {
      formPageState = makeFormPageState({ data: { items: undefined } });
      expect(() => render(<Form />)).not.toThrow();

      const props = additionalDiscountPropsSpy.mock.calls[0][0];
      expect(props.netAmount).toBe(0);
      expect(props.taxAmount).toBe(0);
      expect(props.rawNetAmount).toBe(0);
      expect(props.rawTaxAmount).toBe(0);
    });

    it("meneruskan rawNetAmount/rawTaxAmount MENTAH (sebelum diskon) ke AdditionalDiscount, terpisah dari netAmount/taxAmount hasil alokasi", () => {
      formPageState = makeFormPageState({
        data: {
          discount_on: "net_total",
          discount_rate: 10,
          latestDiscountKey: "discount_rate",
          items: [referenceItem],
        },
      });
      render(<Form />);

      const props = additionalDiscountPropsSpy.mock.calls[0][0];
      // rawNetAmount/rawTaxAmount tetap basis MENTAH (1200/121), tidak peduli
      // discount_rate sudah 10% -- kalau basisnya ikut memakai angka yang
      // sudah terpotong, discount_rate akan memotong basis yang terus
      // menyusut tiap kali dihitung ulang.
      expect(props.rawNetAmount).toBe(1200);
      expect(props.rawTaxAmount).toBe(121);
      // netAmount/taxAmount SUDAH hasil alokasi diskon 10% dari net_total.
      expect(props.netAmount).toBeCloseTo(1080, 5);
      expect(props.taxAmount).toBeCloseTo(108.9, 5);
      expect(props.rawNetAmount).not.toBe(props.netAmount);
      expect(props.rawTaxAmount).not.toBe(props.taxAmount);
    });

    it("rawTaxAmount memakai basis DPP Nilai Lain (basic_amount x 11/12 x tax_rate/100), BUKAN basic_amount x tax_rate/100 langsung", () => {
      formPageState = makeFormPageState({
        data: { items: [referenceItem] },
      });
      render(<Form />);

      const props = additionalDiscountPropsSpy.mock.calls[0][0];
      // Basis DPP: 1200 * 11/12 * 11/100 = 121.
      expect(props.rawTaxAmount).toBe(121);
      // BUKAN 1200 * 11/100 = 132 (basic_amount x tax_rate langsung tanpa faktor DPP).
      expect(props.rawTaxAmount).not.toBe(132);
    });

    it("additionalData PaymentSchedule dihitung dari total baru (amount hasil memo), bukan kolom amount milik item", () => {
      formPageState = makeFormPageState({
        data: {
          items: [{ ...referenceItem, amount: 99999 }], // kolom lama, harus diabaikan
        },
      });
      render(<Form />);

      const { additionalData } = paymentSchedulePropsSpy.mock.calls[0][0];
      const result = additionalData([{ id: "row1", invoice_portion: 50 }]);
      // amount benar = 1321 (lihat test kalkulasi di atas) -> payment 50% = 660.5.
      expect(result.row1.payment_amount).toBe(660.5);
      expect(result.row1.outstanding_amount).toBe(660.5);
    });
  });

  describe("kolom tax (item table)", () => {
    it("kolom tax wajib (PurchaseInvoiceRequest 'items.*.tax.id' => required)", () => {
      formPageState = makeFormPageState({
        data: { items: [{ id: 1 }] },
      });
      render(<Form />);

      const itemColumns = formTablePropsSpy.mock.calls[0][0].columns;
      const taxCol = itemColumns.find((c) => c.name === "taxes");
      expect(taxCol.required).toBe(true);
    });

    it("kolom Total Harga dan DPP tampil setelah kolom rate", () => {
      formPageState = makeFormPageState({
        data: { items: [{ id: 1 }] },
      });
      render(<Form />);

      const names = formTablePropsSpy.mock.calls[0][0].columns
        .filter(Boolean)
        .map((c) => c.name);
      const rateIndex = names.indexOf("rate");
      expect(names.slice(rateIndex, rateIndex + 3)).toEqual([
        "rate",
        "gross_amount",
        "dpp_amount",
      ]);
    });
  });

  describe("transform data saat memilih purchase_order", () => {
    it("memilih purchase_order mengisi supplier/currency/items/payment_schedules dari PO", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({ setData, data: { items: [] } });
      globalThis.__linkModelPayloads["purchase-order-link"] = {
        id: 9,
        supplier: { id: 1, name: "PT Pemasok" },
        currency: { id: 3, code: "usd" },
        items: [
          {
            id: 100,
            unbilled_quantity: 5,
            quantity: 10,
            rate: 2000,
            basic_amount: 1000,
            tax_amount: 110,
            unit: { id: 1 },
            tax: { id: 1 },
            description: "Barang A",
            conversion_factor: 1,
          },
        ],
        payment_schedules: [{ id: 55, invoice_portion: 100 }],
        amount: 1110,
        discount_on: "net_total",
        discount_rate: 10,
        discount_amount: 100,
        exchange_rate: 15000,
        external_note: "Catatan PO",
      };

      render(<Form />);
      await user.click(screen.getByTestId("purchase-order-link"));

      expect(setData).toHaveBeenCalled();
      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({ items: [] });

      expect(result.supplier).toEqual({ id: 1, name: "PT Pemasok" });
      expect(result.currency).toEqual({ id: 3, code: "usd" });
      // quantity harus pakai unbilled_quantity (PO item mungkin partial billed).
      expect(result.items[0].quantity).toBe(5);
      // amount item = basic_amount + tax_amount (bukan net setelah discount).
      expect(result.items[0].amount).toBe(1110);
      // V-16: diskon, kurs, dan catatan PO terbawa. Nominal diskon dibawa penuh, juga untuk tagihan parsial.
      expect(result).toMatchObject({
        discount_on: "net_total",
        discount_rate: 10,
        discount_amount: 100,
        exchange_rate: 15000,
        external_note: "Catatan PO",
      });
      expect(result.items[0].purchase_order_item).toEqual(
        expect.objectContaining({ id: 100 }),
      );
      expect(result.items[0].purchase_order_item_id).toBe(100);
      expect(result.payment_schedules[0].invoice_portion).toBe(100);
      expect(result.discount_rate).toBe(10);
      expect(result.exchange_rate).toBe(15000);
      expect(result.external_note).toBe("Catatan PO");
    });

    it("kolom item PurchaseOrderItemLinkModel difilter purchase_order_id & unbilled_quantity > 0", () => {
      formPageState = makeFormPageState({
        data: { items: [{ id: 1 }], purchase_order: { id: 9 } },
      });
      render(<Form />);

      const itemColumns = formTablePropsSpy.mock.calls[0][0].columns;
      const itemCol = itemColumns.find((c) => c.name === "purchase_order_item");
      const cellUi = itemCol.cell({
        dataRow: { id: 1 },
        setData: vi.fn(),
        attributes: {},
      });
      // cell() membungkus PurchaseOrderItemLinkModel dalam <div> bersama
      // AssetCompletionRowBadge (fitur asset-management-purchase-integration)
      // -- child pertama adalah LinkModel-nya, bukan cellUi langsung.
      const linkModel = cellUi.props.children[0];

      expect(linkModel.props.filters).toEqual(
        expect.objectContaining({
          purchase_order_id: 9,
          unbilled_quantity: { ">": 0 },
        }),
      );
      expect(linkModel.props.disabled).toBe(false);
    });

    it("kolom item PurchaseOrderItemLinkModel disabled ketika data.purchase_order belum dipilih", () => {
      formPageState = makeFormPageState({
        data: { items: [{ id: 1 }], purchase_order: null },
      });
      render(<Form />);

      const itemColumns = formTablePropsSpy.mock.calls[0][0].columns;
      const itemCol = itemColumns.find((c) => c.name === "purchase_order_item");
      const cellUi = itemCol.cell({
        dataRow: { id: 1 },
        setData: vi.fn(),
        attributes: {},
      });
      const linkModel = cellUi.props.children[0];
      expect(linkModel.props.disabled).toBe(true);
    });

    it("memilih purchase_order_item pada baris item mengisi unit/conversion_factor/quantity/rate/tax/description", () => {
      formPageState = makeFormPageState({
        data: { items: [{ id: 1 }], purchase_order: { id: 9 } },
      });
      render(<Form />);

      const itemColumns = formTablePropsSpy.mock.calls[0][0].columns;
      const itemCol = itemColumns.find((c) => c.name === "purchase_order_item");
      const setDataRow = vi.fn();
      const cellUi = itemCol.cell({
        dataRow: { id: 1 },
        setData: setDataRow,
        attributes: {},
      });
      const linkModel = cellUi.props.children[0];

      linkModel.props.onValueChange({
        id: 500,
        unit: { id: 1, name: "Pcs" },
        conversion_factor: 2,
        unbilled_quantity: 7,
        rate: 2500,
        tax: { id: 1, rate: 11 },
        description: "Barang B",
      });

      expect(setDataRow).toHaveBeenCalledWith(
        expect.objectContaining({
          unit: { id: 1, name: "Pcs" },
          conversion_factor: 2,
          quantity: 7,
          rate: 2500,
          tax: { id: 1, rate: 11 },
          description: "Barang B",
        }),
      );
    });
  });

  describe("toggle is_return", () => {
    it("mencentang is_return mereset seluruh field terkait PO/supplier/items/discount", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: {
          items: [{ id: 1 }],
          purchase_order: { id: 1 },
          supplier: { id: 1 },
          discount_amount: 100,
        },
      });

      render(<Form />);
      const checkbox = screen.getByRole("forminput", {
        name: /finances.purchaseInvoice.columns.is_return/,
      });
      await user.click(checkbox);

      // Toggle is_return TIDAK memanggil getDataModel sama sekali -- reset
      // field murni functional updater sinkron.
      expect(getDataModelMock).not.toHaveBeenCalled();

      expect(setData).toHaveBeenCalled();
      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater(formPageState.data);

      expect(result.is_return).toBe(true);
      expect(result.purchase_order).toBeUndefined();
      expect(result.supplier).toBeUndefined();
      expect(result.currency).toBeUndefined();
      expect(result.items).toEqual([]);
      expect(result.payment_schedules).toEqual([]);
      expect(result.amount).toBe(0);
      expect(result.discount_amount).toBeUndefined();
      expect(result.return_against).toBeUndefined();
    });
  });

  describe("transform data saat memilih return_against", () => {
    it("memilih return_against mengisi purchase_order/supplier/currency/items dari invoice yang diretur", async () => {
      const user = userEvent.setup({ delay: null });
      const setData = vi.fn();
      formPageState = makeFormPageState({
        setData,
        data: { items: [], is_return: true },
      });
      globalThis.__linkModelPayloads["purchase-invoice-link"] = {
        id: 200,
        purchase_order: { id: 9 },
        supplier: { id: 1, name: "PT Retur" },
        currency: { id: 3, code: "idr" },
        exchange_rate: 1,
        credit_account: { id: 88 },
        expense_head_account: { id: 89 },
        discount_on: null,
        items: [{ id: 300, rate: 500 }],
      };

      render(<Form />);
      await user.click(screen.getByTestId("purchase-invoice-link"));

      expect(setData).toHaveBeenCalled();
      const updater = setData.mock.calls[setData.mock.calls.length - 1][0];
      const result = updater({
        items: [],
        credit_account: { id: 1 },
        expense_head_account: { id: 2 },
      });

      expect(result.supplier).toEqual({ id: 1, name: "PT Retur" });
      expect(result.purchase_order).toEqual({ id: 9 });
      // Akun ditentukan engine: tidak disalin dari invoice yang diretur.
      expect(result.credit_account).toEqual({ id: 1 });
      expect(result.expense_head_account).toEqual({ id: 2 });
      expect(result.items[0]).toEqual(
        expect.objectContaining({ return_against_item_id: 300 }),
      );
    });
  });

  describe("mapItem FormTable (alokasi diskon per baris item, faktor DPP 11/12)", () => {
    it("tanpa discount_on: discount_amount 0, dpp_amount = basic_amount * 11/12, tax_amount dari tax_rate item", () => {
      formPageState = makeFormPageState({
        data: {
          items: [
            { id: 1, quantity: 2, rate: 500, tax: { id: "tax-ppn", rate: 11 } },
          ],
        },
      });
      render(<Form />);

      const { mapItem } = formTablePropsSpy.mock.calls[0][0];
      const item = {
        id: 1,
        quantity: 2,
        rate: 500,
        tax: { id: "tax-ppn", rate: 11 },
      };
      const result = mapItem({ item, dataTable: [item], index: 0 });

      // basic_amount gross = 2*500 = 1000, tanpa discount_on hasil basic_amount
      // = gross (allocateDiscount return apa adanya).
      expect(result.discount_amount).toBe(0);
      // dpp_amount = basic_amount_setelah_alokasi * faktor DPP = 1000 * 11/12.
      expect(result.dpp_amount).toBeCloseTo(1000 * (11 / 12), 5);
      // tax_amount = dpp_amount * tax_rate/100 = (1000*11/12)*11/100.
      expect(result.tax_amount).toBeCloseTo((1000 * (11 / 12) * 11) / 100, 2);
      // amount = gross - discountForLine(0) + tax_amount.
      expect(result.amount).toBeCloseTo(1000 + result.tax_amount, 2);
    });

    it("dengan discount_on=net_total: discount_amount mencerminkan selisih gross vs basic_amount hasil alokasi", () => {
      formPageState = makeFormPageState({
        data: {
          discount_on: "net_total",
          discount_rate: 10,
          latestDiscountKey: "discount_rate",
          items: [
            {
              id: 1,
              quantity: 1,
              rate: 1000,
              tax: { id: "tax-ppn", rate: 11 },
            },
            {
              id: 2,
              quantity: 1,
              rate: 1000,
              tax: { id: "tax-ppn", rate: 11 },
            },
          ],
        },
      });
      render(<Form />);

      const { mapItem } = formTablePropsSpy.mock.calls[0][0];
      const rows = [
        { id: 1, quantity: 1, rate: 1000, tax: { id: "tax-ppn", rate: 11 } },
        { id: 2, quantity: 1, rate: 1000, tax: { id: "tax-ppn", rate: 11 } },
      ];
      const result = mapItem({ item: rows[0], dataTable: rows, index: 0 });

      // Total basic 2000, discount 10% dari net_total (2000) = 200, dialokasikan
      // pro-rata 50/50 -> tiap baris basic_amount turun 100 dari gross 1000.
      expect(result.discount_amount).toBeCloseTo(100, 2);
    });

    it("meneruskan value={data.items} apa adanya ke FormTable dengan name PurchaseInvoiceItems", () => {
      const items = [{ id: 1, quantity: 1 }];
      formPageState = makeFormPageState({ data: { items } });
      render(<Form />);

      const props = formTablePropsSpy.mock.calls[0][0];
      expect(props.value).toBe(items);
      expect(props.name).toBe("PurchaseInvoiceItems");
    });
  });

  it("merender tanpa error saat data kosong (mode create)", () => {
    formPageState = makeFormPageState({ data: {} });
    expect(() => render(<Form />)).not.toThrow();
  });

  it("meneruskan disabled dari useFormPage ke PaymentSchedule sebagai readOnly", () => {
    formPageState = makeFormPageState({ disabled: true, data: { items: [] } });
    render(<Form />);

    const props = paymentSchedulePropsSpy.mock.calls[0][0];
    expect(props.readOnly).toBe(true);
  });

  it("meneruskan netAmount & taxAmount ke AdditionalDiscount", () => {
    formPageState = makeFormPageState({
      data: {
        items: [
          {
            purchase_order_item: { id: 1 },
            quantity: 12,
            rate: 100,
            tax: { id: "tax-ppn", rate: 11 },
          },
        ],
      },
    });
    render(<Form />);

    const props = additionalDiscountPropsSpy.mock.calls[0][0];
    expect(props.netAmount).toBe(1200);
    expect(props.taxAmount).toBe(121);
  });
});

const TAX_MODEL = "App\\Models\\Finances\\Tax";

describe("PurchaseInvoice conditional defaults pada dokumen baru", () => {
  const moduleTax = { id: "module-tax", rate: 11 };
  const conditionalTax = { id: "rule-tax", rate: 5 };
  const variant = {
    id: "variant-a",
    thisModel: "App\\Models\\Inventory\\ItemVariant",
    is_stock_item: true,
    default_uom: { id: "pcs", conversion_factor: 1 },
  };
  let resolveResponse;

  beforeEach(() => {
    vi.clearAllMocks();
    statefulDefaultsHarness = true;
    deferTableUpdate = undefined;
    globalThis.__linkModelPayloads = { "purchase-order-item-link": variant };
    formPageState = makeFormPageState({
      isCreate: true,
      data: { purchase_order: { id: "po" }, items: [{ id: "new-row" }] },
    });
    usePageMock.mockReturnValue({
      props: {
        preferences: { default_currency_id: "idr" },
        defaults: { tax: moduleTax },
      },
    });
    axios.post.mockReset();
    axios.post.mockImplementation((url, payload) => {
      if (url === "/defaults/resolve")
        return new Promise((resolve) => {
          resolveResponse = resolve;
        });
      if (payload.model === "App\\Models\\Finances\\Tax")
        return Promise.resolve({ data: { data: [conditionalTax] } });
      throw new Error(`Unexpected request: ${url}`);
    });
  });

  afterEach(() => {
    statefulDefaultsHarness = false;
  });

  const rowState = () =>
    JSON.parse(screen.getByTestId("invoice-row-state-0").textContent);
  const selectItem = async () => {
    await userEvent.click(screen.getByTestId("purchase-order-item-link"));
    await waitFor(() =>
      expect(axios.post).toHaveBeenCalledWith(
        "/defaults/resolve",
        {
          document_type: "purchase_invoice",
          items: [{ item_id: variant.id }],
        },
        expect.objectContaining({ signal: expect.any(AbortSignal) }),
      ),
    );
  };
  const finishResolution = async (
    items = {
      [variant.id]: {
        tax_ids: [conditionalTax.id],
        taxes: [conditionalTax],
        warehouse_id: null,
      },
    },
  ) => {
    await act(async () => {
      resolveResponse({ data: { items } });
    });
  };

  it.each([[[]], [[conditionalTax.id]]])(
    "retains early resolution %j until the selected row reaches the parent",
    async (taxIds) => {
      let publish;
      deferTableUpdate = (callback) => {
        publish = callback;
      };
      render(<Form />);
      await selectItem();
      await finishResolution({
        [variant.id]: {
          tax_ids: taxIds,
          taxes: taxIds.map(() => conditionalTax),
          warehouse_id: null,
        },
      });
      expect(rowState().item).toBeUndefined();
      deferTableUpdate = undefined;
      act(() => publish());
      expect(rowState().tax).toEqual(taxIds.length ? conditionalTax : null);
      expect(rowState().tax_rate).toBe(taxIds.length ? 5 : 0);
    },
  );

  it("keeps manually cleared tax empty when replacing an item", async () => {
    render(<Form />);
    await selectItem();
    globalThis.__linkModelPayloads["tax-link"] = [];
    await userEvent.click(screen.getByTestId("tax-link"));
    globalThis.__linkModelPayloads["purchase-order-item-link"] = {
      ...variant,
      id: "variant-b",
    };
    await userEvent.click(screen.getByTestId("purchase-order-item-link"));
    expect(rowState().tax).toBeNull();
    await waitFor(() =>
      expect(axios.post).toHaveBeenCalledWith(
        "/defaults/resolve",
        {
          document_type: "purchase_invoice",
          items: [{ item_id: "variant-b" }],
        },
        expect.objectContaining({ signal: expect.any(AbortSignal) }),
      ),
    );
    await finishResolution({
      "variant-b": {
        tax_ids: [conditionalTax.id],
        taxes: [conditionalTax],
        warehouse_id: null,
      },
    });
    expect(rowState().tax).toBeNull();
  });

  it("pemilihan Item bebas menerapkan pajak bersyarat ke state form melalui hook asli", async () => {
    render(<Form />);
    await selectItem();
    expect(rowState().tax).toEqual(moduleTax);
    await finishResolution();

    expect(screen.getByTestId("tax-link")).toHaveTextContent(
      "tax-link:rule-tax",
    );
    expect(rowState()).toMatchObject({
      item: { id: variant.id },
      tax: conditionalTax,
      tax_rate: 5,
    });
    expect(axios.post).not.toHaveBeenCalledWith(
      expect.any(String),
      expect.objectContaining({ model: TAX_MODEL }),
      expect.anything(),
    );
  });

  it("respons terlambat tidak mengisi kembali pajak yang dikosongkan manual", async () => {
    render(<Form />);
    await selectItem();
    globalThis.__linkModelPayloads["tax-link"] = [];
    await userEvent.click(screen.getByTestId("tax-link"));
    expect(rowState().tax).toBeNull();
    await finishResolution();

    expect(rowState().tax).toBeNull();
    expect(screen.getByTestId("tax-link")).toHaveTextContent("tax-link:none");
  });

  it("respons lama diabaikan setelah baris berpindah ke Item lain", async () => {
    render(<Form />);
    await selectItem();
    const resolveFirstItem = resolveResponse;
    globalThis.__linkModelPayloads["purchase-order-item-link"] = {
      ...variant,
      id: "variant-b",
    };
    await userEvent.click(screen.getByTestId("purchase-order-item-link"));
    await waitFor(() =>
      expect(axios.post).toHaveBeenCalledWith(
        "/defaults/resolve",
        {
          document_type: "purchase_invoice",
          items: [{ item_id: "variant-b" }],
        },
        expect.objectContaining({ signal: expect.any(AbortSignal) }),
      ),
    );
    await finishResolution({
      "variant-b": { tax_ids: [], warehouse_id: null },
    });
    await act(async () => {
      resolveFirstItem({
        data: {
          items: {
            [variant.id]: {
              tax_ids: [conditionalTax.id],
              taxes: [conditionalTax],
              warehouse_id: null,
            },
          },
        },
      });
    });

    expect(rowState()).toMatchObject({
      item: { id: "variant-b" },
      tax: null,
      tax_rate: 0,
    });
  });

  it("respons tertunda tidak menimpa baris yang sudah diganti menjadi sumber PO", async () => {
    render(<Form />);
    await selectItem();
    const sourceTax = { id: "source-tax", rate: 2 };
    globalThis.__linkModelPayloads["purchase-order-item-link"] = {
      id: "po-item",
      thisModel: "App\\Models\\Purchase\\PurchaseOrderItem",
      item: variant,
      tax: sourceTax,
      unbilled_quantity: 4,
      rate: 100,
    };
    await userEvent.click(screen.getByTestId("purchase-order-item-link"));
    await finishResolution();

    expect(rowState()).toMatchObject({
      purchase_order_item: { id: "po-item" },
      tax: sourceTax,
      quantity: 4,
      rate: 100,
    });
    expect(
      axios.post.mock.calls.filter(([url]) => url === "/defaults/resolve"),
    ).toHaveLength(1);
  });

  it("nilai pajak existing tidak ditimpa hasil conditional defaults", async () => {
    const existingTax = { id: "existing-tax", rate: 3 };
    formPageState.data.items[0].tax = existingTax;
    render(<Form />);
    await selectItem();
    await finishResolution();

    expect(rowState().tax).toEqual(existingTax);
  });
});

describe("item di luar PO (spec purchase-invoice-off-po-items)", () => {
  const RECEIPT_MODEL = "App\\Models\\Purchase\\PurchaseReceiptOffPoItem";
  const VARIANT_MODEL = "App\\Models\\Inventory\\ItemVariant";
  const PO_ITEM_MODEL = "App\\Models\\Purchase\\PurchaseOrderItem";

  const itemColumns = () => {
    const call = formTablePropsSpy.mock.calls
      .map(([props]) => props)
      .filter((props) =>
        props.columns?.some((c) => c.name === "purchase_order_item"),
      )
      .at(-1);

    return call.columns;
  };
  const cell = (name, args) =>
    render(
      <div>
        {itemColumns()
          .find((c) => c.name === name)
          .cell({ attributes: {}, setData: vi.fn(), ...args })}
      </div>,
    );

  beforeEach(() => {
    vi.clearAllMocks();
    globalThis.__linkModelPayloads = {};
    usePageMock.mockReturnValue({
      props: {
        preferences: { default_currency_id: "idr" },
        taxRuleVersions: TAX_RULE_VERSIONS,
      },
    });
    getDataModelMock.mockResolvedValue([]);
    lastDefaultValueArg = undefined;
  });

  it("baris receipt & item bebas ikut kalkulasi total (bukan hanya baris ber-PO Item)", () => {
    formPageState = makeFormPageState({
      data: {
        items: [
          {
            purchase_receipt_item: { id: "r1" },
            quantity: 12,
            rate: 100,
            tax: { id: "tax-ppn", rate: 11 },
          },
          {
            item: { id: "v1" },
            quantity: 12,
            rate: 100,
            tax: { id: "tax-ppn", rate: 11 },
          },
        ],
      },
    });
    render(<Form />);

    // 2 baris x (12 x 100) = 2400 dasar, DPP 2200, pajak 242, total 2642
    expect(screen.getAllByDisplayValue("2400").length).toBeGreaterThan(0);
    expect(screen.getAllByDisplayValue("2200").length).toBeGreaterThan(0);
    expect(screen.getAllByDisplayValue("242").length).toBeGreaterThan(0);
    expect(screen.getAllByDisplayValue("2642").length).toBeGreaterThan(0);
  });

  it("kolom item multi-model: main 'Item PO' + sub baris receipt (filter PO) + sub ItemVariant (notIn id varian PO)", () => {
    formPageState = makeFormPageState({
      data: {
        purchase_order: {
          id: 10,
          items: [
            { id: 1, item: { id: "var-po-1" } },
            { id: 2, item: { id: "var-po-2" } },
          ],
        },
        items: [{ id: "r1" }],
      },
    });
    render(<Form />);
    cell("purchase_order_item", { dataRow: { id: "r1" } });

    const props = itemLinkPropsSpy.mock.calls.at(-1)[0];
    expect(props.mainLabel).toBe(
      "finances.purchaseInvoice.columns.item.group_po",
    );
    expect(props.subModels).toHaveLength(2);
    expect(props.subModels[0]).toMatchObject({
      model: RECEIPT_MODEL,
      filters: { purchase_order_id: 10 },
      disabledNavigation: true,
    });
    expect(props.subModels[1]).toMatchObject({
      model: VARIANT_MODEL,
      filters: { id: { notIn: ["var-po-1", "var-po-2"] } },
    });
  });

  it("memilih opsi baris receipt -> baris receipt: tanpa PO Item, rate dikosongkan", async () => {
    const setData = vi.fn();
    formPageState = makeFormPageState({
      data: { purchase_order: { id: 10 }, items: [{ id: "r1" }] },
    });
    render(<Form />);
    const option = {
      id: "ri-1",
      thisModel: RECEIPT_MODEL,
      item: { id: "v9" },
      unit: { id: "u1" },
      conversion_factor: 1,
      quantity: 6,
    };

    render(
      <div>
        {itemColumns()
          .find((c) => c.name === "purchase_order_item")
          .cell({ dataRow: { id: "r1" }, setData, attributes: {} })}
      </div>,
    );
    globalThis.__linkModelPayloads["purchase-order-item-link"] = option;
    await userEvent.click(
      screen.getAllByTestId("purchase-order-item-link").at(-1),
    );

    expect(setData).toHaveBeenCalledWith(
      expect.objectContaining({
        purchase_order_item: null,
        purchase_order_item_id: null,
        purchase_receipt_item: option,
        item: option.item,
        quantity: 6,
        rate: undefined,
      }),
    );
  });

  it("memilih opsi ItemVariant -> item bebas: satuan default varian, qty 1", async () => {
    const setData = vi.fn();
    formPageState = makeFormPageState({
      data: { purchase_order: { id: 10 }, items: [{ id: "r1" }] },
    });
    render(<Form />);
    const option = {
      id: "v1",
      thisModel: VARIANT_MODEL,
      default_uom: { id: "iu", conversion_factor: 2 },
    };

    render(
      <div>
        {itemColumns()
          .find((c) => c.name === "purchase_order_item")
          .cell({ dataRow: { id: "r1" }, setData, attributes: {} })}
      </div>,
    );
    globalThis.__linkModelPayloads["purchase-order-item-link"] = option;
    await userEvent.click(
      screen.getAllByTestId("purchase-order-item-link").at(-1),
    );

    expect(setData).toHaveBeenCalledWith(
      expect.objectContaining({
        purchase_receipt_item: null,
        item: option,
        unit: option.default_uom,
        conversion_factor: 2,
        quantity: 1,
        rate: undefined,
      }),
    );
  });

  it("memilih opsi PO Item -> baris normal: sumber lain dikosongkan", async () => {
    const setData = vi.fn();
    formPageState = makeFormPageState({
      data: { purchase_order: { id: 10 }, items: [{ id: "r1" }] },
    });
    render(<Form />);
    const option = {
      id: 5,
      thisModel: PO_ITEM_MODEL,
      unbilled_quantity: 4,
      rate: 900,
      unit: { id: "u" },
    };

    render(
      <div>
        {itemColumns()
          .find((c) => c.name === "purchase_order_item")
          .cell({
            dataRow: { id: "r1", item: { id: "stray" } },
            setData,
            attributes: {},
          })}
      </div>,
    );
    globalThis.__linkModelPayloads["purchase-order-item-link"] = option;
    await userEvent.click(
      screen.getAllByTestId("purchase-order-item-link").at(-1),
    );

    expect(setData).toHaveBeenCalledWith(
      expect.objectContaining({
        purchase_order_item: option,
        purchase_receipt_item: null,
        item: null,
        quantity: 4,
        rate: 900,
      }),
    );
  });

  it("sel quantity/rate/unit aktif untuk baris receipt & item bebas, nonaktif untuk baris kosong", () => {
    formPageState = makeFormPageState({
      data: { purchase_order: { id: 10 }, items: [] },
    });
    render(<Form />);

    const disabledOf = (rowData) => {
      const { container, unmount } = cell("quantity", {
        dataRow: rowData,
        data: 1,
      });
      const disabled = container.querySelector("input").disabled;
      unmount();

      return disabled;
    };

    expect(disabledOf({})).toBe(true);
    expect(disabledOf({ purchase_receipt_item: { id: "r" } })).toBe(false);
    expect(disabledOf({ item: { id: "v" } })).toBe(false);
    expect(disabledOf({ purchase_order_item: { id: 1 } })).toBe(false);
  });

  it("filter satuan: item_id dari PO Item > baris receipt > item bebas", () => {
    formPageState = makeFormPageState({ data: { items: [] } });
    render(<Form />);
    const unitFilter = (dataRow) => {
      const { container, unmount } = cell("unit", { dataRow, data: null });
      const filters = container
        .querySelector('[data-testid="item-unit-link"]')
        .getAttribute("data-filters");
      unmount();

      return JSON.parse(filters);
    };

    expect(unitFilter({ item: { item_id: 3 } })).toEqual({ item_id: 3 });
    expect(
      unitFilter({
        purchase_receipt_item: { item: { item_id: 2 } },
        item: { item_id: 3 },
      }),
    ).toEqual({ item_id: 2 });
    expect(
      unitFilter({
        purchase_order_item: { item: { item_id: 1 } },
        purchase_receipt_item: { item: { item_id: 2 } },
      }),
    ).toEqual({ item_id: 1 });
  });
});

describe("PurchaseInvoice Form: DPP dan pajak potong dari versi aturan (Requirement 12.4 dan 12.8)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    globalThis.__linkModelPayloads = {};
    usePageMock.mockReturnValue({
      props: {
        preferences: { default_currency_id: "idr" },
        taxRuleVersions: TAX_RULE_VERSIONS,
      },
    });
    getDataModelMock.mockResolvedValue([]);
    lastDefaultValueArg = undefined;
  });

  describe("tampilan mengikuti versi aturan pajak baris", () => {
    const dppColumn = () =>
      formTablePropsSpy.mock.calls
        .at(-1)[0]
        .columns.find((column) => column.name === "dpp_amount");

    const row = (tax) => ({
      purchase_order_item: { id: 1 },
      quantity: 10,
      rate: 100,
      tax,
    });

    it("kolom dan ringkasan DPP disembunyikan bila semua baris tanpa pajak atau berfaktor 1/1", () => {
      formPageState = makeFormPageState({
        data: { items: [row(null), row({ id: "tax-flat", rate: 10 })] },
      });
      render(<Form />);

      expect(dppColumn().show).toBe(false);
      expect(
        screen.queryByText(/finances\.purchaseInvoice\.columns\.dpp_amount/),
      ).not.toBeInTheDocument();
    });

    it("sel DPP kosong untuk baris tanpa pajak dan terisi untuk baris berfaktor selain 1/1", () => {
      formPageState = makeFormPageState({
        data: { items: [row(null), row({ id: "tax-ppn", rate: 11 })] },
      });
      render(<Form />);

      expect(dppColumn().show).toBe(true);
      expect(
        dppColumn().cell({ data: 1000, dataRow: row(null), attributes: {} }),
      ).toBeNull();
      expect(
        dppColumn().cell({
          data: 916.67,
          dataRow: row({ id: "tax-ppn" }),
          attributes: {},
        }).props.value,
      ).toBe(916.67);
    });

    it("faktor DPP berasal dari versi aturan, bukan 11/12 tetap (faktor 1/2)", () => {
      formPageState = makeFormPageState({
        data: { items: [row({ id: "tax-half", rate: 999 })] },
      });
      render(<Form />);

      // basis 1000, faktor 1/2 -> DPP 500, tarif versi 10% -> pajak 50, total 1050
      expect(screen.getAllByDisplayValue("500").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("50").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("1050").length).toBeGreaterThan(0);
    });

    it("pajak withholding tidak menambah total dan tampil sebagai pemotongan terpisah", () => {
      formPageState = makeFormPageState({
        data: { items: [row({ id: "tax-pph", rate: 2 })] },
      });
      render(<Form />);

      // basis 1000, PPh 2% = 20 dipotong: total 980, pajak penambah 0
      expect(screen.getAllByDisplayValue("20").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("980").length).toBeGreaterThan(0);
    });
  });

  describe("banyak pajak per baris (spek finance-multi-tax-per-item, Requirement 10)", () => {
    // Satu baris jasa: PPN 12% (DPP 11/12, kategori PPN) + PPh 23 2% (potong, DPP 1/1).
    const PPN12 = {
      id: "tax-ppn",
      name: "PPN 12%",
      rate: 12,
      category: "ppn_standard",
    };
    const PPH23 = {
      id: "tax-pph",
      name: "PPh 23",
      rate: 2,
      category: "pph_23",
    };
    const MULTI_VERSIONS = [
      {
        id: "ver-ppn12",
        tax_id: "tax-ppn",
        status: "active",
        effective_from: "2000-01-01",
        effective_to: null,
        rate: 12,
        dpp_numerator: 11,
        dpp_denominator: 12,
        behavior: "additive",
      },
      {
        id: "ver-pph23",
        tax_id: "tax-pph",
        status: "active",
        effective_from: "2000-01-01",
        effective_to: null,
        rate: 2,
        dpp_numerator: 1,
        dpp_denominator: 1,
        behavior: "withholding",
      },
    ];
    const serviceLine = {
      id: 1,
      purchase_order_item: { id: "poi-1" },
      quantity: 1,
      rate: 1000000,
      taxes: [PPN12, PPH23],
    };
    const mount = (data = {}, extra = {}) => {
      usePageMock.mockReturnValue({
        props: {
          preferences: { default_currency_id: "idr" },
          taxRuleVersions: MULTI_VERSIONS,
        },
      });
      formPageState = makeFormPageState({
        data: { items: [], ...data },
        ...extra,
      });
      return render(<Form />);
    };
    const columns = () => formTablePropsSpy.mock.calls.at(-1)[0].columns;
    const taxColumn = () => columns().find((c) => c.name === "taxes");

    it("mapItem: PPN 12% (DPP 11/12) + PPh 23 2% potong -> dpp, pajak penambah, potongan, dan amount", () => {
      mount();
      const { mapItem } = formTablePropsSpy.mock.calls.at(-1)[0];
      const result = mapItem({
        item: serviceLine,
        dataTable: [serviceLine],
        index: 0,
      });

      expect(result.discount_amount).toBe(0);
      expect(result.dpp_amount).toBeCloseTo(1000000 * (11 / 12), 2);
      expect(result.tax_amount).toBeCloseTo(110000, 2);
      expect(result.withholding_amount).toBeCloseTo(20000, 2);
      // amount item = net + pajak penambah (pajak potong tidak masuk amount item).
      expect(result.amount).toBeCloseTo(1110000, 2);
      expect(result.tax_lines.map((line) => line.name)).toEqual([
        "PPN 12%",
        "PPh 23",
      ]);
    });

    it("mapItem: satu pajak (bentuk lama `tax`) identik dengan `taxes` berisi satu pajak", () => {
      mount();
      const { mapItem } = formTablePropsSpy.mock.calls.at(-1)[0];
      const legacy = { id: 1, quantity: 2, rate: 500, tax: PPN12 };
      const multi = { id: 1, quantity: 2, rate: 500, taxes: [PPN12] };
      const a = mapItem({ item: legacy, dataTable: [legacy], index: 0 });
      const b = mapItem({ item: multi, dataTable: [multi], index: 0 });

      expect(b.tax_amount).toBe(a.tax_amount);
      expect(b.dpp_amount).toBe(a.dpp_amount);
      expect(b.amount).toBe(a.amount);
    });

    it("header: Jumlah Dasar, DPP, pajak penambah, potongan, dan total dari banyak pajak", () => {
      mount({ items: [serviceLine] });

      // net 1.000.000; DPP 916.666,67 (PPN); pajak 110.000; potong 20.000; total 1.090.000.
      expect(screen.getAllByDisplayValue("1000000").length).toBeGreaterThan(0);
      expect(
        screen.getAllByDisplayValue("916666.6666666666").length,
      ).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("110000").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("20000").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("1090000").length).toBeGreaterThan(0);
    });

    it("header: diskon dokumen grand_total memakai tarif efektif penambah baris", () => {
      mount({
        items: [serviceLine],
        discount_on: "grand_total",
        discount_rate: 0,
        discount_amount: 111000,
        latestDiscountKey: "discount_amount",
      });

      // tarif efektif 12% x 11/12 = 11%: reduksi basis = 111.000 / 1,11 = 100.000 -> net 900.000; pajak penambah = 900.000 x 11/12 x 12% = 99.000.
      expect(screen.getAllByDisplayValue("900000").length).toBeGreaterThan(0);
      expect(screen.getAllByDisplayValue("99000").length).toBeGreaterThan(0);
    });

    it("ringkasan per pajak tampil bila ada lebih dari satu pajak (nama, tarif, jumlah)", () => {
      mount({ items: [serviceLine] });

      const rows = screen.getAllByTestId("tax-summary-row");
      expect(rows).toHaveLength(2);
      expect(rows[0]).toHaveTextContent("PPN 12% (12%)");
      expect(rows[1]).toHaveTextContent("PPh 23 (2%)");
    });

    it("tanpa banyak pajak (satu pajak) ringkasan per pajak tidak ditampilkan", () => {
      mount({ items: [{ ...serviceLine, taxes: [PPN12] }] });

      expect(screen.queryByTestId("tax-summary")).not.toBeInTheDocument();
    });

    it("kolom pajak: TaxLinkModel multiple menulis taxes + Pajak Utama; baris lama `tax` jadi satu chip", () => {
      mount();
      const setRow = vi.fn();
      const cell = taxColumn().cell(
        {
          dataRow: serviceLine,
          data: undefined,
          setData: setRow,
          attributes: { required: true },
        },
        0,
      );
      const picker = cell.props.children[0];

      expect(picker.props.multiple).toBe(true);
      expect(picker.props.value).toEqual([PPN12, PPH23]);
      picker.props.onValueChange([PPH23, PPN12]);
      expect(setRow).toHaveBeenCalledWith({
        taxes: [PPH23, PPN12],
        tax: PPH23,
        tax_rate: 2,
      });

      const legacyCell = taxColumn().cell(
        {
          dataRow: { id: 2, tax: PPN12 },
          data: undefined,
          setData: vi.fn(),
          attributes: {},
        },
        0,
      );
      expect(legacyCell.props.children[0].props.value).toEqual([PPN12]);
    });

    it("galat server items.N.taxes dan items.N.taxes.M tampil pada sel pajak baris", () => {
      mount(
        { items: [serviceLine] },
        { errors: { "items.0.taxes": "Hanya satu PPN." } },
      );
      const cellFor = () =>
        taxColumn().cell(
          {
            dataRow: serviceLine,
            data: undefined,
            setData: vi.fn(),
            attributes: {},
          },
          0,
        );
      expect(cellFor().props.children[1].props.message).toBe("Hanya satu PPN.");
    });

    it("kolom DPP tampil bila salah satu pajak penambah berfaktor selain 1/1; tersembunyi bila hanya pajak potong", () => {
      mount({ items: [serviceLine] });
      const dpp = columns().find((c) => c.name === "dpp_amount");
      expect(dpp.show).toBe(true);
      expect(
        dpp.cell({ data: 916666.67, dataRow: serviceLine, attributes: {} })
          .props.value,
      ).toBe(916666.67);

      mount({
        items: [
          {
            id: 1,
            purchase_order_item: { id: "poi-1" },
            quantity: 1,
            rate: 1000,
            taxes: [PPH23],
          },
        ],
      });
      expect(columns().find((c) => c.name === "dpp_amount").show).toBe(false);
    });

    it("memilih baris PO menyalin seluruh pajak baris sumber ke `taxes` (satu pajak lama -> satu elemen)", () => {
      mount({ purchase_order: { id: 9 }, items: [{ id: 1 }] });
      const itemCol = columns().find((c) => c.name === "purchase_order_item");
      const setRow = vi.fn();
      const picker = () =>
        itemCol.cell({ dataRow: { id: 1 }, setData: setRow, attributes: {} })
          .props.children.props ??
        itemCol.cell({ dataRow: { id: 1 }, setData: setRow, attributes: {} })
          .props.children[0].props;

      picker().onValueChange({
        id: 500,
        unbilled_quantity: 1,
        rate: 1000,
        taxes: [PPN12, PPH23],
        tax: PPN12,
      });
      expect(setRow).toHaveBeenLastCalledWith(
        expect.objectContaining({ taxes: [PPN12, PPH23], tax: PPN12 }),
      );

      picker().onValueChange({ id: 501, tax: PPH23 });
      expect(setRow).toHaveBeenLastCalledWith(
        expect.objectContaining({ taxes: [PPH23], tax: PPH23 }),
      );
    });
  });
  describe("alasan kurs ketikan (U-10-2)", () => {
    const LABEL = "finances.purchaseInvoice.exchange_rate_override_reason";
    const mount = ({ canOverrideRate, currency = "usd", setData }) => {
      usePageMock.mockReturnValue({
        props: {
          preferences: { default_currency_id: "idr" },
          taxRuleVersions: TAX_RULE_VERSIONS,
          rateSettings: { canOverrideRate },
        },
      });
      formPageState = makeFormPageState({
        data: { items: [], currency: { code: currency }, exchange_rate: 15000 },
        setData,
      });
      render(<Form />);
    };

    it("menampilkan isian alasan untuk pengguna berizin pada mata uang asing", () => {
      mount({ canOverrideRate: true });

      expect(screen.getByRole("textbox", { name: LABEL })).toBeInTheDocument();
    });

    it("menyembunyikan isian alasan tanpa izin", () => {
      mount({ canOverrideRate: false });

      expect(screen.queryByRole("textbox", { name: LABEL })).toBeNull();
    });

    it("menyembunyikan isian alasan pada mata uang dasar", () => {
      mount({ canOverrideRate: true, currency: "idr" });

      expect(screen.queryByRole("textbox", { name: LABEL })).toBeNull();
    });

    it("menulis alasan ke exchange_rate_override_reason", async () => {
      const setData = vi.fn();
      mount({ canOverrideRate: true, setData });

      await userEvent.type(screen.getByRole("textbox", { name: LABEL }), "K");

      expect(setData).toHaveBeenCalledWith(
        "exchange_rate_override_reason",
        "K",
      );
    });
  });
});
