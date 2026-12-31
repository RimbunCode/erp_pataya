import { beforeAll, describe, expect, it, vi } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

vi.mock("axios", () => ({ default: { get: vi.fn() } }));
vi.mock("./ValueField", () => ({ default: () => null }));

import axios from "axios";
import FilterItem2 from "./FilterItem2";
import { NestedFiltersProvider } from "@/Hooks/useNestedFilters";
import { TooltipProvider } from "@/Components/ui/tooltip";

const columns = {
  items: {
    name: "items",
    type: "relations",
    related: "StockEntryItem",
    title: "Items",
  },
};

describe("FilterItem2 kolom relasi di dalam relasi", () => {
  beforeAll(() => {
    window.route = (name, params) => `${name}/${params.model}`;
  });

  it("memuat tiap relasi sekali saja untuk kolom items.item", async () => {
    axios.get.mockImplementation((url) =>
      Promise.resolve({
        data: {
          columns: url.endsWith("/StockEntryItem")
            ? [
                {
                  name: "item",
                  type: "relation",
                  related: "Item",
                  title: "Item",
                },
              ]
            : [{ name: "name", type: "string", title: "Name" }],
        },
      }),
    );

    render(
      <TooltipProvider>
        <NestedFiltersProvider
          initialFilters={{
            root: { k: "and", c: { a: { k: "items.item", o: "", v: "" } } },
          }}
          columns={columns}
        >
          <FilterItem2 id="a" depth={0} />
        </NestedFiltersProvider>
      </TooltipProvider>,
    );

    await waitFor(() =>
      expect(
        screen.getByRole("button", { name: "Items / Item" }),
      ).toBeVisible(),
    );
    // Loop lama berputar lewat cache (tanpa axios), jadi beri waktu lalu pastikan halaman masih hidup.
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 50));
    });
    expect(screen.getByRole("button", { name: "Items / Item" })).toBeVisible();
    expect(axios.get).toHaveBeenCalledTimes(2);
  });
});
