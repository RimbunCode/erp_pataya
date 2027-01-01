import React from "react";
import { describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";

import { useFieldValidity, useRevealFirstError } from "./formValidation";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    // Seperti pustaka aslinya: nilai pengganti `undefined` melempar.
    t: (key, params = {}) => {
      Object.values(params).forEach((value) => value.toString());
      return key;
    },
  }),
}));

const menus = [{ value: "detail" }];
const select = () => {};

function Cell({ root, name, label }) {
  const { message, fieldProps, serverRef } = useFieldValidity(name, label);
  return (
    <div
      {...fieldProps}
      ref={serverRef}
      data-row={0}
      data-root={root}
      data-testid={`${root}-${name}`}
    >
      {message}
    </div>
  );
}

function Harness({ errors }) {
  const ref = useRevealFirstError({
    errors,
    menus,
    selected: "detail",
    select,
  });
  return (
    <div ref={ref}>
      <Cell root="items" name="description" label="Deskripsi" />
      <Cell root="payment_schedules" name="description" label="Deskripsi" />
      <Cell root="items" name="target_warehouse" label="Gudang Tujuan" />
    </div>
  );
}

describe("useRevealFirstError pada sel tabel", () => {
  it("F-7: galat hanya tampil di tabel asalnya", async () => {
    const errors = { "payment_schedules.0.description": "Salah." };
    render(<Harness errors={errors} />);

    await waitFor(() =>
      expect(
        screen.getByTestId("payment_schedules-description"),
      ).toHaveTextContent("Salah."),
    );
    expect(screen.getByTestId("items-description")).toBeEmptyDOMElement();
  });

  it("F-8: nama atribut berspasi dari Laravel diganti label kolom", async () => {
    const errors = {
      "items.0.target_warehouse":
        "The items.0.target warehouse field is required.",
    };
    render(<Harness errors={errors} />);

    await waitFor(() =>
      expect(screen.getByTestId("items-target_warehouse")).toHaveTextContent(
        "The Gudang Tujuan field is required.",
      ),
    );
  });
});

describe("useFieldValidity pada kontrol tanpa min/max", () => {
  it.each([
    [
      "select",
      <select key="s" required aria-label="x">
        <option value="" />
      </select>,
    ],
    ["textarea", <textarea key="t" required aria-label="x" />],
  ])("%s wajib yang kosong menampilkan pesan", (name, control) => {
    function Field() {
      const { message, fieldProps } = useFieldValidity(name, name);
      return (
        <div {...fieldProps}>
          {control}
          <p>{message}</p>
        </div>
      );
    }
    render(<Field />);

    fireEvent.invalid(screen.getByLabelText("x"));

    expect(
      screen.getByText("core.form.validation.required"),
    ).toBeInTheDocument();
  });
});

describe("useRevealFirstError lintas tab", () => {
  it("berpindah ke tab yang memuat supplier_invoice dan memfokuskan isiannya", async () => {
    const tabMenus = [{ value: "detail" }, { value: "terms" }];

    function TabbedForm({ errors }) {
      const [selected, setSelected] = React.useState("terms");
      const ref = useRevealFirstError({
        errors,
        menus: tabMenus,
        selected,
        select: setSelected,
      });

      return (
        <div ref={ref} data-testid="active-tab" data-tab={selected}>
          {selected === "detail" && (
            <div data-field="supplier_invoice">
              <input aria-label="Supplier Invoice" />
              {errors?.supplier_invoice && (
                <span role="alert">{errors.supplier_invoice}</span>
              )}
            </div>
          )}
          {selected === "terms" && (
            <div data-field="payment_schedules">
              <input aria-label="Terms" />
            </div>
          )}
        </div>
      );
    }

    const { rerender } = render(<TabbedForm errors={{}} />);
    expect(screen.getByTestId("active-tab")).toHaveAttribute(
      "data-tab",
      "terms",
    );

    rerender(
      <TabbedForm
        errors={{
          supplier_invoice: "The supplier invoice field is required.",
        }}
      />,
    );

    await waitFor(() =>
      expect(screen.getByTestId("active-tab")).toHaveAttribute(
        "data-tab",
        "detail",
      ),
    );
    expect(screen.getByRole("alert")).toHaveTextContent(
      "The supplier invoice field is required.",
    );
    await waitFor(() =>
      expect(screen.getByLabelText("Supplier Invoice")).toHaveFocus(),
    );
  });
});
