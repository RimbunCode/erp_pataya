import React, { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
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

let setState;
let parentItems;
// Pola Delivery Note: tabel terkunci selama baris dimuat dan dipasang ulang saat dibuka.
function Harness() {
  const [state, set] = useState({ loading: true, items: [] });
  setState = set;
  parentItems = state.items;
  return (
    <FormTable
      key={state.loading ? "loading" : "ready"}
      name="ReadOnlyRemountTest"
      columns={columns}
      value={state.items}
      readOnly={state.loading}
      onValueChange={(items) => set((prev) => ({ ...prev, items }))}
    />
  );
}

describe("FormTable: dibuka sesudah terkunci", () => {
  it("mengubah satu baris tidak menghilangkan baris terakhir", async () => {
    const user = userEvent.setup();
    render(<Harness />);
    act(() =>
      setState({
        loading: false,
        items: [
          { id: "row-A", note: "" },
          { id: "row-B", note: "" },
        ],
      }),
    );

    await user.type(screen.getAllByRole("textbox")[0], "x");

    await waitFor(() => expect(parentItems[0].note).toBe("x"));
    expect(parentItems.map((row) => row.id)).toEqual(["row-A", "row-B"]);
  });
});
