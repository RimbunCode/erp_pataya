import React, { useState } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import FormTable from "./FormTable";

// Transition ditahan supaya urutannya bisa diatur: di browser yang sibuk (dan sering di Safari), induk baru selesai
// menampilkan ketikan pertama sesudah pengguna mengetik huruf berikutnya.
const { transitions } = vi.hoisted(() => ({ transitions: [] }));
vi.mock("react", async (original) => ({
  ...(await original()),
  startTransition: (callback) => transitions.push(callback),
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

const columns = [{ name: "note", title: "Note", required: true }];
const rows = [{ id: "row-A", note: "" }];
const same = (items) => items;
// Form Sales Order menghitung ulang setiap baris, jadi referensinya selalu baru.
const recalculated = (items) => items.map((row) => ({ ...row, total: 1 }));

let setFromOutside;
let parentItems;
function Harness({ change }) {
  const [items, setItems] = useState(rows);
  setFromOutside = setItems;
  parentItems = items;
  return (
    <FormTable
      name="StaleEchoTest"
      columns={columns}
      value={items}
      onValueChange={(next) => setItems(change(next))}
    />
  );
}

const note = () => screen.getAllByRole("textbox")[0];
const runNextTransition = async () => {
  await waitFor(() => expect(transitions.length).toBeGreaterThan(0));
  act(() => transitions.shift()());
};

describe("FormTable: gema induk yang basi (temuan QA W15-1)", () => {
  beforeEach(() => {
    transitions.length = 0;
  });

  it.each([
    ["induk menyimpan apa adanya", same],
    ["induk menghitung ulang baris", recalculated],
  ])("ketikan tidak tertimpa versi sebelumnya: %s", async (_name, change) => {
    const user = userEvent.setup();
    render(<Harness change={change} />);

    await user.type(note(), "1");
    await waitFor(() => expect(transitions).toHaveLength(1));
    await user.type(note(), "2");
    await runNextTransition();

    expect(note()).toHaveValue("12");

    await runNextTransition();
    expect(note()).toHaveValue("12");
    expect(parentItems[0].note).toBe("12");
  });

  it("perubahan dari luar tetap masuk sesudah ketikan sampai ke induk", async () => {
    const user = userEvent.setup();
    render(<Harness change={same} />);

    await user.type(note(), "1");
    await runNextTransition();
    act(() => setFromOutside([{ id: "row-B", note: "impor" }]));

    expect(note()).toHaveValue("impor");
  });

  it("perubahan dari luar saat ketikan masih menunggu tampil sesudah ketikan sampai", async () => {
    const user = userEvent.setup();
    const { startTransition } = await vi.importActual("react");
    render(<Harness change={same} />);

    await user.type(note(), "1");
    await waitFor(() => expect(transitions).toHaveLength(1));
    act(() => {
      startTransition(transitions.shift());
      setFromOutside([{ id: "row-B", note: "impor" }]);
    });

    expect(parentItems[0].note).toBe("impor");
    expect(note()).toHaveValue("impor");
  });

  // Disengaja: induk boleh memperbarui `value` belakangan (debounce), jadi tabel tidak menyimpulkan penolakan.
  it("induk yang belum memperbarui value tidak mengembalikan ketikan", async () => {
    const user = userEvent.setup();
    render(
      <FormTable
        name="StaleEchoTest"
        columns={columns}
        value={rows}
        onValueChange={() => {}}
      />,
    );

    await user.type(note(), "1");
    await runNextTransition();

    expect(note()).toHaveValue("1");
  });
});
