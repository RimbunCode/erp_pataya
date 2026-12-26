import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: { preferences: { default_number_format: "#.###,##" } },
  }),
}));
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

import UnitInputField from "./UnitInputField";

const makeProp = (value) => ({
  getDefaultValue: () => "",
  hasValue: () => value !== "",
  getValue: () => value,
  upValue: vi.fn(),
});

describe("UnitInputField", () => {
  it("fokus lalu pindah tanpa mengubah tidak menulis ulang gaya", async () => {
    const user = userEvent.setup();
    const prop = makeProp("12px");
    render(<UnitInputField prop={prop} />);
    const input = screen.getByRole("textbox");

    await user.click(input);
    await user.tab();

    expect(prop.upValue).not.toHaveBeenCalled();
    expect(input).toHaveValue("12");
  });

  it.each([
    ["12.05", "12.05px"],
    ["-4", "-4px"],
    ["1500", "1500px"],
  ])(
    "ketikan %s ditulis sebagai nilai CSS %s apa pun format angka pengguna",
    async (typed, expected) => {
      const user = userEvent.setup();
      const prop = makeProp("");
      render(<UnitInputField prop={prop} />);
      const input = screen.getByRole("textbox");

      await user.type(input, typed);
      await user.tab();

      expect(prop.upValue).toHaveBeenLastCalledWith(expected);
      expect(input).toHaveValue(typed);
    },
  );
});
