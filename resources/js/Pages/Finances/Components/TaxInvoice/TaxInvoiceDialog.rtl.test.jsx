import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key, values) =>
      values ? `${key}|${Object.values(values).join(",")}` : key,
  }),
}));

// useForm tiruan: menyimpan data, mencatat panggilan post, dan memungkinkan test menyuntik galat 422.
const formState = vi.hoisted(() => ({ post: null, errors: {} }));
const page = vi.hoisted(() => ({ props: {} }));
vi.mock("@inertiajs/react", async () => {
  const React = await import("react");
  return {
    usePage: () => page,
    useForm: (initial) => {
      const [data, setDataState] = React.useState(initial);
      return {
        data,
        errors: formState.errors,
        processing: false,
        setData: (key, value) =>
          setDataState((previous) => ({ ...previous, [key]: value })),
        post: (url, options) => formState.post(url, options, data),
      };
    },
  };
});

import TaxInvoiceDialog from "./TaxInvoiceDialog";
import { formatAmount } from "./formatAmount";

const data = (overrides = {}) => ({
  active: null,
  default_date: "2026-12-01",
  min_date: "2026-12-01",
  max_date: "2026-12-11",
  transaction_codes: ["01", "04", "07"],
  default_transaction_code: "01",
  period_warning: false,
  replace_target: null,
  estimate: {
    dpp: 10000,
    ppn: 1100,
    currency_code: "IDR",
    base_currency_code: "IDR",
    exchange_rate: null,
    dpp_base: null,
    ppn_base: null,
  },
  ...overrides,
});

window.HTMLElement.prototype.hasPointerCapture ??= () => false;
window.HTMLElement.prototype.scrollIntoView ??= () => {};

function open(mode, payload, extra = {}) {
  return render(
    <TaxInvoiceDialog
      open
      mode={mode}
      url={`/post/${mode}`}
      data={payload}
      onClose={vi.fn()}
      {...extra}
    />,
  );
}

describe("TaxInvoiceDialog", () => {
  beforeEach(() => {
    formState.post = vi.fn();
    formState.errors = {};
  });

  it("perkiraan DPP/PPN memakai pola angka perusahaan", () => {
    page.props = { preferences: { default_number_format: "#.###,##" } };
    open("record", data());

    expect(screen.getByTestId("tax-invoice-estimate")).toHaveTextContent(
      "finances.taxInvoice.dialog.estimate|10.000,00,1.100,00,IDR",
    );
    page.props = {};
  });

  it("mode catat: isian bawaan, perkiraan nilai, dan kirim ke alamat aksi", async () => {
    const user = userEvent.setup({ delay: null });
    open("record", data());

    expect(
      screen.getByLabelText("finances.taxInvoice.fields.date"),
    ).toHaveValue("2026-12-01");
    expect(screen.getByTestId("tax-invoice-estimate")).toHaveTextContent(
      `finances.taxInvoice.dialog.estimate|${formatAmount(10000)},${formatAmount(1100)},IDR`,
    );
    const submit = screen.getByRole("button", {
      name: "finances.taxInvoice.dialog.record.confirm",
    });
    expect(submit).toBeDisabled();

    await user.type(
      screen.getByLabelText("finances.taxInvoice.fields.serial_number"),
      "010.000-26.00000001",
    );
    await user.click(submit);

    expect(formState.post).toHaveBeenCalledTimes(1);
    const [url, , sent] = formState.post.mock.calls[0];
    expect(url).toBe("/post/record");
    expect(sent).toEqual({
      tax_invoice_transaction_code: "01",
      tax_invoice_serial_number: "010.000-26.00000001",
      tax_invoice_date: "2026-12-01",
    });
  });

  it("batas tanggal dari server dipasang pada isian tanggal", () => {
    open("record", data());

    const date = screen.getByLabelText("finances.taxInvoice.fields.date");
    expect(date).toHaveAttribute("min", "2026-12-01");
    expect(date).toHaveAttribute("max", "2026-12-11");
  });

  it("faktur valas: perkiraan rupiah dengan kurs faktur ikut tampil", () => {
    open(
      "record",
      data({
        estimate: {
          dpp: 100,
          ppn: 11,
          currency_code: "USD",
          base_currency_code: "IDR",
          exchange_rate: 15000,
          dpp_base: 1500000,
          ppn_base: 165000,
        },
      }),
    );

    expect(screen.getByTestId("tax-invoice-estimate")).toHaveTextContent(
      `finances.taxInvoice.dialog.estimate_base|IDR,${formatAmount(1500000)},${formatAmount(165000)}`,
    );
  });

  it("mode pengganti: tampil nomor yang diganti, alasan opsional ikut terkirim", async () => {
    const user = userEvent.setup({ delay: null });
    open(
      "replace",
      data({
        replace_target: {
          serial_number: "010.000-26.00000001",
          own: false,
          invoice_code: "SI-001",
        },
      }),
    );

    expect(screen.getByTestId("tax-invoice-replaces")).toHaveTextContent(
      "finances.taxInvoice.dialog.replace.replaces_on|010.000-26.00000001,SI-001",
    );

    await user.type(
      screen.getByLabelText("finances.taxInvoice.fields.serial_number"),
      "010.000-26.00000002",
    );
    await user.type(
      screen.getByLabelText("finances.taxInvoice.fields.reason_optional"),
      "Koreksi",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.taxInvoice.dialog.replace.confirm",
      }),
    );

    expect(formState.post.mock.calls[0][2]).toMatchObject({
      tax_invoice_serial_number: "010.000-26.00000002",
      reason: "Koreksi",
    });
  });

  it("pengganti pada faktur sendiri memakai teks 'yang diganti' tanpa nama faktur", () => {
    open(
      "replace",
      data({
        replace_target: { serial_number: "010", own: true, invoice_code: null },
      }),
    );

    expect(screen.getByTestId("tax-invoice-replaces")).toHaveTextContent(
      "finances.taxInvoice.dialog.replace.replaces|010",
    );
  });

  it("pengganti: tanggal bawaan hari ini, batas bawah tanggal Faktur Pajak yang diganti, ada keterangan Amended", () => {
    open(
      "replace",
      data({
        default_date: "2026-12-01",
        min_date: "2026-12-01",
        replace_min_date: "2026-11-20",
        replace_default_date: "2026-12-11",
        replace_target: { serial_number: "010", own: true, invoice_code: null },
      }),
    );

    const date = screen.getByLabelText("finances.taxInvoice.fields.date");
    expect(date).toHaveValue("2026-12-11");
    expect(date).toHaveAttribute("min", "2026-11-20");
    expect(date).toHaveAttribute("max", "2026-12-11");
    expect(screen.getByTestId("tax-invoice-replace-timing")).toHaveTextContent(
      "finances.taxInvoice.dialog.replace.timing_note",
    );
  });

  it("pengganti: peringatan nomor tampil tanpa menghalangi simpan", async () => {
    const user = userEvent.setup({ delay: null });
    open(
      "replace",
      data({
        replace_target: {
          serial_number: "04.01-26.00000012345",
          own: true,
          invoice_code: null,
        },
      }),
    );

    expect(screen.queryByTestId("tax-invoice-serial-warning")).toBeNull();
    await user.type(
      screen.getByLabelText("finances.taxInvoice.fields.serial_number"),
      "04.00-26.00000099999",
    );

    const warnings = screen.getAllByTestId("tax-invoice-serial-warning");
    expect(warnings).toHaveLength(2);
    expect(warnings[0]).toHaveTextContent(
      "finances.taxInvoice.dialog.replace.warning_serial_differs",
    );
    expect(warnings[1]).toHaveTextContent(
      "finances.taxInvoice.dialog.replace.warning_status_not_higher",
    );

    await user.click(
      screen.getByRole("button", {
        name: "finances.taxInvoice.dialog.replace.confirm",
      }),
    );
    expect(formState.post).toHaveBeenCalledTimes(1);
  });

  it("pengganti: nomor sesuai aturan tidak diberi peringatan; mode catat tidak punya peringatan", async () => {
    const user = userEvent.setup({ delay: null });
    const view = open(
      "replace",
      data({
        replace_target: {
          serial_number: "04.00-26.00000012345",
          own: true,
          invoice_code: null,
        },
      }),
    );
    await user.type(
      screen.getByLabelText("finances.taxInvoice.fields.serial_number"),
      "04.01-26.00000012345",
    );
    expect(screen.queryByTestId("tax-invoice-serial-warning")).toBeNull();
    view.unmount();

    open("record", data());
    expect(screen.queryByTestId("tax-invoice-replace-timing")).toBeNull();
  });

  it("mode masukan: mengisi data yang sudah tercatat dan tanpa kolom alasan", () => {
    open(
      "input",
      data({
        active: {
          serial_number: "010.000-26.00000101",
          transaction_code: "04",
          tax_invoice_date: "2026-11-20",
        },
      }),
    );

    expect(
      screen.getByLabelText("finances.taxInvoice.fields.serial_number"),
    ).toHaveValue("010.000-26.00000101");
    expect(
      screen.getByLabelText("finances.taxInvoice.fields.transaction_code"),
    ).toHaveValue("04");
    expect(
      screen.queryByLabelText("finances.taxInvoice.fields.reason_optional"),
    ).not.toBeInTheDocument();
    expect(
      screen.getByText("finances.taxInvoice.actions.edit_input"),
    ).toBeInTheDocument();
    // Faktur masukan tidak dibatasi bawah oleh tanggal faktur.
    expect(
      screen.getByLabelText("finances.taxInvoice.fields.date"),
    ).not.toHaveAttribute("min");
  });

  it("galat 422 tampil pada isiannya, galat keadaan pada kunci tax_invoice", () => {
    formState.errors = {
      tax_invoice_serial_number: "Nomor sudah dipakai",
      tax_invoice_date: "Tanggal salah",
      tax_invoice_transaction_code: "Kode salah",
      tax_invoice: "Faktur tidak boleh",
    };
    open("record", data());

    for (const text of [
      "Nomor sudah dipakai",
      "Tanggal salah",
      "Kode salah",
      "Faktur tidak boleh",
    ]) {
      expect(screen.getByText(text)).toBeInTheDocument();
    }
  });

  it("tidak merender apa pun saat tertutup", () => {
    render(
      <TaxInvoiceDialog
        open={false}
        mode="record"
        url="/x"
        data={data()}
        onClose={vi.fn()}
      />,
    );

    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
  });
});
