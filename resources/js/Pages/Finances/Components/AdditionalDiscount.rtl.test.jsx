import { describe, expect, it, vi, beforeEach } from "vitest";
import { render as rtlRender, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { useState } from "react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => `TR:${key}` }),
}));

const usePageMock = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
}));

// FormPageContent hanya dipakai sebagai wrapper tab/collapsible di sini --
// bukan concern AdditionalDiscount, jadi disederhanakan jadi <div> agar
// children (form fields) tetap dirender tanpa perlu Tabs provider asli.
// FormPageContext dibiarkan context React sungguhan supaya useCanUpdate
// (dipakai FormInput) tidak error walau tidak dibungkus provider (defaultnya
// undefined -> resolveCanUpdate menganggap boleh update). vi.mock factory
// di-hoist ke atas file -- import React di dalam factory sendiri (bukan
// referensi variabel top-level) untuk menghindari error hoisting.
vi.mock("@/Pages/Core/FormPage", async () => {
  const React = await import("react");
  return {
    FormPageContent: ({ children }) => <div>{children}</div>,
    useFormPageMeta: () => undefined,
    FormPageContext: React.createContext(),
  };
});

import AdditionalDiscount from "./AdditionalDiscount";
import { TooltipProvider } from "@/Components/ui/tooltip";

// Select (dipakai utk discount_on) membungkus dirinya dengan <Tooltip>
// internal tanpa provider sendiri -- wajib TooltipProvider manual di sini.
const render = (ui) => rtlRender(<TooltipProvider>{ui}</TooltipProvider>);

const baseProps = {
  data: {},
  setData: vi.fn(),
  netAmount: 1000,
  taxAmount: 100,
  rawNetAmount: 1000,
  rawTaxAmount: 100,
};

describe("AdditionalDiscount", () => {
  beforeEach(() => {
    usePageMock.mockReturnValue({
      props: { preferences: { default_currency_id: "idr" } },
    });
  });

  it("field discount_rate & discount_amount disabled saat discount_on belum dipilih", () => {
    render(<AdditionalDiscount {...baseProps} data={{}} />);

    // FormInput menyalurkan prop `disabled` langsung ke child (NumberInput)
    // lewat cloneElement -- hasilnya elemen input berstatus disabled (native).
    const rateInput = screen.getByPlaceholderText("0.00%");
    expect(rateInput).toBeDisabled();
  });

  it("select discount_on menampilkan opsi net_total & grand_total dan memanggil setDiscount", async () => {
    const user = userEvent.setup({ delay: null });
    const setData = vi.fn();
    render(<AdditionalDiscount {...baseProps} data={{}} setData={setData} />);

    const discountOnSelect = screen.getByPlaceholderText(
      "TR:sales.salesOrder.columns.discount_on.placeholder",
    );
    await user.click(discountOnSelect);

    const netTotalOption = await screen.findByText(
      "TR:sales.salesOrder.columns.discount_on.options.net_total",
    );
    await user.click(netTotalOption);

    expect(setData).toHaveBeenCalled();
    // setDiscount dipanggil dgn functional updater -- jalankan untuk verifikasi
    // hasil transisi discount_on: undefined -> "net_total".
    const updater = setData.mock.calls[0][0];
    const result = updater({ items: [] });
    expect(result.discount_on).toBe("net_total");
  });

  it("total (Total di currency dokumen) hanya tampil setelah discount_on dipilih", () => {
    const { rerender } = render(
      <AdditionalDiscount {...baseProps} data={{}} />,
    );

    expect(
      screen.queryByText(/TR:sales.salesOrder.columns.total/),
    ).not.toBeInTheDocument();

    rerender(
      <TooltipProvider>
        <AdditionalDiscount
          {...baseProps}
          data={{ discount_on: "net_total" }}
        />
      </TooltipProvider>,
    );

    expect(
      screen.getByText(/TR:sales.salesOrder.columns.total/),
    ).toBeInTheDocument();
  });

  it("total dihitung sebagai netAmount + taxAmount (tanpa pengurangan diskon berulang)", () => {
    render(
      <AdditionalDiscount
        {...baseProps}
        netAmount={800}
        taxAmount={80}
        data={{ discount_on: "net_total" }}
      />,
    );

    // NumberInput readOnly menampilkan value terformat -- total 800+80=880.
    const totalInputs = screen.getAllByDisplayValue(/880/);
    expect(totalInputs.length).toBeGreaterThan(0);
  });

  it("faktur mengirim totalnya sendiri (pajak potong dan pembulatan mata uang)", () => {
    render(
      <AdditionalDiscount
        {...baseProps}
        netAmount={800}
        taxAmount={80}
        totalAmount={864}
        data={{ discount_on: "net_total" }}
      />,
    );

    expect(screen.getAllByDisplayValue(/864/).length).toBeGreaterThan(0);
    expect(screen.queryByDisplayValue(/880/)).toBeNull();
  });

  it("menampilkan baris Total tambahan (mata uang default) saat currency dokumen beda dari default", () => {
    render(
      <AdditionalDiscount
        {...baseProps}
        data={{
          discount_on: "net_total",
          currency: { code: "usd" },
          exchange_rate: 15000,
        }}
      />,
    );

    // Dua baris Total: satu untuk IDR (default), satu untuk USD (currency dokumen).
    const totalLabels = screen.getAllByText(
      /TR:sales.salesOrder.columns.total/,
    );
    expect(totalLabels.length).toBe(2);
  });

  it("tidak menampilkan baris Total tambahan saat currency dokumen sama dengan default", () => {
    render(
      <AdditionalDiscount
        {...baseProps}
        data={{
          discount_on: "net_total",
          currency: { code: "idr" },
        }}
      />,
    );

    const totalLabels = screen.getAllByText(
      /TR:sales.salesOrder.columns.total/,
    );
    expect(totalLabels.length).toBe(1);
  });

  it("discount_amount di-clamp ke rawNetAmount saat basis discount_on='net_total'", async () => {
    const user = userEvent.setup({ delay: null });
    render(
      <AdditionalDiscount
        {...baseProps}
        rawNetAmount={500}
        rawTaxAmount={50}
        data={{ discount_on: "net_total" }}
      />,
    );

    const amountInput = screen.getByPlaceholderText("0.00");
    await user.type(amountInput, "9999");
    await user.tab();

    // max = rawNetAmount (500) saat basis net_total (bukan net_total+tax).
    expect(amountInput).toHaveValue("500.00");
  });

  it("discount_amount di-clamp ke rawNetAmount+rawTaxAmount saat basis discount_on='grand_total'", async () => {
    const user = userEvent.setup({ delay: null });
    render(
      <AdditionalDiscount
        {...baseProps}
        rawNetAmount={500}
        rawTaxAmount={50}
        data={{ discount_on: "grand_total" }}
      />,
    );

    const amountInput = screen.getByPlaceholderText("0.00");
    await user.type(amountInput, "9999");
    await user.tab();

    expect(amountInput).toHaveValue("550.00");
  });

  it("diskon persen tetap persen saat Tab melewati Jumlah Diskon (W15-3)", async () => {
    const user = userEvent.setup({ delay: null });
    let latest;
    const Form = ({ total }) => {
      const [data, setData] = useState({ discount_on: "net_total" });
      latest = data;
      return (
        <AdditionalDiscount
          {...baseProps}
          data={data}
          setData={setData}
          rawNetAmount={total}
        />
      );
    };
    const ui = (total) => (
      <TooltipProvider>
        <Form total={total} />
      </TooltipProvider>
    );
    const { rerender } = render(<Form total={0} />);

    // Persen diisi saat total masih 0, lalu Tab melewati jumlah diskon.
    await user.type(screen.getByPlaceholderText("0.00%"), "10");
    await user.tab();
    await user.tab();
    expect(latest.discount_rate).toBe(10);

    rerender(ui(1000));
    expect(latest).toMatchObject({ discount_rate: 10, discount_amount: 100 });
    await user.click(screen.getByDisplayValue("100.00"));
    await user.tab();

    rerender(ui(2000));
    expect(latest).toMatchObject({ discount_rate: 10, discount_amount: 200 });
  });

  it("jumlah diskon diketik saat total 0 tidak menghasilkan persen NaN", async () => {
    const user = userEvent.setup({ delay: null });
    const setData = vi.fn();
    render(
      <AdditionalDiscount
        {...baseProps}
        rawNetAmount={0}
        data={{ discount_on: "net_total" }}
        setData={setData}
      />,
    );

    await user.type(screen.getByPlaceholderText("0.00"), "5");
    const updater = setData.mock.calls.at(-1)[0];

    expect(updater({ discount_on: "net_total" }).discount_rate).toBe(0);
  });

  // Jenis diskon ikut terkirim (1 Januari 2027): hanya ketikan pengguna yang mengubahnya.
  it.each([
    ["amount", { discount_rate: 10, discount_amount: 100 }, [100, 5]],
    ["percentage", { discount_rate: 10, discount_amount: 100 }, [200, 10]],
  ])(
    "basis berubah: jenis %s mempertahankan isiannya",
    (discount_type, values, [amount, rate]) => {
      const setData = vi.fn();
      const data = { discount_on: "net_total", discount_type, ...values };
      const ui = (rawNetAmount) => (
        <TooltipProvider>
          <AdditionalDiscount
            {...baseProps}
            data={data}
            setData={setData}
            rawNetAmount={rawNetAmount}
          />
        </TooltipProvider>
      );
      const { rerender } = rtlRender(ui(1000));
      rerender(ui(2000));

      const result = setData.mock.calls.at(-1)[0](data);
      expect(result).toMatchObject({
        discount_type,
        discount_amount: amount,
        discount_rate: rate,
      });
    },
  );

  it("mengetik nominal menetapkan jenis amount", async () => {
    const user = userEvent.setup({ delay: null });
    const setData = vi.fn();
    const data = {
      discount_on: "net_total",
      discount_type: "percentage",
      discount_rate: 10,
      discount_amount: 100,
    };
    // Total di-nolkan supaya hanya isian nominal yang menampilkan 100.
    const props = { ...baseProps, netAmount: 0, taxAmount: 0 };
    render(<AdditionalDiscount {...props} data={data} setData={setData} />);

    const input = screen.getByDisplayValue(/100/);
    await user.clear(input);
    await user.type(input, "250");

    expect(setData.mock.calls.at(-1)[0](data)).toMatchObject({
      discount_type: "amount",
      discount_rate: 25,
    });
  });

  it("data lama tanpa jenis yang tidak berubah tidak ditandai berubah", () => {
    const setData = vi.fn();
    const data = {
      discount_on: "net_total",
      discount_rate: 10,
      discount_amount: 100,
    };
    const ui = (rawTaxAmount) => (
      <TooltipProvider>
        <AdditionalDiscount
          {...baseProps}
          data={data}
          setData={setData}
          rawTaxAmount={rawTaxAmount}
        />
      </TooltipProvider>
    );
    const { rerender } = rtlRender(ui(100));
    rerender(ui(200));

    expect(setData.mock.calls.at(-1)[0](data)).toBe(data);
  });
});
