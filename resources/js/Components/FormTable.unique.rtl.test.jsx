import React, { useState } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { FLUSH_PENDING_EDIT } from "@/lib/commitPendingEdit";
import FormTable from "./FormTable";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
const toastWarning = vi.fn();
vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: { warning: (...a) => toastWarning(...a) },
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
  {
    name: "code",
    title: "Code",
    unique: true,
    required: true,
    cell: ({ data, dataRow, setData, attributes }) => (
      <>
        {["A", "B", null].map((code) => (
          <button
            key={String(code)}
            type="button"
            onClick={() => setData("code", code)}
          >
            {`set ${dataRow.note ?? "-"} ${code}`}
          </button>
        ))}
        <span>{data}</span>
        {!dataRow.note && (
          <span data-testid="blank">{String(attributes.required)}</span>
        )}
      </>
    ),
  },
  { name: "note", title: "Note" },
];
const rows = [
  { id: "row-1", code: "A", note: "n1" },
  { id: "row-2", code: "B", note: "n2" },
];

function Harness({ onItems }) {
  const [items, setItems] = useState(rows);
  onItems(items);
  return (
    <FormTable
      name="UniqueTest"
      columns={columns}
      value={items}
      onValueChange={setItems}
      actions={({ index, toggleDialog }) => (
        <button type="button" onClick={toggleDialog}>
          Edit {index}
        </button>
      )}
    />
  );
}

const renderTable = () => {
  let latest;
  render(<Harness onItems={(items) => (latest = items)} />);
  return () => latest.map(({ code, note }) => [code, note]);
};

describe("FormTable kolom unique dan sisip baris", () => {
  beforeEach(() => {
    toastWarning.mockClear();
  });

  it("menolak nilai ganda dengan toast tanpa menghapus isian lain", async () => {
    const user = userEvent.setup({ delay: null });
    const values = renderTable();

    await user.click(screen.getByRole("button", { name: "set n2 A" }));

    expect(toastWarning).toHaveBeenCalledWith("core.formtable.duplicate_value");
    expect(values()).toEqual([
      ["A", "n1"],
      ["B", "n2"],
    ]);
  });

  it("ketikan sel sampai ke induk saat diminta, tanpa menunggu frame", () => {
    const values = renderTable();
    // test-setup menjalankan frame seketika; di sini frame ditahan agar kirimannya benar-benar tertunda.
    const frame = vi
      .spyOn(globalThis, "requestAnimationFrame")
      .mockReturnValue(1);

    act(() => screen.getByRole("button", { name: "set n2 null" }).click());
    expect(values()[1]).toEqual(["B", "n2"]);

    act(() => window.dispatchEvent(new Event(FLUSH_PENDING_EDIT)));
    expect(values()[1]).toEqual([null, "n2"]);
    frame.mockRestore();
  });

  it("nilai kosong tidak dianggap ganda dengan baris kosong terakhir", async () => {
    const user = userEvent.setup({ delay: null });
    const values = renderTable();

    await user.click(screen.getByRole("button", { name: "set n2 null" }));

    await waitFor(() =>
      expect(values()).toEqual([
        ["A", "n1"],
        [null, "n2"],
      ]),
    );
  });

  it("pilihan ganda di baris kosong tidak membuat baris itu wajib diisi", async () => {
    const user = userEvent.setup({ delay: null });
    const values = renderTable();

    await user.click(screen.getByRole("button", { name: "set - A" }));

    expect(toastWarning).toHaveBeenCalledWith("core.formtable.duplicate_value");
    expect(screen.getByTestId("blank")).toHaveTextContent("false");
    expect(values()).toHaveLength(2);
  });

  it("Sisipkan di Atas menaruh baris di atas baris yang sedang dibuka", async () => {
    const user = userEvent.setup({ delay: null });
    const values = renderTable();

    await user.click(screen.getByRole("button", { name: "Edit 0" }));
    await user.click(
      screen.getAllByRole("button", {
        name: /core\.formtable\.insert_above/,
      })[0],
    );

    await waitFor(() =>
      expect(values()).toEqual([
        [undefined, undefined],
        ["A", "n1"],
        ["B", "n2"],
      ]),
    );
  });
});
