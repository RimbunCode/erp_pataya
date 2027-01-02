import { useState } from "react";
import { afterEach, describe, expect, it, vi } from "vitest";
import {
  act,
  render as rtlRender,
  screen,
  waitFor,
} from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => `TR:${key}` }),
}));

let mockLang = "en";
vi.mock("@inertiajs/react", () => ({
  usePage: () => ({ props: { lang: mockLang } }),
}));

import DatetimePicker from "./DatetimePicker";
import { TooltipProvider } from "./ui/tooltip";

const render = (ui) => rtlRender(ui, { wrapper: TooltipProvider });

describe("DatetimePicker", () => {
  it("render input kosong tanpa value", () => {
    render(<DatetimePicker type="date" />);
    expect(screen.getByRole("textbox")).toHaveValue("");
  });

  it("render display value untuk type='date'", () => {
    render(<DatetimePicker type="date" value="2026-03-15" />);
    // format PPP locale en -> "March 15th, 2026"
    expect(screen.getByRole("textbox")).toHaveValue("March 15th, 2026");
  });

  it("render display value untuk type='datetime'", () => {
    render(<DatetimePicker type="datetime" value="2026-03-15T10:30:00" />);
    const input = screen.getByRole("textbox");
    expect(input.value).toContain("March 15th, 2026");
    expect(input.value).toContain("10:30");
  });

  it("mengetik tanggal valid lalu Enter memanggil onValueChange", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(<DatetimePicker type="date" onValueChange={onValueChange} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "2026-06-01{Enter}");

    expect(onValueChange).toHaveBeenCalled();
    const [calledWith] = onValueChange.mock.calls.at(-1);
    expect(calledWith).toBe("2026-06-01");
  });

  it("type='date' mengirim string tanggal kalender yang tidak bergeser hari saat diserialisasi JSON", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(<DatetimePicker type="date" onValueChange={onValueChange} />);

    await user.type(screen.getByRole("textbox"), "15/11/2026{Enter}");

    const [calledWith] = onValueChange.mock.calls.at(-1);
    expect(typeof calledWith).toBe("string");
    // Objek Date lokal akan menjadi hari sebelumnya di zona waktu positif (mis. WIB) saat di-JSON-kan.
    expect(JSON.parse(JSON.stringify({ d: calledWith })).d).toBe("2026-11-15");
  });

  it("type='date' menampilkan string yyyy-MM-dd sebagai tanggal kalender yang sama", () => {
    render(<DatetimePicker type="date" value="2026-11-15" />);
    expect(screen.getByRole("textbox")).toHaveValue("November 15th, 2026");
  });

  it("type='datetime' tetap mengirim objek Date", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(<DatetimePicker type="datetime" onValueChange={onValueChange} />);

    await user.type(screen.getByRole("textbox"), "2026-06-01 10:30{Enter}");

    const [calledWith] = onValueChange.mock.calls.at(-1);
    expect(calledWith).toBeInstanceOf(Date);
  });

  it("mengosongkan input lalu blur memanggil onValueChange dengan null", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(
      <DatetimePicker
        type="date"
        value="2026-03-15"
        onValueChange={onValueChange}
      />,
    );

    const input = screen.getByRole("textbox");
    await user.clear(input);
    await user.tab(); // trigger blur

    expect(onValueChange).toHaveBeenCalledWith(null);
  });

  it.each([
    ["Tab", "{Tab}"],
    ["Shift+Tab", "{Shift>}{Tab}{/Shift}"],
  ])(
    "%s menyimpan ketikan sekali dan menutup kalender",
    async (_name, keys) => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      const Host = () => {
        const [value, setValue] = useState(null);
        return (
          <DatetimePicker
            type="date"
            value={value}
            onValueChange={(next) => {
              onValueChange(next);
              setValue(next);
            }}
          />
        );
      };
      render(<Host />);

      await user.click(screen.getByRole("textbox"));
      expect(screen.getByRole("dialog")).toBeInTheDocument();
      await user.keyboard(`01/01/2028${keys}`);
      await act(() => new Promise((resolve) => setTimeout(resolve, 5)));

      expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
      expect(onValueChange.mock.calls).toEqual([["2028-01-01"]]);
    },
  );

  it("input tidak valid (tidak match format apapun) tidak memanggil onValueChange", async () => {
    // delay: null -- setiap keystroke memicu re-parsing lewat puluhan format
    // date-fns x 3 locale; teks pendek + tanpa delay antar-karakter tetap
    // perlu timeout lebih longgar dari default 5s.
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(<DatetimePicker type="date" onValueChange={onValueChange} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "zzz{Enter}");

    expect(onValueChange).not.toHaveBeenCalled();
  }, 15000);

  it("disabled mencegah input diedit", () => {
    render(<DatetimePicker type="date" disabled />);
    expect(screen.getByRole("textbox")).toBeDisabled();
  });

  it("tombol clear (X) muncul saat ada value dan mengosongkan onValueChange(null)", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(
      <DatetimePicker
        type="date"
        value="2026-03-15"
        onValueChange={onValueChange}
      />,
    );

    const clearButton = screen.getByRole("button", { name: "" });
    await user.click(clearButton);

    expect(onValueChange).toHaveBeenCalledWith(null);
  });
});

describe("DatetimePicker — label kalender mengikuti bahasa aplikasi", () => {
  afterEach(() => {
    mockLang = "en";
  });

  it("lang id: nama bulan di header dan tombol 'Hari ini' diterjemahkan", async () => {
    mockLang = "id";
    const user = userEvent.setup({ delay: null });
    render(<DatetimePicker type="date" value="2026-10-15" />);

    await user.click(screen.getByRole("textbox"));

    expect(
      await screen.findByRole("button", { name: "Oktober" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "TR:core.form.today" }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Today" }),
    ).not.toBeInTheDocument();
  });

  it("lang en: nama bulan tetap Inggris", async () => {
    mockLang = "en";
    const user = userEvent.setup({ delay: null });
    render(<DatetimePicker type="date" value="2026-10-15" />);

    await user.click(screen.getByRole("textbox"));

    expect(
      await screen.findByRole("button", { name: "October" }),
    ).toBeInTheDocument();
  });

  it("type datetime: tombol footer memakai core.form.now, bukan 'Now'", async () => {
    mockLang = "id";
    const user = userEvent.setup({ delay: null });
    render(<DatetimePicker type="datetime" value="2026-10-15T10:30:00" />);

    await user.click(screen.getByRole("textbox"));

    expect(
      await screen.findByRole("button", { name: "TR:core.form.now" }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Now" }),
    ).not.toBeInTheDocument();
  });
});

describe("DatetimePicker: tanggal ketikan tersimpan tanpa Enter (T-ASSET-8)", () => {
  function Harness({ onChange }) {
    const [value, setValue] = useState(null);
    return (
      <>
        {/* callback inline: identitas berubah tiap render, seperti di form asli */}
        <DatetimePicker
          type="date"
          value={value}
          onValueChange={(v) => {
            setValue(v);
            onChange(v);
          }}
        />
        <button type="button">luar</button>
      </>
    );
  }

  it.each([
    ["klik di luar", (user) => user.click(screen.getByText("luar"))],
    ["Tab", (user) => user.tab()],
  ])("%s", async (_, leave) => {
    const user = userEvent.setup({ delay: null });
    const onChange = vi.fn();
    render(<Harness onChange={onChange} />);

    await user.click(screen.getByRole("textbox"));
    await user.type(screen.getByRole("textbox"), "2026-12-01");
    await leave(user);
    await act(() => new Promise((resolve) => setTimeout(resolve, 20)));

    expect(onChange).toHaveBeenLastCalledWith("2026-12-01");
  });
});

describe("DatetimePicker: Enter di dalam form", () => {
  function Harness({ onSubmit, disabled }) {
    const [value, setValue] = useState(null);

    return (
      <form
        onSubmit={(e) => {
          e.preventDefault();
          onSubmit(value);
        }}
      >
        <DatetimePicker type="date" value={value} onValueChange={setValue} />
        <button type="submit" disabled={disabled}>
          Simpan
        </button>
      </form>
    );
  }

  it("mengirim form dengan tanggal yang baru diketik", async () => {
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    render(<Harness onSubmit={onSubmit} />);

    await user.type(screen.getByRole("textbox"), "2026-06-01{Enter}");

    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    expect(onSubmit).toHaveBeenCalledWith("2026-06-01");
  });

  it("tidak mengirim ketikan yang tidak terbaca atau saat tombol submit nonaktif", async () => {
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    const { rerender } = render(<Harness onSubmit={onSubmit} />);

    await user.type(screen.getByRole("textbox"), "zzz{Enter}");
    rerender(<Harness onSubmit={onSubmit} disabled />);
    await user.clear(screen.getByRole("textbox"));
    await user.type(screen.getByRole("textbox"), "2026-06-01{Enter}");
    await new Promise((resolve) => setTimeout(resolve, 20));

    expect(onSubmit).not.toHaveBeenCalled();
  });
});

describe("DatetimePicker masukan longgar (W5A-2, V-02)", () => {
  const type = async (props, text) => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(<DatetimePicker {...props} onValueChange={onValueChange} />);
    await user.type(screen.getByRole("textbox"), `${text}{Enter}`);
    return onValueChange;
  };

  it("tahun dua digit berarti 20xx", async () => {
    const onValueChange = await type({ type: "date" }, "20/12/26");
    expect(onValueChange.mock.calls.at(-1)[0]).toBe("2026-12-20");
  });

  it("menolak tahun di bawah 1900", async () => {
    const onValueChange = await type({ type: "date" }, "01/01/0001");
    expect(onValueChange).not.toHaveBeenCalled();
  });

  it("type='datetime' menerima tanggal tanpa jam", async () => {
    const onValueChange = await type({ type: "datetime" }, "20.12.2026");
    const [value] = onValueChange.mock.calls.at(-1);
    expect([value.getFullYear(), value.getMonth(), value.getDate()]).toEqual([
      2026, 11, 20,
    ]);
    expect(value.getHours()).toBe(new Date().getHours());
  });
});

describe("DatetimePicker: Escape membatalkan ketikan", () => {
  it("teks lama tampil lagi dan nilai tidak dikirim", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(
      <DatetimePicker
        type="date"
        value="2026-03-15"
        onValueChange={onValueChange}
      />,
    );

    const input = screen.getByRole("textbox");
    await user.click(input);
    await user.clear(input);
    await user.keyboard("{Escape}");
    await act(() => new Promise((resolve) => setTimeout(resolve, 20)));

    expect(input).toHaveValue("March 15th, 2026");
    expect(onValueChange).not.toHaveBeenCalled();
  });
});

describe("DatetimePicker: jam dari pemilih jam", () => {
  it("dijepit ke minDate", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    const minDate = new Date(2026, 2, 15, 9, 0);
    render(
      <DatetimePicker
        type="datetime"
        value={new Date(2026, 2, 15, 10, 30)}
        minDate={minDate}
        onValueChange={onValueChange}
      />,
    );

    await user.click(screen.getByRole("textbox"));
    await user.click(screen.getByRole("button", { name: /10:30/ }));
    await user.click(screen.getAllByRole("button", { name: "00" })[0]);

    expect(onValueChange).toHaveBeenLastCalledWith(minDate);
  });
});
