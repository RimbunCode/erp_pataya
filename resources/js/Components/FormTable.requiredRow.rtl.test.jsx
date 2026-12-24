import React, { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { act, fireEvent, render } from "@testing-library/react";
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
  { name: "quantity", title: "Quantity", required: true },
];
const wait = () => act(() => new Promise((r) => setTimeout(r, 60)));

function Harness() {
  const [items, setItems] = useState([]);
  return (
    <FormTable
      name="RequiredRowTest"
      columns={columns}
      value={items}
      // Sama seperti Form Sales Order: parent menyusun ulang baris yang berubah, mapItem menambah field hitungan.
      onValueChange={(rows, key) =>
        setItems(rows.map((row) => (row.id === key ? { ...row } : row)))
      }
      mapItem={({ item }) => ({ ...item, discount_amount: 0, tax_amount: 0 })}
    />
  );
}

describe("FormTable baris kosong terakhir", () => {
  it("T-ALLOC-8: baris kosong sesudah baris terisi tidak wajib", async () => {
    const { container } = render(<Harness />);

    const inputs = () => container.querySelectorAll('input[name="item"]');
    fireEvent.change(inputs()[0], { target: { value: "PN-HD-001" } });
    await wait();

    expect(inputs()).toHaveLength(2);
    expect(inputs()[0].required).toBe(true);
    expect(inputs()[1].required).toBe(false);
    expect(
      container.querySelectorAll('input[name="quantity"]')[1].required,
    ).toBe(false);
  });
});

describe("FormTable konfigurasi kolom rusak di localStorage (V-34)", () => {
  const encode = (value) => Buffer.from(value).toString("base64");

  it.each([
    ["bukan JSON", "{{{"],
    ["null", "null"],
    ["tanpa data", "{}"],
    ["data bukan JSON", JSON.stringify({ data: encode("oops") })],
    ["objek, bukan array", JSON.stringify({ data: encode('{"a":1}') })],
    ["entri null", JSON.stringify({ data: encode("[null]") })],
  ])("%s tetap merender tabel", (_, stored) => {
    vi.spyOn(console, "error").mockImplementation(() => {});
    localStorage.setItem("formtable-columns_RequiredRowTest", stored);

    const { container } = render(<Harness />);

    expect(container.querySelector('input[name="item"]')).not.toBeNull();
    localStorage.clear();
  });
});
