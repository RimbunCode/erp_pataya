import React from "react";
import { describe, expect, it, vi, afterEach } from "vitest";
import { act, render } from "@testing-library/react";
import FormTable from "./FormTable";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@/Pages/Core/FormPage", () => ({
  useFormPageMeta: () => null,
  FormChildren: ({ children }) => <div>{children}</div>,
}));
vi.mock("@/Hooks/useCanUpdate", () => ({ default: () => true }));
vi.mock("@/Hooks/use-mobile", () => ({ useIsMobile: () => false }));
vi.mock("./ui/tooltip", () => ({
  Tooltip: ({ children }) => <>{children}</>,
  TooltipTrigger: ({ children }) => <>{children}</>,
  TooltipContent: () => null,
}));

const columns = [
  { name: "item", title: "Item", required: true },
  { name: "note", title: "Note", show: true },
];

afterEach(() => localStorage.clear());

describe("FormTable setelan kolom", () => {
  it("GAPB-14: kolom bawaan yang disembunyikan pengguna tetap tersembunyi", () => {
    const data = JSON.stringify([{ name: "note", show: false, hidden: true }]);
    localStorage.setItem(
      "formtable-columns_Hidden",
      JSON.stringify({ data: Buffer.from(data).toString("base64") }),
    );

    const { container } = render(
      <FormTable name="Hidden" columns={columns} value={[]} />,
    );

    expect(container.querySelector('input[name="note"]')).toBeNull();
    expect(container.querySelector('input[name="item"]')).not.toBeNull();
  });

  it("GAPB-14: setelan lama tanpa penanda tidak menyembunyikan kolom", () => {
    const data = JSON.stringify([{ name: "note", show: false }]);
    localStorage.setItem(
      "formtable-columns_Legacy",
      JSON.stringify({ data: Buffer.from(data).toString("base64") }),
    );

    const { container } = render(
      <FormTable name="Legacy" columns={columns} value={[]} />,
    );

    expect(container.querySelector('input[name="note"]')).not.toBeNull();
  });

  it.each([
    [false, null],
    [true, "input"],
  ])("F-6: kolom bawaan tersembunyi mengikuti shown=%s", (shown, tag) => {
    const data = JSON.stringify([{ name: "note", shown }]);
    localStorage.setItem(
      "formtable-columns_Shown",
      JSON.stringify({ data: Buffer.from(data).toString("base64") }),
    );

    const { container } = render(
      <FormTable
        name="Shown"
        columns={[columns[0], { name: "note", title: "Note", show: false }]}
        value={[]}
      />,
    );

    expect(
      container.querySelector('input[name="note"]')?.localName ?? null,
    ).toBe(tag);
  });

  it("GAPB-41: galat server tampil di selnya", () => {
    const { container } = render(
      <FormTable name="CellError" columns={columns} value={[]} />,
    );
    const cell = container.querySelector('[data-field="item"]');

    act(() => {
      cell.dispatchEvent(
        new CustomEvent("field:error", {
          detail: {
            key: "items.0.item",
            message: "The items.0.item field is required.",
          },
        }),
      );
    });

    expect(cell.textContent).toContain("The Item field is required.");
  });
});
