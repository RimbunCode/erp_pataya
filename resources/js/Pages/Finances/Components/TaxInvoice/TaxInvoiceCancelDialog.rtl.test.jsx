import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key, values) =>
      values ? `${key}|${Object.values(values).join(",")}` : key,
  }),
}));

const formState = vi.hoisted(() => ({ post: null, errors: {} }));
vi.mock("@inertiajs/react", async () => {
  const React = await import("react");
  return {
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

import TaxInvoiceCancelDialog from "./TaxInvoiceCancelDialog";

const data = (overrides = {}) => ({
  active: { serial_number: "010.000-26.00000001" },
  period_warning: false,
  ...overrides,
});

describe("TaxInvoiceCancelDialog", () => {
  beforeEach(() => {
    formState.post = vi.fn();
    formState.errors = {};
  });

  it("menyatakan pembatalan dilakukan di Coretax dan menampilkan nomor yang dibatalkan", () => {
    render(
      <TaxInvoiceCancelDialog
        open
        url="/cancel"
        data={data()}
        onClose={vi.fn()}
      />,
    );

    expect(
      screen.getByText("finances.taxInvoice.dialog.cancel.description"),
    ).toBeInTheDocument();
    expect(
      screen.getByText(
        "finances.taxInvoice.dialog.cancel.serial|010.000-26.00000001",
      ),
    ).toBeInTheDocument();
    expect(
      screen.queryByTestId("tax-invoice-period-warning"),
    ).not.toBeInTheDocument();
  });

  it("alasan wajib: tombol nonaktif sampai diisi, lalu kirim ke alamat aksi", async () => {
    const user = userEvent.setup({ delay: null });
    render(
      <TaxInvoiceCancelDialog
        open
        url="/cancel"
        data={data()}
        onClose={vi.fn()}
      />,
    );
    const confirm = screen.getByRole("button", {
      name: "finances.taxInvoice.dialog.cancel.confirm",
    });
    expect(confirm).toBeDisabled();

    await user.type(
      screen.getByLabelText("finances.taxInvoice.fields.reason"),
      "Salah nama pembeli",
    );
    expect(confirm).toBeEnabled();
    await user.click(confirm);

    const [url, , sent] = formState.post.mock.calls[0];
    expect(url).toBe("/cancel");
    expect(sent).toEqual({ reason: "Salah nama pembeli" });
  });

  it("memperingatkan SPT bila tanggal faktur sebelum bulan berjalan", () => {
    render(
      <TaxInvoiceCancelDialog
        open
        url="/cancel"
        data={data({ period_warning: true })}
        onClose={vi.fn()}
      />,
    );

    expect(screen.getByTestId("tax-invoice-period-warning")).toHaveTextContent(
      "finances.taxInvoice.dialog.period_warning",
    );
  });

  it("menampilkan galat alasan dan galat keadaan", () => {
    formState.errors = {
      reason: "Alasan wajib",
      tax_invoice: "Tidak ada yang aktif",
    };
    render(
      <TaxInvoiceCancelDialog
        open
        url="/cancel"
        data={data()}
        onClose={vi.fn()}
      />,
    );

    expect(screen.getByText("Alasan wajib")).toBeInTheDocument();
    expect(screen.getByText("Tidak ada yang aktif")).toBeInTheDocument();
  });
});
