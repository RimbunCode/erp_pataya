import { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

import Select from "@/Components/Select";
import { TooltipProvider } from "@/Components/ui/tooltip";
import commitPendingEdit, { FLUSH_PENDING_EDIT } from "./commitPendingEdit";

const options = [
  { value: "a", label: "Alpha" },
  { value: "b", label: "Beta" },
];

function Form() {
  const [value, setValue] = useState("a");
  return (
    <TooltipProvider>
      <Select options={options} value={value} onValueChange={setValue} />
      <span data-testid="v">{String(value ?? null)}</span>
    </TooltipProvider>
  );
}

describe("commitPendingEdit", () => {
  it.each([
    ["dikosongkan", "", "null"],
    ["sama dengan opsi lain", "Beta", "b"],
    ["tidak cocok dengan opsi mana pun", "Gam", "a"],
  ])(
    "teks Select yang %s diselesaikan sebelum disimpan",
    async (_, text, saved) => {
      const user = userEvent.setup({ delay: null });
      const onSave = vi.fn();
      render(<Form />);
      const input = screen.getByRole("textbox");

      await user.click(input);
      await user.clear(input);
      if (text) await user.type(input, text);
      input.focus();
      commitPendingEdit(() => onSave(screen.getByTestId("v").textContent));

      expect(onSave).not.toHaveBeenCalled();
      await waitFor(() => expect(onSave).toHaveBeenCalledWith(saved));
      expect(input).toHaveFocus();
    },
  );

  it("langsung meneruskan bila tidak ada ketikan yang menunggu", () => {
    const callback = vi.fn();
    commitPendingEdit(callback);
    expect(callback).toHaveBeenCalledTimes(1);
  });

  it("kiriman tabel yang tertunda sampai sebelum form dikirim", () => {
    const calls = [];
    const flush = () => calls.push("tabel");
    window.addEventListener(FLUSH_PENDING_EDIT, flush);
    commitPendingEdit(() => calls.push("simpan"));
    window.removeEventListener(FLUSH_PENDING_EDIT, flush);
    expect(calls).toEqual(["tabel", "simpan"]);
  });
});
