import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({ props: { lang: "en" } }),
}));
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

import MonthPicker from "@/Components/MonthPicker";

window.HTMLElement.prototype.scrollIntoView ??= () => {};
globalThis.ResizeObserver ??= class {
  observe() {}
  unobserve() {}
  disconnect() {}
};

const trigger = () => screen.getByRole("button", { name: "Masa" });

describe("MonthPicker", () => {
  it("menampilkan bulan terpilih dan membuka panel tidak melapor apa pun", async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(
      <MonthPicker
        aria-label="Masa"
        value="2026-12"
        onValueChange={onChange}
      />,
    );
    expect(trigger()).toHaveTextContent("December 2026");

    await user.click(trigger());

    expect(screen.getByRole("dialog")).toBeInTheDocument();
    // Kondisi dan jenis periode terkunci, jadi tidak ditampilkan.
    expect(screen.queryByRole("combobox")).not.toBeInTheDocument();
    expect(onChange).not.toHaveBeenCalled();
  });

  it("memilih bulan lewat keyboard mengirim YYYY-MM lalu menutup panel", async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(
      <MonthPicker
        aria-label="Masa"
        value="2026-12"
        onValueChange={onChange}
      />,
    );

    trigger().focus();
    await user.keyboard("{Enter}");
    screen.getAllByRole("button", { name: "Mar" })[5].focus();
    await user.keyboard("{Enter}");

    expect(onChange).toHaveBeenCalledTimes(1);
    expect(onChange.mock.calls[0][0]).toBe("2026-03");
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
  });

  it("fokus mulai di bulan terpilih dan tahun sekarang tetap ada di daftar", async () => {
    const user = userEvent.setup();
    render(
      <MonthPicker aria-label="Masa" value="2015-03" onValueChange={vi.fn()} />,
    );

    await user.click(trigger());

    const focused = document.activeElement;
    expect(focused).toHaveTextContent("Mar");
    expect(focused).toHaveAttribute("aria-pressed", "true");
    expect(
      screen.getByText(String(new Date().getFullYear())),
    ).toBeInTheDocument();
  });

  it("bisa dikosongkan", async () => {
    const user = userEvent.setup();
    const onChange = vi.fn();
    render(
      <MonthPicker
        aria-label="Masa"
        value="2026-12"
        onValueChange={onChange}
      />,
    );

    await user.click(
      screen.getByRole("button", {
        name: "core.datatable.clear_selection",
      }),
    );

    expect(onChange).toHaveBeenCalledWith("");
  });
});
