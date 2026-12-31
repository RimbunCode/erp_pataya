import React from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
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

const columns = [{ name: "note", title: "Note", required: true }];

const rows = [
  { id: "row-A", note: "" },
  { id: "row-B", note: "" },
];
const onValueChange = vi.fn();
const table = (props) => (
  <FormTable
    name="LockToggleTest"
    columns={columns}
    value={rows}
    onValueChange={onValueChange}
    {...props}
  />
);
const inputs = () => screen.getAllByRole("textbox");

describe("FormTable: status kunci berubah tanpa value berubah", () => {
  beforeEach(() => onValueChange.mockClear());

  it.each(["readOnly", "disabled", "fixedRows"])(
    "dibuka dari %s: baris asli terakhir tidak terbuang",
    async (lock) => {
      const user = userEvent.setup();
      const { rerender } = render(table({ [lock]: true }));
      expect(inputs()).toHaveLength(2);

      rerender(table({ [lock]: false }));

      expect(inputs()).toHaveLength(3); // baris kosong
      expect(onValueChange).not.toHaveBeenCalled();
      await user.type(inputs()[0], "x");
      await waitFor(() => expect(onValueChange).toHaveBeenCalled());
      expect(onValueChange.mock.lastCall[0].map((row) => row.id)).toEqual([
        "row-A",
        "row-B",
      ]);
    },
  );

  it("dikunci: baris kosong dilepas tanpa memberi tahu induk", () => {
    const { rerender } = render(table());
    expect(inputs()).toHaveLength(3);

    rerender(table({ readOnly: true }));

    expect(inputs()).toHaveLength(2);
    expect(onValueChange).not.toHaveBeenCalled();
  });

  // Delivery Note: terkunci selama memuat, lalu dibuka bersamaan dengan datangnya baris.
  it("dibuka bersamaan dengan datangnya baris: keduanya tetap ada", async () => {
    const user = userEvent.setup();
    const { rerender } = render(table({ value: [], readOnly: true }));

    rerender(table({ readOnly: false }));

    expect(inputs()).toHaveLength(3);
    await user.type(inputs()[0], "x");
    await waitFor(() => expect(onValueChange).toHaveBeenCalled());
    expect(onValueChange.mock.lastCall[0].map((row) => row.id)).toEqual([
      "row-A",
      "row-B",
    ]);
  });
});
