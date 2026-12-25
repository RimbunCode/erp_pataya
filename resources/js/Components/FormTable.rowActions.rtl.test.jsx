import React, { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import FormTable from "./FormTable";

// Transition ditunda, seperti di browser saat halaman sibuk. Aksi baris tidak boleh menunggunya: selama induk masih
// memegang daftar lama, tabel dan induk saling menimpa sampai React berhenti dengan galat #185.
vi.mock("react", async (original) => ({
  ...(await original()),
  startTransition: (callback) => setTimeout(callback, 5000),
}));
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

const columns = [{ name: "item", title: "Item" }];
const rows = ["A", "B", "C"].map((item) => ({ id: `row-${item}`, item }));

/**
 * Induk seperti Form Sales Order: menghitung ulang setiap baris, jadi referensi baris selalu baru.
 * @param {object} props
 * @param {(items: object[]) => void} props.onItems
 * @returns {React.JSX.Element}
 */
function Harness({ onItems }) {
  const [items, setItems] = useState(rows);
  onItems(items);
  return (
    <FormTable
      name="RowActionsTest"
      columns={columns}
      value={items}
      onValueChange={(next) =>
        setItems(next.map((row, index) => ({ ...row, order: index })))
      }
      mapItem={({ item }) => ({ ...item, tax_amount: 0 })}
      actions={({ index, toggleDialog }) => (
        <button type="button" onClick={toggleDialog}>
          Edit {index}
        </button>
      )}
    />
  );
}

describe("FormTable aksi baris (temuan QA W7-2, GAPB-13)", () => {
  it.each([
    [0, ["B", "C"]],
    [1, ["A", "C"]],
    [2, ["A", "B"]],
  ])("menghapus baris %i mengirim sisa baris ke induk", async (index, left) => {
    const onItems = vi.fn();
    const { container } = render(<Harness onItems={onItems} />);

    // Tombol hapus baris hanya berisi ikon, jadi dicari lewat ikonnya.
    await userEvent.click(
      container.querySelectorAll(".lucide-trash-2")[index].closest("button"),
    );

    expect(onItems.mock.lastCall[0].map((row) => row.item)).toEqual(left);
  });

  it("menggandakan baris menaruh salinannya tepat di bawah dengan kunci baru", async () => {
    const onItems = vi.fn();
    render(<Harness onItems={onItems} />);

    await userEvent.click(screen.getByRole("button", { name: "Edit 0" }));
    await userEvent.click(
      screen.getByRole("button", { name: "core.formtable.duplicate" }),
    );

    const items = onItems.mock.lastCall[0];
    expect(items.map((row) => row.item)).toEqual(["A", "A", "B", "C"]);
    expect(new Set(items.map((row) => row.id)).size).toBe(4);
  });
});
