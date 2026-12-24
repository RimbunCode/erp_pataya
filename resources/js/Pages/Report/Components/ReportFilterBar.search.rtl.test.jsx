import { beforeEach, describe, expect, it, vi } from "vitest";
import { render as rtlRender, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

const routerGet = vi.fn();
vi.mock("@inertiajs/react", () => ({
  router: { get: (...args) => routerGet(...args) },
  usePage: () => ({ props: { lang: "en" } }),
}));

const axiosGet = vi.fn();
vi.mock("axios", () => ({
  default: { get: (...args) => axiosGet(...args) },
}));

// `t` stabil antar render, seperti yang asli.
const i18n = { t: (key) => `TR:${key}` };
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => i18n,
}));

import { TooltipProvider } from "@/Components/ui/tooltip";

import ReportFilterBar from "./ReportFilterBar";

const render = (ui) => rtlRender(<TooltipProvider>{ui}</TooltipProvider>);

const SEARCH_URL = "/reports/customer-statement/parties";
const partyField = (extra = {}) => ({
  key: "party_id",
  label: "Pelanggan",
  type: "search",
  searchUrl: SEARCH_URL,
  options: [
    { value: "c1", label: "Andalas" },
    { value: "c2", label: "Bahari" },
  ],
  truncated: false,
  ...extra,
});
const dateField = { key: "date_from", label: "Dari", type: "date" };

describe("ReportFilterBar: isian pencarian pihak", () => {
  beforeEach(() => {
    routerGet.mockReset();
    axiosGet.mockReset();
  });

  it("memberi isian berlabel dengan peran combobox dan menampilkan pihak terpilih", () => {
    render(
      <ReportFilterBar
        fields={[partyField(), dateField]}
        values={{ party_id: "c2" }}
      />,
    );

    expect(screen.getByRole("combobox", { name: "Pelanggan" })).toHaveValue(
      "Bahari",
    );
  });

  it("mengetik mencari ke server setelah jeda, bukan menyaring daftar di klien", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue({
      data: {
        options: [{ value: "c9", label: "Zahra Utama" }],
        truncated: false,
      },
    });
    render(
      <ReportFilterBar
        fields={[partyField()]}
        values={{ party_id: "", branch_id: "b1" }}
      />,
    );

    await user.type(screen.getByRole("combobox"), "Zah");

    await waitFor(() => expect(axiosGet).toHaveBeenCalledTimes(1));
    expect(axiosGet).toHaveBeenCalledWith(
      SEARCH_URL,
      expect.objectContaining({ params: { q: "Zah", branch_id: "b1" } }),
    );
    // Label hasil tidak memuat kata kunci persis seperti diketik (server yang menyaring), tetap tampil.
    expect(await screen.findByText(/Utama/)).toBeInTheDocument();
    expect(routerGet).not.toHaveBeenCalled();
  });

  it("memilih hasil pencarian memuat ulang halaman dengan pihak itu dan isian lain tetap", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue({
      data: {
        options: [{ value: "c9", label: "Zahra Utama" }],
        truncated: false,
      },
    });
    render(
      <ReportFilterBar
        fields={[partyField(), dateField]}
        values={{ party_id: "", date_from: "2026-01-01" }}
      />,
    );

    await user.type(screen.getByRole("combobox"), "Zah");
    await user.click(await screen.findByText(/Utama/));

    expect(routerGet).toHaveBeenCalledTimes(1);
    expect(routerGet.mock.calls[0][1]).toEqual({
      party_id: "c9",
      date_from: "2026-01-01",
    });
  });

  it("menampilkan keadaan memuat, lalu kosong bila tidak ada hasil", async () => {
    const user = userEvent.setup({ delay: null });
    let resolve;
    axiosGet.mockReturnValue(new Promise((done) => (resolve = done)));
    render(<ReportFilterBar fields={[partyField()]} values={{}} />);

    await user.type(screen.getByRole("combobox"), "xyz");
    expect(await screen.findByRole("status")).toHaveTextContent(
      "TR:report.filter.party_search_loading",
    );

    resolve({ data: { options: [], truncated: false } });
    await waitFor(() =>
      expect(screen.getByRole("status")).toHaveTextContent(
        "TR:report.filter.party_search_empty",
      ),
    );
  });

  it("menampilkan galat bila pencarian gagal dan tidak mengubah filter", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockRejectedValue(new Error("boom"));
    render(
      <ReportFilterBar fields={[partyField()]} values={{ party_id: "c1" }} />,
    );

    await user.type(screen.getByRole("combobox"), "x");

    await waitFor(() =>
      expect(screen.getByRole("status")).toHaveTextContent(
        "TR:report.filter.party_search_error",
      ),
    );
    expect(routerGet).not.toHaveBeenCalled();
  });

  it("meninggalkan isian setelah mengetik tidak mengosongkan pihak terpilih", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue({ data: { options: [], truncated: false } });
    render(
      <>
        <ReportFilterBar
          fields={[partyField(), dateField]}
          values={{ party_id: "c1" }}
        />
        <button type="button">di luar</button>
      </>,
    );

    await user.type(screen.getByRole("combobox"), "zzz");
    // Teks yang diketik tidak ditimpa ulang saat daftar berganti.
    expect(screen.getByRole("combobox")).toHaveValue("Andalaszzz");
    await user.click(screen.getByRole("button", { name: "di luar" }));

    expect(routerGet).not.toHaveBeenCalled();
    expect(screen.getByRole("combobox")).toHaveValue("Andalas");
  });

  it("mengosongkan pihak lewat tombol hapus memuat ulang tanpa pihak", async () => {
    const user = userEvent.setup({ delay: null });
    render(
      <ReportFilterBar fields={[partyField()]} values={{ party_id: "c1" }} />,
    );

    // Tombol hapus ada di sebelah isian.
    await user.click(
      screen
        .getByRole("combobox")
        .closest("div")
        .parentElement.querySelector("button"),
    );

    expect(routerGet).toHaveBeenCalledTimes(1);
    expect(routerGet.mock.calls[0][1]).toEqual({ party_id: "" });
  });

  it("memberi tahu di dalam daftar bahwa daftar awal terpotong", async () => {
    const user = userEvent.setup({ delay: null });
    render(
      <ReportFilterBar
        fields={[partyField({ truncated: true })]}
        values={{}}
      />,
    );

    expect(
      screen.queryByText("TR:report.filter.party_search_more"),
    ).not.toBeInTheDocument();
    await user.click(screen.getByRole("combobox"));

    expect(
      await screen.findByText("TR:report.filter.party_search_more"),
    ).toBeInTheDocument();
  });

  const found = {
    data: {
      options: [{ value: "c9", label: "Zahra Utama" }],
      truncated: false,
    },
  };
  const wait = (ms) => new Promise((done) => setTimeout(done, ms));

  it("memilih dengan keyboard: panah bawah lalu Enter", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue(found);
    render(<ReportFilterBar fields={[partyField()]} values={{}} />);

    await user.type(screen.getByRole("combobox"), "Zah");
    await screen.findByText(/Utama/);
    await user.keyboard("{Enter}");

    expect(routerGet).toHaveBeenCalledTimes(1);
    expect(routerGet.mock.calls[0][1]).toEqual({ party_id: "c9" });
  });

  it("Tab menulis nama yang disorot, dan meninggalkan isian memilihnya (bukan membuangnya)", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue(found);
    render(
      <>
        <ReportFilterBar fields={[partyField()]} values={{ party_id: "c1" }} />
        <button type="button">di luar</button>
      </>,
    );

    const input = screen.getByRole("combobox");
    await user.click(input);
    await user.type(input, "Zah");
    await screen.findByText(/Utama/);
    await user.tab();
    expect(input).toHaveValue("Zahra Utama");
    await user.click(screen.getByRole("button", { name: "di luar" }));

    expect(routerGet).toHaveBeenCalledTimes(1);
    expect(routerGet.mock.calls[0][1]).toEqual({ party_id: "c9" });
  });

  it("menghubungkan input dengan daftar dan opsi yang disorot, dan region status selalu ada", async () => {
    const user = userEvent.setup({ delay: null });
    render(<ReportFilterBar fields={[partyField()]} values={{}} />);

    expect(screen.getByRole("status")).toBeInTheDocument();
    const input = screen.getByRole("combobox");
    await user.click(input);

    await waitFor(() => {
      expect(input).toHaveAttribute("aria-controls");
      expect(input).toHaveAttribute("aria-activedescendant");
    });
    const list = document.getElementById(input.getAttribute("aria-controls"));
    expect(list).toHaveAttribute("role", "listbox");
    const active = document.getElementById(
      input.getAttribute("aria-activedescendant"),
    );
    expect(active).toHaveAttribute("role", "option");
    expect(list).toContainElement(active);
  });

  it("membatalkan pencarian yang tertunda saat halaman dimuat ulang atau komponen dilepas", async () => {
    const user = userEvent.setup({ delay: null });
    const { unmount } = render(
      <ReportFilterBar fields={[partyField()]} values={{}} />,
    );

    await user.type(screen.getByRole("combobox"), "Zah");
    unmount();
    await wait(450);

    expect(axiosGet).not.toHaveBeenCalled();
  });

  it("mengabaikan respons basi sesudah halaman dimuat ulang dengan cabang lain", async () => {
    const user = userEvent.setup({ delay: null });
    let resolve;
    axiosGet.mockReturnValue(new Promise((done) => (resolve = done)));
    const { rerender } = render(
      <ReportFilterBar fields={[partyField()]} values={{ branch_id: "b1" }} />,
    );

    await user.type(screen.getByRole("combobox"), "Zah");
    await waitFor(() => expect(axiosGet).toHaveBeenCalled());
    rerender(
      <TooltipProvider>
        <ReportFilterBar
          fields={[
            partyField({ options: [{ value: "c1", label: "Andalas" }] }),
          ]}
          values={{ branch_id: "b2" }}
        />
      </TooltipProvider>,
    );
    resolve(found);
    await wait(50);

    expect(screen.queryByText(/Utama/)).not.toBeInTheDocument();
  });

  it("tombol hapus tidak memicu pencarian tambahan", async () => {
    const user = userEvent.setup({ delay: null });
    render(
      <ReportFilterBar fields={[partyField()]} values={{ party_id: "c1" }} />,
    );

    await user.click(
      screen
        .getByRole("combobox")
        .closest("div")
        .parentElement.querySelector("button"),
    );
    await wait(450);

    expect(routerGet).toHaveBeenCalledTimes(1);
    expect(axiosGet).not.toHaveBeenCalled();
  });

  it("membuka isian lagi sesudah mencari menampilkan daftar awal, bukan hasil terakhir", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue(found);
    render(
      <>
        <ReportFilterBar fields={[partyField()]} values={{}} />
        <button type="button">di luar</button>
      </>,
    );

    await user.type(screen.getByRole("combobox"), "Zah");
    await screen.findByText(/Utama/);
    await user.click(screen.getByRole("button", { name: "di luar" }));

    await waitFor(() =>
      expect(screen.queryByText(/Utama/)).not.toBeInTheDocument(),
    );
    await user.click(screen.getByRole("combobox"));
    expect(await screen.findByText("Andalas")).toBeInTheDocument();
    expect(screen.queryByText(/Utama/)).not.toBeInTheDocument();
  });

  it("dengan pihak terpilih, teks yang diketik tidak ditimpa saat hasil datang", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue(found);
    render(
      <ReportFilterBar fields={[partyField()]} values={{ party_id: "c1" }} />,
    );

    const input = screen.getByRole("combobox");
    await user.click(input);
    await user.type(input, "Zah");
    expect(input).toHaveValue("AndalasZah");
    await screen.findByText(/Utama/);

    expect(input).toHaveValue("AndalasZah");
  });

  it("dengan pihak terpilih, mengetik label persis lalu keluar memilih opsi itu", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue({
      data: { options: [{ value: "c2", label: "Bahari" }], truncated: false },
    });
    render(
      <>
        <ReportFilterBar fields={[partyField()]} values={{ party_id: "c1" }} />
        <button type="button">di luar</button>
      </>,
    );

    const input = screen.getByRole("combobox");
    await user.click(input);
    await user.clear(input);
    await user.type(input, "bahari");
    await waitFor(() => expect(axiosGet).toHaveBeenCalledTimes(1));
    await wait(50);
    expect(input).toHaveValue("bahari");
    await user.click(screen.getByRole("button", { name: "di luar" }));

    expect(routerGet).toHaveBeenCalledTimes(1);
    expect(routerGet.mock.calls[0][1]).toEqual({ party_id: "c2" });
  });

  it("dengan pihak terpilih, pencarian tanpa hasil tetap mengumumkan tidak ditemukan", async () => {
    const user = userEvent.setup({ delay: null });
    axiosGet.mockResolvedValue({ data: { options: [], truncated: false } });
    render(
      <ReportFilterBar fields={[partyField()]} values={{ party_id: "c1" }} />,
    );

    await user.click(screen.getByRole("combobox"));
    await user.type(screen.getByRole("combobox"), "qq");

    await waitFor(() =>
      expect(screen.getByRole("status")).toHaveTextContent(
        "TR:report.filter.party_search_empty",
      ),
    );
  });

  it("Escape menutup daftar tanpa mengubah filter", async () => {
    const user = userEvent.setup({ delay: null });
    render(<ReportFilterBar fields={[partyField()]} values={{}} />);

    const input = screen.getByRole("combobox");
    await user.click(input);
    await waitFor(() => expect(input).toHaveAttribute("aria-expanded", "true"));
    await user.keyboard("{Escape}");

    expect(input).toHaveAttribute("aria-expanded", "false");
    // Escape kedua tidak membuka daftar lagi.
    await user.keyboard("{Escape}");
    expect(input).toHaveAttribute("aria-expanded", "false");
    expect(routerGet).not.toHaveBeenCalled();
  });
});
