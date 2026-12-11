import { describe, expect, it, vi, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

// ============================================================================
// Show.jsx (100 baris) adalah halaman detail Sales Invoice. Jauh lebih
// sederhana dibanding Show.jsx PurchaseOrders/SalesOrders (295/402 baris) --
// ia MENG-COMPOSE <FormPage><Form/></FormPage> (FormPage sudah py test
// sendiri di FormPage.rtl.test.jsx, Form.jsx SalesInvoice sudah py test
// sendiri di Form.rtl.test.jsx) PLUS logic UI unik miliknya sendiri:
// - Tidak ada QtyBadge/ItemsQtyTable/RentalDurationTable, tidak ada dialog
//   konfirmasi (Sync Items/Mark Done), tidak ada router.post, tidak ada
//   prop `flash`/banner error. Show.jsx SalesInvoice HANYA berisi satu
//   dropdown "Actions" dengan 2 opsi Link statis (Create Payment Entry,
//   Create Credit Note) yang gating-nya murni kondisional.
// - controls(): dropdown Actions HANYA muncul kalau salesInvoice.submitted_at
//   ada, DAN isValidStatus(status) true (yaitu status BUKAN salah satu dari
//   draft/canceled/rejected/deleted/closed/need_approval/inactive), DAN
//   (opsi Payment Entry ATAU opsi Credit Note bisa ditampilkan):
//   - Opsi "Create Payment Entry": muncul kalau status masuk
//     [unpaid, partially_paid, returned].
//   - Opsi "Create Credit Note": muncul kalau !is_return DAN
//     calculateArray(items, "unreturned_quantity", "+") > 0.
// - disabled={salesInvoice?.submitted_at} diteruskan ke FormPage (nilai raw
//   string tanggal, bukan boolean eksplisit -- FormPage asli menerima truthy
//   value apa adanya).
//
// FormPage & Form DISTUB sebagai black-box -- test ini TIDAK meretest logic
// internal keduanya, hanya memverifikasi Show.jsx merender & menyambungkan
// props dengan benar, dan bahwa logic UNIK (gating dropdown & opsi di
// dalamnya) di Show.jsx sendiri berperilaku benar.
// ============================================================================

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));
// Props halaman bisa diubah per test (mis. prop `taxInvoice` dari server).
const page = vi.hoisted(() => ({ props: { flash: {} } }));
vi.mock("@inertiajs/react", () => ({
  usePage: () => page,
}));

window.route = (name, params) =>
  params !== undefined ? `${name}/${JSON.stringify(params)}` : name;

// --- @/Pages/Core/FormPage ---------------------------------------------------
// FormPage asli sudah py test sendiri (FormPage.rtl.test.jsx). Show.jsx
// MENG-COMPOSE <FormPage> LANGSUNG sebagai komponen -- distub jadi wrapper
// sederhana yang merender controls()/children apa adanya, plus mengekspos
// props penting (isCreate/disabled) lewat data-testid supaya bisa
// diverifikasi tanpa merender FormPage asli yang berat (AppLayout, useForm,
// dsb).
vi.mock("@/Pages/Core/FormPage", () => ({
  FormPage: ({ isCreate, disabled, controls, cancelNote, children }) => (
    <div data-testid="stub-form-page">
      <div data-testid="form-page-cancel-note">{cancelNote}</div>
      <div data-testid="form-page-meta">
        {JSON.stringify({ isCreate: !!isCreate, disabled: !!disabled })}
      </div>
      <div data-testid="form-page-controls">
        {typeof controls === "function" ? controls() : controls}
      </div>
      <div data-testid="form-page-children">{children}</div>
    </div>
  ),
}));

// --- ./Form -------------------------------------------------------------
// Form.jsx SalesInvoice sudah py test sendiri (Form.rtl.test.jsx) -- distub
// sebagai black-box testid, tidak diretest di sini.
vi.mock("./Form", () => ({
  default: () => <div data-testid="stub-form" />,
}));

// --- @/Components/Link ----------------------------------------------------
// Link.jsx (dipakai dropdown "Buat Payment Entry"/"Buat Credit Note")
// memakai router/shouldIntercept dari @inertiajs/core plus
// useIsDirtyForm/useAlertDraftForm -- di luar scope test Show.jsx (Link
// sendiri komponen generik). Distub jadi <a> sederhana yang menangkap href
// supaya assertion cukup memverifikasi Show.jsx meneruskan route() yang
// benar, tanpa menyeret seluruh chain useIsDirtyForm/@inertiajs/core.
vi.mock("@/Components/Link", () => ({
  default: ({ href, children }) => <a href={href}>{children}</a>,
}));

// RelationPanels butuh konteks Inertia (usePage, Deferred); diuji terpisah di RelationPanels.rtl.test.jsx.
vi.mock("@/Pages/Core/Components/RelationPanels", () => ({
  default: () => null,
}));

// PostedAccountsPanel butuh konteks FormPage dan Inertia; diuji terpisah di PostedAccountsPanel.rtl.test.jsx.
vi.mock("@/Pages/Finances/Components/PostedAccountsPanel", () => ({
  default: ({ isNew }) => (
    <div data-testid="posted-accounts-panel" data-new={String(!!isNew)} />
  ),
}));

// TaxBreakdownPanel butuh konteks FormPage dan Inertia; diuji terpisah di TaxBreakdownPanel.rtl.test.jsx.
vi.mock("@/Pages/Finances/Components/TaxBreakdownPanel", () => ({
  default: ({ isNew }) => (
    <div data-testid="tax-breakdown-panel" data-new={String(!!isNew)} />
  ),
}));

// AllocationPanel butuh konteks FormPage dan Inertia; diuji terpisah di AllocationPanel.rtl.test.jsx.
vi.mock("@/Pages/Finances/Components/Settlement/AllocationPanel", () => ({
  default: ({ documentType, documentId }) => (
    <div
      data-testid="allocation-panel"
      data-type={documentType}
      data-id={String(documentId)}
    />
  ),
}));

// Panel dan dialog Faktur Pajak diuji terpisah di Components/TaxInvoice; di sini hanya penyambungannya.
vi.mock("@/Pages/Finances/Components/TaxInvoice/TaxInvoicePanel", () => ({
  default: ({ isNew }) => (
    <div data-testid="tax-invoice-panel" data-new={String(!!isNew)} />
  ),
}));
vi.mock("@/Pages/Finances/Components/TaxInvoice/TaxInvoiceDialog", () => ({
  default: ({ open, mode, url }) =>
    open ? (
      <div data-testid="tax-dialog" data-mode={mode} data-url={url} />
    ) : null,
}));
vi.mock(
  "@/Pages/Finances/Components/TaxInvoice/TaxInvoiceCancelDialog",
  () => ({
    default: ({ open, url }) =>
      open ? <div data-testid="tax-cancel-dialog" data-url={url} /> : null,
  }),
);

import Show from "./Show";

function baseSalesInvoice(overrides = {}) {
  return {
    id: 7,
    status: "unpaid",
    submitted_at: "2026-08-01T00:00:00Z",
    is_return: false,
    items: [],
    ...overrides,
  };
}

describe("Show (SalesInvoice)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    page.props = { flash: {} };
  });

  it("memasang panel alokasi hanya pada invoice yang sudah diajukan", () => {
    const { unmount } = render(<Show salesInvoice={null} defaultData={{}} />);
    expect(screen.queryByTestId("allocation-panel")).not.toBeInTheDocument();
    unmount();

    render(<Show salesInvoice={baseSalesInvoice()} defaultData={{}} />);
    expect(screen.getByTestId("allocation-panel")).toHaveAttribute(
      "data-type",
      "salesInvoice",
    );
  });

  // --- Compose FormPage + Form dasar ----------------------------------------
  describe("compose FormPage + Form", () => {
    it("mode create (salesInvoice null): isCreate=true diteruskan ke FormPage, tidak ada controls", () => {
      render(<Show salesInvoice={null} defaultData={{}} />);

      expect(screen.getByTestId("form-page-meta")).toHaveTextContent(
        JSON.stringify({ isCreate: true, disabled: false }),
      );
      expect(screen.getByTestId("stub-form")).toBeInTheDocument();
      expect(
        screen.queryByRole("button", { name: /core.form.actions/ }),
      ).not.toBeInTheDocument();
    });

    it("memasang panel Rincian Pajak: baru pada mode create, tersimpan pada mode edit", () => {
      const { unmount } = render(<Show salesInvoice={null} defaultData={{}} />);
      expect(screen.getByTestId("tax-breakdown-panel")).toHaveAttribute(
        "data-new",
        "true",
      );
      unmount();

      render(
        <Show salesInvoice={baseSalesInvoice()} defaultData={undefined} />,
      );
      expect(screen.getByTestId("tax-breakdown-panel")).toHaveAttribute(
        "data-new",
        "false",
      );
    });

    it("mode edit belum submit: isCreate=false, disabled=false (submitted_at kosong), tidak ada controls", () => {
      const salesInvoice = {
        id: 1,
        status: "unpaid",
        submitted_at: null,
        is_return: false,
        items: [],
      };
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      expect(screen.getByTestId("form-page-meta")).toHaveTextContent(
        JSON.stringify({ isCreate: false, disabled: false }),
      );
      expect(
        screen.queryByRole("button", { name: /core.form.actions/ }),
      ).not.toBeInTheDocument();
    });

    it("submitted_at ada: disabled=true diteruskan ke FormPage", () => {
      const salesInvoice = baseSalesInvoice({ status: "draft" });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      expect(screen.getByTestId("form-page-meta")).toHaveTextContent(
        JSON.stringify({ isCreate: false, disabled: true }),
      );
    });

    it("meneruskan defaultData ke FormPage tanpa crash (props lain seperti ignoreDraft/name/submitable tidak diekspos stub, cukup verifikasi render tetap normal)", () => {
      render(<Show salesInvoice={null} defaultData={{ foo: "bar" }} />);
      expect(screen.getByTestId("stub-form")).toBeInTheDocument();
    });
  });

  // --- controls(): gating utama dropdown Actions -----------------------------
  describe("controls() -- gating dropdown Actions", () => {
    it("tidak submitted_at: dropdown Actions tidak muncul sama sekali", () => {
      const salesInvoice = {
        id: 1,
        status: "unpaid",
        submitted_at: null,
        is_return: false,
        items: [],
      };
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      expect(
        screen.queryByRole("button", { name: /core.form.actions/ }),
      ).not.toBeInTheDocument();
    });

    it.each([
      "draft",
      "canceled",
      "rejected",
      "deleted",
      "closed",
      "need_approval",
      "inactive",
    ])(
      "status tidak valid (isValidStatus false) '%s': dropdown Actions tidak muncul",
      (status) => {
        const salesInvoice = baseSalesInvoice({ status });
        render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

        expect(
          screen.queryByRole("button", { name: /core.form.actions/ }),
        ).not.toBeInTheDocument();
      },
    );

    it("submitted_at ada, status valid tapi bukan status payment (is_return=true): dropdown Actions tidak muncul karena kedua opsi false", () => {
      const salesInvoice = baseSalesInvoice({
        status: "paid",
        is_return: true,
        items: [{ id: 1, unreturned_quantity: 5 }],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      expect(
        screen.queryByRole("button", { name: /core.form.actions/ }),
      ).not.toBeInTheDocument();
    });

    it("submitted_at ada, status valid, is_return=false, items kosong (calculateArray=0): dropdown Actions tidak muncul karena kedua opsi false", () => {
      const salesInvoice = baseSalesInvoice({
        status: "paid",
        is_return: false,
        items: [],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      expect(
        screen.queryByRole("button", { name: /core.form.actions/ }),
      ).not.toBeInTheDocument();
    });
  });

  // --- Opsi "Create Payment Entry" -------------------------------------------
  describe("dropdown Actions -- opsi Create Payment Entry", () => {
    it.each(["unpaid", "partially_paid", "returned"])(
      "status '%s': opsi Create Payment Entry muncul, mengarah ke route paymentEntries.create + ref",
      async (status) => {
        const user = userEvent.setup({ delay: null });
        const salesInvoice = baseSalesInvoice({ id: 42, status });
        render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

        await user.click(
          screen.getByRole("button", { name: /core.form.actions/ }),
        );

        const link = await screen.findByText(
          "finances.salesInvoice.actions.create_payment_entry",
        );
        expect(link.closest("a")).toHaveAttribute(
          "href",
          `paymentEntries.create/${JSON.stringify({ ref: "salesInvoice/42" })}`,
        );
      },
    );

    it("status 'paid' (di luar daftar payment): opsi Create Payment Entry tidak muncul", async () => {
      const user = userEvent.setup({ delay: null });
      // Supaya dropdown tetap muncul, penuhi opsi credit note (is_return
      // false + unreturned_quantity > 0).
      const salesInvoice = baseSalesInvoice({
        status: "paid",
        is_return: false,
        items: [{ id: 1, unreturned_quantity: 3 }],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      expect(
        screen.queryByText(
          "finances.salesInvoice.actions.create_payment_entry",
        ),
      ).not.toBeInTheDocument();
    });
  });

  // --- Opsi "Create Credit Note" ---------------------------------------------
  describe("dropdown Actions -- opsi Create Credit Note", () => {
    it("is_return=false dan ada unreturned_quantity (>0): opsi Create Credit Note muncul, mengarah ke route salesInvoices.create + ref", async () => {
      const user = userEvent.setup({ delay: null });
      const salesInvoice = baseSalesInvoice({
        id: 55,
        status: "paid",
        is_return: false,
        items: [{ id: 1, unreturned_quantity: 4 }],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      const link = await screen.findByText(
        "finances.salesInvoice.actions.create_credit_note",
      );
      expect(link.closest("a")).toHaveAttribute(
        "href",
        `salesInvoices.create/${JSON.stringify({ ref: "salesInvoice/55" })}`,
      );
    });

    // `items` berisi baris biasa dan baris aset; keduanya dihitung untuk kelayakan nota kredit.
    it("hanya baris aset yang masih punya unreturned_quantity: opsi Create Credit Note tetap muncul", async () => {
      const user = userEvent.setup({ delay: null });
      const salesInvoice = baseSalesInvoice({
        id: 56,
        status: "paid",
        is_return: false,
        items: [
          { id: 1, unreturned_quantity: 0 },
          { id: 2, unreturned_quantity: 3 },
        ],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      const link = await screen.findByText(
        "finances.salesInvoice.actions.create_credit_note",
      );
      expect(link.closest("a")).toHaveAttribute(
        "href",
        `salesInvoices.create/${JSON.stringify({ ref: "salesInvoice/56" })}`,
      );
    });

    it("is_return=true: opsi Create Credit Note tidak muncul meski unreturned_quantity > 0", async () => {
      const user = userEvent.setup({ delay: null });
      const salesInvoice = baseSalesInvoice({
        status: "unpaid",
        is_return: true,
        items: [{ id: 1, unreturned_quantity: 4 }],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      // Dropdown tetap muncul karena opsi payment entry (status unpaid).
      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      expect(
        screen.queryByText("finances.salesInvoice.actions.create_credit_note"),
      ).not.toBeInTheDocument();
    });

    it("is_return=false tapi total unreturned_quantity 0 (semua sudah diretur): opsi Create Credit Note tidak muncul", async () => {
      const user = userEvent.setup({ delay: null });
      const salesInvoice = baseSalesInvoice({
        status: "unpaid",
        is_return: false,
        items: [{ id: 1, unreturned_quantity: 0 }],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      // Dropdown tetap muncul karena opsi payment entry (status unpaid).
      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      expect(
        screen.queryByText("finances.salesInvoice.actions.create_credit_note"),
      ).not.toBeInTheDocument();
    });

    it("is_return=false tapi total unreturned_quantity negatif (over-return, edge case): opsi Create Credit Note tidak muncul (hanya > 0 yang menampilkan)", async () => {
      const user = userEvent.setup({ delay: null });
      const salesInvoice = baseSalesInvoice({
        status: "unpaid",
        is_return: false,
        items: [{ id: 1, unreturned_quantity: -2 }],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      expect(
        screen.queryByText("finances.salesInvoice.actions.create_credit_note"),
      ).not.toBeInTheDocument();
    });

    it("menjumlahkan unreturned_quantity dari banyak item (calculateArray sum, bukan cuma item pertama)", async () => {
      const user = userEvent.setup({ delay: null });
      const salesInvoice = baseSalesInvoice({
        id: 9,
        status: "paid",
        is_return: false,
        items: [
          { id: 1, unreturned_quantity: 0 },
          { id: 2, unreturned_quantity: -1 },
          { id: 3, unreturned_quantity: 2 },
        ],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      // Total = 0 + (-1) + 2 = 1 > 0 -> opsi Create Credit Note muncul.
      expect(
        await screen.findByText(
          "finances.salesInvoice.actions.create_credit_note",
        ),
      ).toBeInTheDocument();
    });
  });

  // --- Kedua opsi tampil bersamaan --------------------------------------------
  describe("dropdown Actions -- kedua opsi bersamaan", () => {
    it("status 'partially_paid' dan is_return=false dengan unreturned_quantity > 0: kedua opsi (Payment Entry & Credit Note) muncul sekaligus", async () => {
      const user = userEvent.setup({ delay: null });
      const salesInvoice = baseSalesInvoice({
        id: 20,
        status: "partially_paid",
        is_return: false,
        items: [{ id: 1, unreturned_quantity: 6 }],
      });
      render(<Show salesInvoice={salesInvoice} defaultData={{}} />);

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      expect(
        await screen.findByText(
          "finances.salesInvoice.actions.create_payment_entry",
        ),
      ).toBeInTheDocument();
      expect(
        screen.getByText("finances.salesInvoice.actions.create_credit_note"),
      ).toBeInTheDocument();
    });
  });

  // --- Aksi Faktur Pajak (spek finance-tax-invoice-issue, Task 3.2) ----------------
  describe("aksi Faktur Pajak", () => {
    const tax = (overrides = {}) => ({
      can_record: false,
      can_cancel: false,
      can_replace: false,
      active: null,
      ...overrides,
    });

    it("menu Aksi muncul untuk faktur lunas hanya karena aksi Faktur Pajak, dan hanya aksi yang berlaku", async () => {
      const user = userEvent.setup({ delay: null });
      page.props = { flash: {}, taxInvoice: tax({ can_record: true }) };
      render(
        <Show
          salesInvoice={baseSalesInvoice({ status: "paid" })}
          defaultData={{}}
        />,
      );

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      expect(
        await screen.findByText("finances.taxInvoice.actions.record"),
      ).toBeInTheDocument();
      expect(
        screen.queryByText("finances.taxInvoice.actions.cancel"),
      ).not.toBeInTheDocument();
      expect(
        screen.queryByText("finances.taxInvoice.actions.replace"),
      ).not.toBeInTheDocument();
      expect(
        screen.queryByText(
          "finances.salesInvoice.actions.create_payment_entry",
        ),
      ).not.toBeInTheDocument();
    });

    it("tanpa aksi Faktur Pajak (izin tidak ada) dan faktur lunas, tidak ada menu Aksi", () => {
      page.props = { flash: {}, taxInvoice: tax() };
      render(
        <Show
          salesInvoice={baseSalesInvoice({ status: "paid" })}
          defaultData={{}}
        />,
      );

      expect(
        screen.queryByRole("button", { name: /core.form.actions/ }),
      ).not.toBeInTheDocument();
    });

    it("faktur yang sudah dibatalkan tetap punya aksi tandai dibatalkan bila Faktur Pajak aktif", async () => {
      const user = userEvent.setup({ delay: null });
      page.props = { flash: {}, taxInvoice: tax({ can_cancel: true }) };
      render(
        <Show
          salesInvoice={baseSalesInvoice({ status: "canceled" })}
          defaultData={{}}
        />,
      );

      await user.click(
        screen.getByRole("button", { name: /core.form.actions/ }),
      );

      expect(
        await screen.findByText("finances.taxInvoice.actions.cancel"),
      ).toBeInTheDocument();
    });

    it.each([
      [
        "can_record",
        "finances.taxInvoice.actions.record",
        "tax-dialog",
        "record",
        "salesInvoices.taxInvoice.record/9",
      ],
      [
        "can_replace",
        "finances.taxInvoice.actions.replace",
        "tax-dialog",
        "replace",
        "salesInvoices.taxInvoice.replace/9",
      ],
      [
        "can_cancel",
        "finances.taxInvoice.actions.cancel",
        "tax-cancel-dialog",
        null,
        "salesInvoices.taxInvoice.cancel/9",
      ],
    ])(
      "%s membuka dialog yang benar dengan rute aksinya",
      async (flag, label, testId, mode, url) => {
        const user = userEvent.setup({ delay: null });
        page.props = { flash: {}, taxInvoice: tax({ [flag]: true }) };
        render(
          <Show salesInvoice={baseSalesInvoice({ id: 9 })} defaultData={{}} />,
        );

        await user.click(
          screen.getByRole("button", { name: /core.form.actions/ }),
        );
        await user.click(await screen.findByText(label));

        const dialog = screen.getByTestId(testId);
        expect(dialog).toHaveAttribute("data-url", url);
        if (mode) {
          expect(dialog).toHaveAttribute("data-mode", mode);
        }
      },
    );

    it("pengingat di dialog batal faktur hanya ada bila ada Faktur Pajak aktif", () => {
      const { unmount } = render(
        <Show salesInvoice={baseSalesInvoice()} defaultData={{}} />,
      );
      expect(
        screen.queryByTestId("tax-invoice-cancel-note"),
      ).not.toBeInTheDocument();
      unmount();

      page.props = {
        flash: {},
        taxInvoice: tax({ active: { serial_number: "010.000-26.00000001" } }),
      };
      render(<Show salesInvoice={baseSalesInvoice()} defaultData={{}} />);
      expect(screen.getByTestId("tax-invoice-cancel-note")).toHaveTextContent(
        "finances.taxInvoice.cancel_invoice_note",
      );
    });

    it("memasang panel Faktur Pajak: baru pada mode create, tersimpan pada mode edit", () => {
      const { unmount } = render(<Show salesInvoice={null} defaultData={{}} />);
      expect(screen.getByTestId("tax-invoice-panel")).toHaveAttribute(
        "data-new",
        "true",
      );
      unmount();

      render(<Show salesInvoice={baseSalesInvoice()} defaultData={{}} />);
      expect(screen.getByTestId("tax-invoice-panel")).toHaveAttribute(
        "data-new",
        "false",
      );
    });
  });
});
