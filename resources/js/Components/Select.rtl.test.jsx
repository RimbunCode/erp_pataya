import { describe, expect, it, vi } from "vitest";
import { render as rtlRender, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => `TR:${key}` }),
}));

import Select from "./Select";
import { Dialog, DialogContent, DialogTitle } from "./ui/dialog";
import { TooltipProvider } from "./ui/tooltip";

// Select membungkus dirinya dengan <Tooltip> internal (untuk menampilkan
// diff before/after) tanpa menyediakan <TooltipProvider> sendiri -- provider
// itu disediakan sekali di app-level (lihat pemakaian nyata di SelectModel.jsx).
const render = (ui) => rtlRender(<TooltipProvider>{ui}</TooltipProvider>);

const options = [
  { value: "a", label: "Alpha" },
  { value: "b", label: "Beta" },
  { value: "c", label: "Gamma" },
];

describe("Select", () => {
  it("render input kosong tanpa value", () => {
    render(<Select options={options} />);
    expect(screen.getByRole("textbox")).toHaveValue("");
  });

  it("meneruskan aria-label ke input", () => {
    render(<Select aria-label="Document type" options={options} />);
    expect(
      screen.getByRole("textbox", { name: "Document type" }),
    ).toBeInTheDocument();
  });

  it("render label opsi yang cocok dengan value (controlled)", () => {
    render(<Select options={options} value="b" />);
    expect(screen.getByRole("textbox")).toHaveValue("Beta");
  });

  it("mengetik di input membuka daftar opsi yang cocok", async () => {
    const user = userEvent.setup({ delay: null });
    render(<Select options={options} />);

    await user.type(screen.getByRole("textbox"), "Alp");

    expect(await screen.findByText("Alp")).toBeInTheDocument();
  });

  it("memilih opsi memanggil onValueChange dengan value opsi tersebut", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(<Select options={options} onValueChange={onValueChange} />);

    await user.click(screen.getByRole("textbox"));
    const option = await screen.findByText("Alpha");
    await user.click(option);

    expect(onValueChange).toHaveBeenCalledWith("a");
  });

  it("tombol clear (X) mengosongkan pilihan", async () => {
    const user = userEvent.setup({ delay: null });
    const onValueChange = vi.fn();
    render(
      <Select options={options} value="a" onValueChange={onValueChange} />,
    );

    const input = screen.getByRole("textbox");
    expect(input).toHaveValue("Alpha");

    const clearButton = screen.getByRole("button");
    await user.click(clearButton);

    expect(onValueChange).toHaveBeenCalledWith(undefined);
  });

  it("disabled mencegah interaksi dan tidak menampilkan tombol clear", () => {
    render(<Select options={options} value="a" disabled />);
    expect(screen.getByRole("textbox")).toBeDisabled();
    expect(screen.queryByRole("button")).not.toBeInTheDocument();
  });

  it("optionTrans membangun key terjemahan dari prefix + value mentah", () => {
    render(
      <Select
        options={["draft", "approved"]}
        optionTrans="status"
        value="draft"
      />,
    );
    expect(screen.getByRole("textbox")).toHaveValue("TR:status.draft");
  });

  describe("panah pada isian yang sudah berisi pilihan", () => {
    it("menampilkan semua opsi dan memindah sorotan dari pilihan sekarang", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select options={options} value="b" onValueChange={onValueChange} />,
      );

      screen.getByRole("textbox").focus();
      await user.keyboard("{ArrowDown}");
      expect(screen.getAllByRole("option")).toHaveLength(options.length);

      await user.keyboard("{ArrowDown}{Enter}");
      expect(onValueChange).toHaveBeenLastCalledWith("c");
    });

    it("bekerja saat pilihan sekarang bernilai kosong", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select
          options={[{ value: "", label: "Semua" }, ...options]}
          value=""
          onValueChange={onValueChange}
        />,
      );

      screen.getByRole("textbox").focus();
      await user.keyboard("{ArrowDown}{ArrowDown}{Enter}");

      expect(onValueChange).toHaveBeenLastCalledWith("a");
    });

    it("Escape membatalkan ketikan dan menutup daftar tanpa mengubah pilihan", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select options={options} value="b" onValueChange={onValueChange} />,
      );

      const input = screen.getByRole("textbox");
      await user.click(input);
      await user.type(input, "xyz");
      await user.keyboard("{Escape}");

      expect(screen.queryByRole("listbox")).not.toBeInTheDocument();
      expect(input).toHaveValue("Beta");
      expect(onValueChange).not.toHaveBeenCalled();
    });

    it("di dalam dialog, Escape pertama menutup daftar dan yang kedua menutup dialog", async () => {
      const user = userEvent.setup({ delay: null });
      render(
        <Dialog defaultOpen>
          <DialogContent aria-describedby={undefined}>
            <DialogTitle>Judul</DialogTitle>
            <Select options={options} value="b" />
          </DialogContent>
        </Dialog>,
      );

      await user.click(screen.getByRole("textbox"));
      expect(screen.getAllByRole("option")).toHaveLength(options.length);

      await user.keyboard("{Escape}");
      expect(screen.queryByRole("option")).not.toBeInTheDocument();
      expect(screen.getByText("Judul")).toBeInTheDocument();
      expect(screen.getByRole("textbox")).toHaveValue("Beta");

      await user.keyboard("{Escape}");
      expect(screen.queryByText("Judul")).not.toBeInTheDocument();
    });

    it("dilewati dengan Tab tanpa dibuka tidak mengganti pilihan", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select options={options} value="b" onValueChange={onValueChange} />,
      );

      await user.tab();
      expect(screen.getByRole("textbox")).toHaveFocus();
      await user.tab();

      expect(onValueChange).not.toHaveBeenCalled();
      expect(screen.getByRole("textbox")).toHaveValue("Beta");
    });

    it("dibuka lalu Tab tidak mengganti pilihan", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select options={options} value="b" onValueChange={onValueChange} />,
      );

      await user.click(screen.getByRole("textbox"));
      await user.tab();

      expect(onValueChange).not.toHaveBeenCalledWith("a");
      expect(screen.getByRole("textbox")).toHaveValue("Beta");
    });
  });

  describe("Tab -- autocomplete label yg di-highlight keyboard, TIDAK langsung pilih", () => {
    it("sedang dirty (lagi ngetik) -> Tab CUMA nulis label lengkap ke input, TIDAK langsung pilih; fokus tetap di input; blur baru commit", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <div>
          <Select options={options} onValueChange={onValueChange} />
          <button type="button">Outside</button>
        </div>,
      );

      const input = screen.getByRole("textbox");
      await user.click(input);
      await user.type(input, "Bet"); // isDirty true, "Beta" satu²nya match

      await user.tab();

      expect(onValueChange).not.toHaveBeenCalled();
      expect(input).toHaveFocus();
      expect(input).toHaveValue("Beta");

      // Blur beneran -> BARU ke-commit (mekanisme exact-match on-close yg
      // sudah ada, sama kayak kalau user ngetik "Beta" manual lalu blur).
      await user.click(screen.getByText("Outside"));
      expect(onValueChange).toHaveBeenCalledWith("b");
    });

    it("daftar baru dibuka, belum mengetik dan belum menekan panah: Tab lewat tanpa memilih apa pun", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <div>
          <Select options={options} onValueChange={onValueChange} />
          <button type="button">Outside</button>
        </div>,
      );

      const input = screen.getByRole("textbox");
      await user.click(input);
      await user.tab();

      expect(input).not.toHaveFocus();
      expect(onValueChange).not.toHaveBeenCalled();
      expect(input).toHaveValue("");
    });

    it("daftar option kosong (hasil search gak ketemu) -> Tab TIDAK menulis/memilih opsi apapun", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(<Select options={options} onValueChange={onValueChange} />);

      const input = screen.getByRole("textbox");
      await user.click(input);
      await user.type(input, "Zzz");
      await user.tab();

      // Gak ada opsi ke-highlight (list kosong) -> Tab gak nulis apa-apa.
      // Blur abis itu tetap jalanin perilaku existing "teks gak match
      // apapun -> value dikosongkan, input dibersihkan" -- itu bukan hal
      // baru dari fitur Tab ini, cuma sebelumnya gak ke-trigger via Tab
      // krn Select.jsx belum py onBlur sama sekali.
      expect(onValueChange).not.toHaveBeenCalledWith("a");
      expect(onValueChange).not.toHaveBeenCalledWith("b");
      expect(onValueChange).not.toHaveBeenCalledWith("c");
      expect(input).toHaveValue("");
    });
  });

  describe("pilihan lama tidak hilang tanpa tindakan pengguna", () => {
    const setup = async (props) => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select
          options={options}
          value="b"
          onValueChange={onValueChange}
          {...props}
        />,
      );
      const input = screen.getByRole("textbox");
      await user.click(input);
      return { user, onValueChange, input };
    };

    it("ketikan yang tidak cocok dibuang saat ditinggalkan", async () => {
      const { user, onValueChange, input } = await setup();
      await user.type(input, "zzz");
      await user.click(document.body);

      expect(onValueChange).not.toHaveBeenCalled();
      expect(input).toHaveValue("Beta");
    });

    it("mengosongkan teks mengosongkan nilai", async () => {
      const { user, onValueChange, input } = await setup();
      await user.clear(input);
      await user.click(document.body);

      expect(onValueChange).toHaveBeenLastCalledWith(undefined);
    });

    it("pada isian wajib, teks kosong kembali ke pilihan lama", async () => {
      const { user, onValueChange, input } = await setup({ required: true });
      await user.clear(input);
      await user.click(document.body);

      expect(onValueChange).not.toHaveBeenCalled();
      expect(input).toHaveValue("Beta");
    });

    it("Shift+Tab sesudah mengetik tidak menulis opsi", async () => {
      const { user, onValueChange, input } = await setup({ value: null });
      await user.type(input, "Al");
      await user.tab({ shift: true });

      expect(onValueChange).not.toHaveBeenCalled();
      expect(input).toHaveValue("");
    });
  });

  describe("mode remote (pencarian di server)", () => {
    it("Escape membatalkan ketikan yang sama persis dengan opsi lain", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select
          remote
          options={options}
          value="b"
          onValueChange={onValueChange}
        />,
      );

      const input = screen.getByRole("combobox");
      await user.click(input);
      await user.clear(input);
      await user.type(input, options[0].label);
      await user.keyboard("{Escape}");

      expect(input).toHaveValue("Beta");
      expect(onValueChange).not.toHaveBeenCalled();
    });

    it("tidak menyaring opsi di klien dan memberi peran combobox", async () => {
      const user = userEvent.setup({ delay: null });
      render(
        <Select
          remote
          aria-label="Pihak"
          options={[{ value: "x", label: "Hasil server tanpa kata kunci" }]}
        />,
      );

      const input = screen.getByRole("combobox", { name: "Pihak" });
      await user.type(input, "qqq");

      expect(input).toHaveAttribute("aria-autocomplete", "list");
      expect(input).toHaveAttribute("aria-expanded", "true");
      expect(
        await screen.findByText("Hasil server tanpa kata kunci"),
      ).toBeInTheDocument();
    });

    it("tidak mengosongkan pilihan saat teks yang diketik ditinggalkan", async () => {
      const user = userEvent.setup({ delay: null });
      const onValueChange = vi.fn();
      render(
        <Select
          remote
          options={options}
          value="b"
          onValueChange={onValueChange}
        />,
      );

      const input = screen.getByRole("combobox");
      await user.click(input);
      await user.type(input, "zzz");
      // Klik di luar (Tab pada teks yang kotor menulis nama opsi yang disorot lebih dulu).
      await user.click(document.body);

      expect(onValueChange).not.toHaveBeenCalled();
      expect(input).toHaveValue("Beta");
    });

    it("menampilkan status memuat atau galat sebagai pengganti teks kosong", async () => {
      const user = userEvent.setup({ delay: null });
      const { rerender } = render(
        <Select remote options={[]} loading loadingText="Mencari" />,
      );
      await user.type(screen.getByRole("combobox"), "a");
      expect(await screen.findByRole("status")).toHaveTextContent("Mencari");
      expect(screen.queryByText("TR:core.form.not_found")).toBeNull();

      rerender(
        <TooltipProvider>
          <Select remote options={[]} error errorText="Gagal" />
        </TooltipProvider>,
      );
      expect(await screen.findByRole("status")).toHaveTextContent("Gagal");
    });

    it("memakai teks kosong sendiri bila diberikan", async () => {
      const user = userEvent.setup({ delay: null });
      render(<Select remote options={[]} emptyText="Tidak ada pihak" />);

      await user.type(screen.getByRole("combobox"), "a");

      await waitFor(() =>
        expect(screen.getByRole("status")).toHaveTextContent("Tidak ada pihak"),
      );
    });
  });
});
