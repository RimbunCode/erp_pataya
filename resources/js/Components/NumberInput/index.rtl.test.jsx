import { describe, expect, it, vi, beforeEach } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => `TR:${key}` }),
}));

const usePageMock = vi.fn();
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
}));

const toastWarning = vi.fn();
vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: { promise: vi.fn(), warning: (...a) => toastWarning(...a) },
}));

const fetchExchangeRate = vi.fn();
vi.mock("./fetchExchangeRate", () => ({
  fetchExchangeRate: (...a) => fetchExchangeRate(...a),
}));

const getCurrencyConfig = vi.fn();
vi.mock("./getCurrencyConfig", () => ({
  getCurrencyConfig: (...a) => getCurrencyConfig(...a),
}));

import NumberInput from "./index";
import { TooltipProvider } from "@/Components/ui/tooltip";

const renderInput = (ui) => render(<TooltipProvider>{ui}</TooltipProvider>);

describe("NumberInput", () => {
  beforeEach(() => {
    usePageMock.mockReturnValue({
      props: { preferences: { default_number_format: "#,###.##" } },
    });
    getCurrencyConfig.mockResolvedValue(null);
  });

  it("menampilkan value awal terformat (group separator + default decimalScale)", () => {
    renderInput(<NumberInput value={1234567} />);
    expect(screen.getByRole("textbox")).toHaveValue("1,234,567.00");
  });

  it("minDecimalScale: tampil 2 desimal tetapi tetap menerima dan mengirim 4 desimal", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(
      <NumberInput
        value={11100}
        decimalScale={4}
        minDecimalScale={2}
        onValueChange={onValueChange}
      />,
    );
    const input = screen.getByRole("textbox");
    expect(input).toHaveValue("11,100.00");

    await user.clear(input);
    await user.type(input, "5000.1234");
    await user.tab();

    expect(input).toHaveValue("5,000.1234");
    expect(onValueChange).toHaveBeenLastCalledWith(
      5000.1234,
      expect.objectContaining({ float: 5000.1234 }),
    );
  });

  it("value null/undefined menghasilkan input kosong", () => {
    renderInput(<NumberInput value={null} />);
    expect(screen.getByRole("textbox")).toHaveValue("");
  });

  it("mengetik memicu onValueChange dengan float mentah (tanpa pembulatan)", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(<NumberInput onValueChange={onValueChange} />);

    await user.type(screen.getByRole("textbox"), "1500");

    expect(onValueChange).toHaveBeenLastCalledWith(
      1500,
      expect.objectContaining({ float: 1500 }),
    );
  });

  it("onBlur membulatkan sesuai decimalScale (round half-up)", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(<NumberInput decimalScale={2} onValueChange={onValueChange} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "1.005");
    await user.tab();

    expect(input).toHaveValue("1.01");
  });

  it("GAPB-18: tanpa decimalScale, desimal kecil tampil dan terkirim utuh", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(<NumberInput onValueChange={onValueChange} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "0.00001");
    await user.tab();

    expect(input).toHaveValue("0.00001");
    expect(onValueChange).toHaveBeenLastCalledWith(0.00001, expect.anything());
  });

  it.each([
    [1234567.89, "1,234,567.89"],
    [150000000000.35, "150,000,000,000.35"],
    [0.00001, "0.00001"],
    [0.1 + 0.2, "0.30"],
  ])("GAPB-18: nilai %s tampil %s tanpa sisa pembulatan", (value, shown) => {
    renderInput(<NumberInput value={value} />);

    expect(screen.getByRole("textbox")).toHaveValue(shown);
  });

  it("nilai dari data yang melebihi maxLength tetap bisa dihapus", async () => {
    const user = userEvent.setup({ delay: null });
    renderInput(<NumberInput value={150000000000.35} />);
    const input = screen.getByRole("textbox");

    await user.type(input, "{Backspace}");

    expect(input).toHaveValue("150,000,000,000.3");
  });

  it("format tanpa desimal: desimal ketikan tetap terkirim", async () => {
    usePageMock.mockReturnValue({
      props: { preferences: { default_number_format: "#.###" } },
    });
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(<NumberInput onValueChange={onValueChange} />);
    const input = screen.getByRole("textbox");

    await user.type(input, "15750,25");
    await user.tab();

    expect(input).toHaveValue("15.750,25");
    expect(onValueChange).toHaveBeenLastCalledWith(15750.25, expect.anything());
  });

  it("GAPC-A14: ketikan minus yang ditolak memberi peringatan", async () => {
    const user = userEvent.setup({ delay: null });
    toastWarning.mockClear();
    renderInput(<NumberInput />);

    await user.type(screen.getByRole("textbox"), "-5");

    expect(toastWarning).toHaveBeenCalledWith(
      "TR:core.form.number_negative_not_allowed",
    );
  });

  it("onBlur meng-clamp ke min/max", async () => {
    const user = userEvent.setup({ delay: null });
    renderInput(<NumberInput min={0} max={100} decimalScale={0} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "500");
    await user.tab();

    expect(input).toHaveValue("100");
  });

  it("allowNegativeValue=false membuang tanda minus saat mengetik", async () => {
    const user = userEvent.setup({ delay: null });
    renderInput(<NumberInput allowNegativeValue={false} decimalScale={0} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "-500");

    expect(input).toHaveValue("500");
  });

  it("bawaan menolak ketikan minus, tetapi nilai negatif dari data tetap tampil", async () => {
    const user = userEvent.setup({ delay: null });
    renderInput(<NumberInput decimalScale={0} />);
    const input = screen.getByRole("textbox");
    await user.type(input, "-500");

    expect(input).toHaveValue("500");

    renderInput(<NumberInput decimalScale={0} value={-25} />);
    const negative = screen.getAllByRole("textbox")[1];
    expect(negative).toHaveValue("-25");
    await user.type(negative, "0");
    expect(negative).toHaveValue("-250");
    await user.type(negative, "{Backspace}{Backspace}{Backspace}3");
    expect(negative).toHaveValue("-3");
  });

  it("maxLength membatasi jumlah digit, menolak input melebihi batas", async () => {
    const user = userEvent.setup({ delay: null });
    renderInput(<NumberInput maxLength={3} decimalScale={0} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "12345");

    expect(input).toHaveValue("123");
  });

  it("allowDecimals=false memaksa decimalScale ke 0 saat blur", async () => {
    const user = userEvent.setup({ delay: null });
    renderInput(<NumberInput allowDecimals={false} />);

    const input = screen.getByRole("textbox");
    await user.type(input, "10.99");
    await user.tab();

    expect(input).toHaveValue("11");
  });

  it("bilangan bulat: nilai yang dikirim saat blur sama dengan yang tampil", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(
      <NumberInput allowDecimals={false} onValueChange={onValueChange} />,
    );

    const input = screen.getByRole("textbox");
    await user.type(input, "2026.6");
    await user.tab();

    expect(input).toHaveValue("2,027");
    expect(onValueChange).toHaveBeenLastCalledWith(
      2027,
      expect.objectContaining({ value: "2027" }),
    );
  });

  it("mengosongkan input lalu blur mengirim onValueChange(null)", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(<NumberInput value={100} onValueChange={onValueChange} />);

    const input = screen.getByRole("textbox");
    await user.clear(input);
    await user.tab();

    expect(input).toHaveValue("");
    expect(onValueChange).toHaveBeenLastCalledWith(
      null,
      expect.objectContaining({ float: null }),
    );
  });

  it.each([
    ["terisi, lebih teliti dari yang tampil", 71604.915],
    ["kosong", undefined],
    ["null", null],
  ])(
    "dilewati Tab tanpa mengetik tidak mengirim nilai: %s",
    async (_, value) => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      const onBlur = vi.fn();
      renderInput(
        <NumberInput
          value={value}
          decimalScale={2}
          min={0}
          max={71604.915}
          onValueChange={onValueChange}
          onBlur={onBlur}
        />,
      );

      await user.tab();
      expect(screen.getByRole("textbox")).toHaveFocus();
      await user.tab();

      expect(onBlur).toHaveBeenCalledTimes(1);
      expect(onValueChange).not.toHaveBeenCalled();
    },
  );

  it("nilai di luar batas tetap di-clamp saat dilewati Tab", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    renderInput(
      <NumberInput value={500} max={100} onValueChange={onValueChange} />,
    );

    await user.tab();
    await user.tab();

    expect(onValueChange).toHaveBeenLastCalledWith(
      100,
      expect.objectContaining({ float: 100 }),
    );
  });

  it("prefix eksplisit dipakai sebagai placeholder default", () => {
    renderInput(<NumberInput prefix="$" decimalScale={2} />);
    expect(screen.getByRole("textbox")).toHaveAttribute("placeholder", "$0.00");
  });

  it("Escape membuat input blur", async () => {
    const user = userEvent.setup({ delay: null });
    renderInput(<NumberInput value={100} />);

    const input = screen.getByRole("textbox");
    input.focus();
    await user.keyboard("{Escape}");

    expect(input).not.toHaveFocus();
  });
});

describe("NumberInput format angka lain (W5A-1)", () => {
  const setup = (format) => {
    usePageMock.mockReturnValue({
      props: { preferences: { default_number_format: format } },
    });
    getCurrencyConfig.mockResolvedValue(null);
    const onValueChange = vi.fn();
    renderInput(<NumberInput onValueChange={onValueChange} />);
    return {
      user: userEvent.setup({ delay: null }),
      input: screen.getByRole("textbox"),
      last: () => onValueChange.mock.calls.at(-1)?.[0],
    };
  };

  it.each([
    ["#.###,##", "150000.50", 150000.5, "150.000,50"],
    ["#.###,##", "1500000.75", 1500000.75, "1.500.000,75"],
    ["#.###,##", "1.500.000", 1500000, "1.500.000,00"],
    ["#.###,##", "1,234.56", 1234.56, "1.234,56"],
    ["#,###.##", "1.234,56", 1234.56, "1,234.56"],
    ["#,###.##", "1500000,75", 1500000.75, "1,500,000.75"],
    ["#,###.##", "1.500.000", 1500000, "1,500,000.00"],
    ["#,###.##", "1,500,000", 1500000, "1,500,000.00"],
  ])("format %s, diketik %s", async (format, typed, value, shown) => {
    const { user, input, last } = setup(format);
    await user.type(input, typed);
    expect(last()).toBe(value);
    await user.tab();
    expect(input).toHaveValue(shown);
    expect(last()).toBe(value);
  });

  it("menerjemahkan tempelan berformat lain", async () => {
    const { user, input, last } = setup("#.###,##");
    await user.click(input);
    await user.paste("150000.50");
    expect(last()).toBe(150000.5);
    expect(input).toHaveValue("150.000,50");
  });

  it("menolak tempelan yang bukan angka dengan pesan", async () => {
    const { user, input, last } = setup("#,###.##");
    await user.click(input);
    await user.paste("1e5");
    expect(input).toHaveValue("");
    expect(last()).toBeUndefined();
    expect(toastWarning).toHaveBeenCalled();
  });
});
