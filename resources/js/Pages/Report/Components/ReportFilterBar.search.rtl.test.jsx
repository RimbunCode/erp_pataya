import { beforeEach, describe, expect, it, vi } from "vitest";
import { render as rtlRender, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

const routerGet = vi.fn();
vi.mock("@inertiajs/react", () => ({
  router: { get: (...args) => routerGet(...args) },
}));

const axiosGet = vi.fn();
vi.mock("axios", () => ({
  default: { get: (...args) => axiosGet(...args) },
}));

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => `TR:${key}` }),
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
    expect(
      await screen.findByText("TR:report.filter.party_search_empty"),
    ).toBeInTheDocument();
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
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

  it("memberi tahu bahwa daftar awal terpotong", () => {
    render(
      <ReportFilterBar
        fields={[partyField({ truncated: true })]}
        values={{}}
      />,
    );

    expect(
      screen.getByText("TR:report.filter.party_search_more"),
    ).toBeInTheDocument();
  });
});
