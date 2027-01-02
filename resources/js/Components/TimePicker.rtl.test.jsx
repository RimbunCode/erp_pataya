import { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

import TimePicker from "@/Components/TimePicker";

window.HTMLElement.prototype.scrollIntoView ??= () => {};
globalThis.ResizeObserver ??= class {
  observe() {}
  unobserve() {}
  disconnect() {}
};

function Harness({ initial = "", onChange = () => {} }) {
  const [value, setValue] = useState(initial);
  return (
    <TimePicker
      aria-label="Jam"
      value={value}
      onValueChange={(next) => {
        onChange(next);
        setValue(next);
      }}
    />
  );
}

describe("TimePicker", () => {
  it.each([
    ["9:05", "09:05"],
    ["0905", "09:05"],
    ["09.05", "09:05"],
    ["23:59", "23:59"],
  ])("menerima ketikan %s sebagai %s", (typed, expected) => {
    const onChange = vi.fn();
    render(<Harness onChange={onChange} />);
    const input = screen.getByLabelText("Jam");

    fireEvent.change(input, { target: { value: typed } });
    fireEvent.blur(input);

    expect(onChange).toHaveBeenLastCalledWith(expected);
    expect(input).toHaveValue(expected);
  });

  it.each(["24:00", "12:60", "abc", "9"])(
    "mengembalikan nilai terakhir untuk ketikan tidak sah %s",
    (typed) => {
      const onChange = vi.fn();
      render(<Harness initial="08:00" onChange={onChange} />);
      const input = screen.getByLabelText("Jam");

      fireEvent.change(input, { target: { value: typed } });
      fireEvent.keyDown(input, { key: "Enter" });

      expect(onChange).not.toHaveBeenCalled();
      expect(input).toHaveValue("08:00");
    },
  );

  it("mengosongkan nilai dan tidak melapor bila tidak berubah", () => {
    const onChange = vi.fn();
    render(<Harness initial="08:00" onChange={onChange} />);
    const input = screen.getByLabelText("Jam");

    fireEvent.blur(input);
    expect(onChange).not.toHaveBeenCalled();

    fireEvent.change(input, { target: { value: "" } });
    fireEvent.blur(input);
    expect(onChange).toHaveBeenCalledWith("");
  });

  it("memilih jam dari popover", async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(<Harness initial="08:30" onChange={onChange} />);

    await user.click(screen.getByRole("button", { name: "core.form.time" }));
    await user.click(screen.getAllByRole("button", { name: "14" })[0]);

    expect(onChange).toHaveBeenLastCalledWith("14:30");
  });
});

describe("TimePicker: Enter di dalam form", () => {
  it("mengirim form sesudah nilai baru masuk state", async () => {
    const user = userEvent.setup({ delay: null });
    const onSubmit = vi.fn();
    function InForm() {
      const [value, setValue] = useState("08:00");
      return (
        <form
          onSubmit={(e) => {
            e.preventDefault();
            onSubmit(value);
          }}
        >
          <TimePicker aria-label="Jam" value={value} onValueChange={setValue} />
          <button type="submit">Simpan</button>
        </form>
      );
    }
    render(<InForm />);
    const input = screen.getByLabelText("Jam");

    await user.clear(input);
    await user.type(input, "9:05{Enter}");

    await waitFor(() => expect(onSubmit).toHaveBeenCalledWith("09:05"));
    expect(onSubmit).toHaveBeenCalledTimes(1);
  });
});
